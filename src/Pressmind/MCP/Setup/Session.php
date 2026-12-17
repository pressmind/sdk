<?php

declare(strict_types=1);

namespace Pressmind\MCP\Setup;

use Pressmind\MCP\HttpEndpoints;
use RuntimeException;

/** Bounded, anonymous client for the SDK's own Streamable HTTP and legacy SSE transports. */
final class Session
{
    private int $id = 0;
    private string $version;
    private string $post;
    private $stream = null;

    public function __construct(private HttpEndpoints $http)
    {
    }

    /** @return array{resource, string} */
    private function open(string $path, string $accept, ?string $body = null, array $headers = []): array
    {
        $options = [
            'method' => $body === null ? 'GET' : 'POST',
            'header' => array_merge(["Accept: $accept", 'Connection: close'], $headers),
            'follow_location' => 0, 'ignore_errors' => true, 'timeout' => 15,
        ];
        if ($body !== null) {
            $options['content'] = $body;
            $options['header'][] = 'Content-Type: application/json';
        }
        $target = explode('?', $path)[0];
        $handle = @fopen($this->http->origin . $path, 'rb', false, stream_context_create(['http' => $options]));
        if (!$handle) {
            throw new RuntimeException("Cannot connect to $target. Check TLS, allow_url_fopen and DNS.");
        }
        $response = stream_get_meta_data($handle)['wrapper_data'] ?? [];
        if (!preg_match('~^HTTP/\S+ (200|202|204)\b~', $response[0] ?? '')) {
            fclose($handle);
            $status = (int) (explode(' ', $response[0] ?? '')[1] ?? 0);
            throw new RuntimeException("HTTP $status at $target. Redirects are not followed.");
        }
        return [$handle, implode("\n", $response)];
    }

    public function get(string $path, string $mime): array
    {
        [$handle, $headers] = $this->open($path, $mime);
        try {
            if (!preg_match('~^Content-Type:\s*' . preg_quote($mime, '~') . '(?:;|$)~im', $headers)) {
                throw new RuntimeException("Expected $mime at $path.");
            }
            return [$this->read($handle), $headers];
        } finally {
            fclose($handle);
        }
    }

    private function read($handle): string
    {
        $body = stream_get_contents($handle, 8388609);
        if ($body === false || strlen($body) > 8388608 || stream_get_meta_data($handle)['timed_out']) {
            throw new RuntimeException('Invalid, oversized or timed out HTTP response.');
        }
        return $body;
    }

    public function connect(array $remote): array
    {
        $this->version = $remote['supportedProtocolVersions'][0];
        $this->post = '/' . $this->http->prefix;
        if ($remote['type'] === 'sse') {
            [$this->stream, $headers] = $this->open($this->post . '/sse', 'text/event-stream');
            if (!preg_match('~^Content-Type:\s*text/event-stream(?:;|$)~im', $headers)) {
                throw new RuntimeException('Expected an SSE response.');
            }
            // PHP's HTTP chunk decoder may wait for a full buffer on a long-lived stream.
            stream_set_chunk_size($this->stream, 1);
            $endpoint = $this->event();
            $prefix = $this->post . '/message?clientId=';
            if (str_starts_with($endpoint, $this->http->origin . '/')) {
                $endpoint = substr($endpoint, strlen($this->http->origin));
            }
            if (!str_starts_with($endpoint, $prefix)
                || !preg_match('/^[a-zA-Z0-9_-]+$/D', substr($endpoint, strlen($prefix)))) {
                throw new RuntimeException('Unexpected SSE message endpoint.');
            }
            $this->post = $endpoint;
        }
        $init = $this->rpc('initialize', [
            'protocolVersion' => $this->version, 'capabilities' => (object) [],
            'clientInfo' => ['name' => 'pressmind-mcp-setup', 'version' => '1.0'],
        ]);
        if (($init['protocolVersion'] ?? null) !== $this->version
            || ($init['serverInfo']['name'] ?? null) !== $this->http->name) {
            throw new RuntimeException('Unexpected MCP server name or protocol version.');
        }
        $this->rpc('notifications/initialized', [], true);
        return $this->rpc('tools/list')['tools'] ?? [];
    }

    private function event(): string
    {
        $deadline = microtime(true) + 15;
        while (microtime(true) < $deadline && ($line = fgets($this->stream, 8388609)) !== false) {
            if (str_starts_with($line, 'data:')) {
                return trim(substr($line, 5));
            }
        }
        throw new RuntimeException('Missing SSE event or session timeout.');
    }

    private function rpc(string $method, array $params = [], bool $notify = false): array
    {
        $message = ['jsonrpc' => '2.0', 'method' => $method, 'params' => (object) $params];
        if (!$notify) {
            $message['id'] = ++$this->id;
        }
        $headers = $method === 'initialize' ? [] : ['MCP-Protocol-Version: ' . $this->version];
        [$handle] = $this->open($this->post, 'application/json, text/event-stream',
            json_encode($message, JSON_THROW_ON_ERROR), $headers);
        try {
            $body = $this->read($handle);
        } finally {
            fclose($handle);
        }
        if ($notify) {
            return [];
        }
        $reply = json_decode($this->stream ? $this->event() : $body, true, 64, JSON_THROW_ON_ERROR);
        if (($reply['jsonrpc'] ?? null) !== '2.0' || ($reply['id'] ?? null) !== $this->id
            || !is_array($reply['result'] ?? null) || isset($reply['error'])) {
            throw new RuntimeException("Invalid MCP response to $method.");
        }
        return $reply['result'];
    }

    public function call(string $tool, array $args): array
    {
        $result = $this->rpc('tools/call', ['name' => $tool, 'arguments' => $args]);
        if (!empty($result['isError']) || !isset($result['content'][0]['text'])) {
            throw new RuntimeException("Tool $tool failed.");
        }
        return json_decode($result['content'][0]['text'], true, 64, JSON_THROW_ON_ERROR);
    }

    public function close(): void
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
        $this->stream = null;
    }
}
