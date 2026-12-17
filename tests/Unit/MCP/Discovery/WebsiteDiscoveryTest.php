<?php

declare(strict_types=1);

namespace Pressmind\Tests\Unit\MCP\Discovery;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Pressmind\MCP\Discovery\WebsiteDiscovery;

final class WebsiteDiscoveryTest extends TestCase
{
    private function profile(): array
    {
        return [
            'enabled' => true, 'site_url' => 'https://library.example.org',
            'object_types' => [
                7 => ['enabled' => true, 'alias' => 'book', 'tools' => ['search', 'fetch']],
            ],
        ];
    }

    public function testOnlyArdAndHttpLinks(): void
    {
        $site = new WebsiteDiscovery($this->profile() + [
            'discovery' => ['ai_catalog' => false, 'ard' => true, 'http_headers' => true, 'robots_agentmap' => false],
            'transport' => ['sse' => false, 'streamable_http' => true],
        ]);
        self::assertSame('<https://library.example.org/.well-known/ard.json>; rel="ard"', $site->linkHeader());
        self::assertSame('', $site->headHtml());
        self::assertNull($site->agentmapUrl());
        $files = $site->files();
        self::assertSame(['.well-known/ard.json', '.well-known/mcp/server-card.json'], array_keys($files));
        $card = json_decode($files['.well-known/mcp/server-card.json'], true);
        self::assertSame('org.example.library/mcp', $card['name']);
        self::assertSame(['streamable-http'], array_column($card['remotes'], 'type'));
        self::assertSame('https://library.example.org/mcp', $card['transport']['endpoint']);
        self::assertStringNotContainsString('travel', strtolower(implode('', $files)));
    }

    public function testDefaultFilesAndNoImplicitBrowserIntegration(): void
    {
        $site = new WebsiteDiscovery($this->profile());
        self::assertSame('', $site->linkHeader());
        self::assertSame('', $site->headHtml());
        self::assertSame('https://library.example.org/.well-known/ai-catalog.json', $site->agentmapUrl());
        self::assertSame(['.well-known/ai-catalog.json', '.well-known/mcp/server-card.json'], array_keys($site->files()));
    }

    public function testOptionalBrowserIntegrationUsesTheConfiguredEndpoint(): void
    {
        $site = new WebsiteDiscovery($this->profile() + [
            'transport' => ['streamable_http' => true], 'webmcp' => ['enabled' => true],
            'discovery' => ['html_links' => true, 'ard' => true, 'json_ld' => true],
            'mcp_prefix' => 'public/tools',
        ]);
        $head = $site->headHtml();
        self::assertStringContainsString('data-endpoint="https://library.example.org/public/tools"', $head);
        self::assertStringContainsString('rel="ai-catalog"', $head);
        self::assertStringContainsString('rel="ard"', $head);
        self::assertStringContainsString('registerTool', $site->files()['ai/webmcp.js']);
        preg_match('~<script type="application/ld\\+json">(.*?)</script>~s', $head, $matches);
        $entry = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('https://agenticresourcediscovery.org/context/v1', $entry['@context']);
        self::assertSame(['search', 'fetch'], $entry['capabilities']);
    }

    public function testInvalidSettingsFailBeforePublishing(): void
    {
        foreach ([
            ['site_url' => "https://example.org/\r\nOther: bad"],
            ['discovery' => ['ard' => 'false']],
            ['transport' => ['streamable_http' => false, 'sse' => false]],
            ['transport' => ['streamable_http' => true], 'mcp_prefix' => '../admin'],
            ['webmcp' => ['enabled' => true]],
            ['webmcp' => ['enabled' => true], 'transport' => ['streamable_http' => true], 'auth_required' => true],
        ] as $settings) {
            try {
                new WebsiteDiscovery($settings + $this->profile());
                self::fail('Unexpected discovery configuration accepted');
            } catch (InvalidArgumentException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
        }
    }
}
