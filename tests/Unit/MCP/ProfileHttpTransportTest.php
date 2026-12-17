<?php

declare(strict_types=1);

namespace Pressmind\Tests\Unit\MCP;

use PhpMcp\Server\Server;
use PHPUnit\Framework\TestCase;
use Pressmind\MCP\HttpEndpoints;
use Pressmind\MCP\ProfileHttpTransport;
use Pressmind\MCP\ServerFactory;
use React\Http\Message\ServerRequest;

final class ProfileHttpTransportTest extends TestCase
{
    private function handler(bool $sse = false): callable
    {
        if (!class_exists(Server::class)) {
            self::markTestSkipped('Optional php-mcp/server is unavailable.');
        }
        $mcp = (require dirname(__DIR__, 3) . '/documentation/examples/pm-config.mcp.php')['mcp'];
        $mcp['transport'] = ['streamable_http' => true, 'sse' => $sse];
        $mcp['mcp_prefix'] = 'api/catalog';
        $mcp['object_types'][101]['enabled'] = false;
        $mcp['default_object_type'] = 202;
        $server = ServerFactory::create(['mcp' => $mcp]);
        $transport = new ProfileHttpTransport($server, new HttpEndpoints($mcp), '127.0.0.1', 0);
        return $transport->createRequestHandler();
    }

    private function post(array $data, array $headers = []): ServerRequest
    {
        return new ServerRequest('POST', 'https://catalog.example.org/api/catalog', $headers + [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
        ], json_encode(['jsonrpc' => '2.0'] + $data));
    }

    public function testStatelessProfileCallsUseRegisteredToolsAndValidation(): void
    {
        $handler = $this->handler();
        $init = $handler($this->post(['id' => 1, 'method' => 'initialize', 'params' => [
            'clientInfo' => ['name' => 'test', 'version' => '1'], 'capabilities' => (object) [],
            'protocolVersion' => '2025-11-25',
        ]]));
        self::assertSame(200, $init->getStatusCode());
        $result = json_decode((string) $init->getBody(), true)['result'];
        self::assertSame('2025-11-25', $result['protocolVersion']);
        self::assertSame('org.example.catalog/example-catalog', $result['serverInfo']['name']);
        self::assertFalse($init->hasHeader('Mcp-Session-Id'));
        self::assertSame(202, $handler($this->post(['method' => 'notifications/initialized']))->getStatusCode());
        $response = $handler($this->post(['method' => 'tools/list', 'id' => 'list']));
        $list = json_decode((string) $response->getBody(), true);
        self::assertSame('list', $list['id']);
        self::assertSame(['search', 'get_categories', 'fetch'], array_column($list['result']['tools'], 'name'));
        foreach ([['name' => 'get_calendar'], ['name' => 'search', 'arguments' => ['page_size' => 1000]]] as $params) {
            $response = $handler($this->post(['method' => 'tools/call', 'id' => 2, 'params' => $params]));
            self::assertArrayHasKey('error', json_decode((string) $response->getBody(), true));
        }
    }

    public function testOriginProtocolAndDisabledRoutes(): void
    {
        $handler = $this->handler();
        $ping = ['method' => 'ping', 'id' => 0];
        self::assertSame(403, $handler($this->post($ping, ['Origin' => 'https://other.example.org']))->getStatusCode());
        self::assertSame(400, $handler($this->post($ping, ['MCP-Protocol-Version' => 'invalid']))->getStatusCode());
        self::assertSame(415, $handler($this->post($ping, ['Content-Type' => 'text/plain']))->getStatusCode());
        self::assertSame(200, $handler($this->post($ping, ['Origin' => 'https://catalog.example.org']))->getStatusCode());
        self::assertSame(405, $handler(new ServerRequest('GET', '/api/catalog'))->getStatusCode());
        self::assertSame(404, $handler(new ServerRequest('GET', '/api/catalog/sse'))->getStatusCode());
        self::assertSame(404, $handler(new ServerRequest('GET', '/mcp'))->getStatusCode());
    }
}
