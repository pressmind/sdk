<?php

declare(strict_types=1);

namespace Pressmind\MCP;

use PhpMcp\Server\JsonRpc\Request;
use PhpMcp\Server\Server;
use PhpMcp\Server\Support\RequestProcessor;
use PhpMcp\Server\Transports\HttpServerTransport;
use Psr\Http\Message\ServerRequestInterface;
use React\Http\Message\Response;

/** Stateless Streamable HTTP for read-only profile tools, with optional legacy SSE. */
final class ProfileHttpTransport extends HttpServerTransport
{
    private RequestProcessor $processor;

    public function __construct(private Server $server, private HttpEndpoints $endpoints, string $host, int $port)
    {
        parent::__construct($host, $port, $endpoints->prefix);
        $this->processor = new RequestProcessor($server->getConfiguration(), $server->getRegistry(), $server->getClientStateManager());
    }

    public function createRequestHandler(): callable
    {
        $legacy = parent::createRequestHandler();
        return function (ServerRequestInterface $request) use ($legacy) {
            if ($request->hasHeader('Origin') && $request->getHeaderLine('Origin') !== $this->endpoints->origin) {
                return new Response(403);
            }
            if ($request->getUri()->getPath() !== '/' . $this->endpoints->prefix) {
                return $this->endpoints->sse ? $legacy($request) : new Response(404);
            }
            if (!$this->endpoints->streamable) {
                return new Response(404);
            }
            if ($request->getMethod() !== 'POST') {
                return new Response(405, ['Allow' => 'POST']);
            }
            $type = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'))[0]));
            if ($type !== 'application/json') {
                return new Response(415);
            }
            $version = $request->getHeaderLine('MCP-Protocol-Version');
            if ($version !== '' && !in_array($version, HttpEndpoints::VERSIONS, true)) {
                return new Response(400);
            }
            try {
                $message = json_decode((string) $request->getBody(), false, 32, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return $this->error(null, -32700, 'Parse error', 400);
            }
            if (!is_object($message) || ($message->jsonrpc ?? null) !== '2.0'
                || !is_string($message->method ?? null) || (isset($message->params) && !is_object($message->params))) {
                return $this->error(null, -32600, 'Invalid request', 400);
            }
            if (!property_exists($message, 'id') && str_starts_with($message->method, 'notifications/')) {
                return new Response(202);
            }
            $id = $message->id ?? null;
            if (!is_int($id) && !is_string($id)) {
                return $this->error(null, -32600, 'Invalid request ID', 400);
            }
            $params = $message->params ?? new \stdClass();
            if ($message->method === 'initialize') {
                if (!is_string($params->protocolVersion ?? null) || !is_object($params->clientInfo ?? null)
                    || !is_object($params->capabilities ?? null)) {
                    return $this->error($id, -32602, 'Invalid initialization parameters');
                }
                $config = $this->server->getConfiguration();
                $result = [
                    'protocolVersion' => in_array($params->protocolVersion, HttpEndpoints::VERSIONS, true)
                        ? $params->protocolVersion : HttpEndpoints::VERSIONS[0],
                    'capabilities' => ['tools' => new \stdClass()],
                    'serverInfo' => ['name' => $config->serverName, 'version' => $config->serverVersion],
                ];
                if ($config->capabilities->instructions !== null) {
                    $result['instructions'] = $config->capabilities->instructions;
                }
                return $this->json(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]);
            }
            if (!in_array($message->method, ['ping', 'tools/list', 'tools/call'], true)) {
                return $this->error($id, -32601, 'Method not found');
            }
            if ($message->method === 'tools/call' && isset($params->arguments) && !is_object($params->arguments)) {
                return $this->error($id, -32602, 'Tool arguments must be an object');
            }

            // php-mcp/server 2.x expects client state even for synchronous, independent calls.
            // Reuse its registration, schema validation and invocation, with request-local state.
            $client = 'post_' . bin2hex(random_bytes(16));
            $state = $this->server->getClientStateManager();
            try {
                $state->markInitialized($client);
                $data = json_decode((string) $request->getBody(), true, 32, JSON_THROW_ON_ERROR);
                $reply = $this->processor->process(Request::fromArray($data), $client);
                return $this->json($reply->toArray());
            } catch (\Throwable) {
                return $this->error($id, -32603, 'Unable to process request');
            } finally {
                $state->cleanupClient($client);
            }
        };
    }

    private function error(string|int|null $id, int $code, string $message, int $status = 200): Response
    {
        return $this->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => compact('code', 'message')], $status);
    }

    private function json(array $data, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'],
            json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }
}
