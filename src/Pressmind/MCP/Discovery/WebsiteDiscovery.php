<?php

declare(strict_types=1);

namespace Pressmind\MCP\Discovery;

use InvalidArgumentException;
use Pressmind\MCP\ObjectTypeProfiles;

/** Build public documents and page hints from the same effective MCP configuration. */
final class WebsiteDiscovery
{
    private const DEFAULTS = [
        'ai_catalog' => true, 'ard' => false, 'robots_agentmap' => true,
        'http_headers' => false, 'html_links' => false, 'json_ld' => false,
        'llms_txt' => false, 'html_page' => false,
    ];

    private array $flags;
    private string $site;
    private array $catalog;
    private array $card;
    private array $links = [];
    private bool $webMcp;

    public function __construct(array $mcp)
    {
        $profiles = ObjectTypeProfiles::fromConfig($mcp);
        $provider = $profiles ? new ProfileToolProvider($profiles) : null;
        if (isset($mcp['discovery']) && !is_array($mcp['discovery'])) {
            throw new InvalidArgumentException('Invalid mcp.discovery settings.');
        }
        $this->flags = ($mcp['discovery'] ?? []) + self::DEFAULTS;
        foreach ($this->flags as $key => $value) {
            if (!isset(self::DEFAULTS[$key]) || !is_bool($value)) {
                throw new InvalidArgumentException("Invalid mcp.discovery setting: $key");
            }
        }
        $this->site = rtrim(trim($mcp['site_url'] ?? ''), '/');
        $url = parse_url($this->site);
        if (!isset($url['host']) || !in_array($url['scheme'] ?? '', ['https', 'http'], true)
            || isset($url['user']) || isset($url['query']) || isset($url['fragment'])
            || preg_match('/[\s<>"\\\\]/', $this->site)) {
            throw new InvalidArgumentException('Invalid public MCP site_url.');
        }
        if ($profiles !== null) {
            $mcp['server_title'] = trim($mcp['server_title'] ?? '') ?: $url['host'];
            $mcp['description'] = trim($mcp['description'] ?? '') ?: 'Search and retrieve public objects via MCP.';
        }
        foreach (['ai-catalog' => 'ai_catalog', 'ard' => 'ard'] as $rel => $key) {
            if ($this->flags[$key]) {
                $this->links[$rel] = $this->site . '/.well-known/' . $rel . '.json';
            }
        }
        if ($this->flags['html_page'] && empty($mcp['documentation_url'])) {
            $mcp['documentation_url'] = $this->site . '/ai/';
        }
        $this->catalog = (new AiCatalogGenerator($provider))->build($mcp);
        $this->card = (new ServerCardGenerator($provider))->build($mcp);
        if (isset($mcp['webmcp']) && (!is_array($mcp['webmcp']) || !is_bool($mcp['webmcp']['enabled'] ?? false))) {
            throw new InvalidArgumentException('Invalid mcp.webmcp settings.');
        }
        $this->webMcp = $mcp['webmcp']['enabled'] ?? false;
        if ($this->webMcp && (empty($mcp['transport']['streamable_http']) || !empty($this->card['authentication']['required']))) {
            throw new InvalidArgumentException('WebMCP requires the public Streamable HTTP profile endpoint.');
        }
    }

    /** Header value only. The caller decides when to append it to the response. */
    public function linkHeader(): string
    {
        $values = [];
        if ($this->flags['http_headers']) {
            foreach ($this->links as $rel => $url) {
                $values[] = '<' . $url . '>; rel="' . $rel . '"';
            }
        }
        return implode(', ', $values);
    }

    public function headHtml(): string
    {
        $tags = [];
        if ($this->flags['html_links']) {
            foreach ($this->links as $rel => $url) {
                $tags[] = '<link rel="' . $rel . '" type="application/ai-catalog+json" href="' . self::escape($url) . '">';
            }
        }
        if ($this->flags['json_ld']) {
            $entry = ['@context' => 'https://agenticresourcediscovery.org/context/v1'] + $this->catalog['entries'][0];
            // Page rendering is not an update to the published catalog.
            unset($entry['updatedAt']);
            $tags[] = '<script type="application/ld+json">' . json_encode($entry,
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . '</script>';
        }
        if ($this->webMcp) {
            $tags[] = '<script defer src="/ai/webmcp.js" data-endpoint="' . self::escape($this->card['remotes'][0]['url']) . '"></script>';
        }
        return implode("\n", $tags);
    }

    public function agentmapUrl(): ?string
    {
        return $this->flags['robots_agentmap'] ? (array_values($this->links)[0] ?? null) : null;
    }

    /** @return array<string,string> Paths relative to the document root. */
    public function files(): array
    {
        $files = [];
        $json = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
        $catalog = json_encode($this->catalog, $json) . PHP_EOL;
        foreach ($this->links as $rel => $url) {
            $files['.well-known/' . $rel . '.json'] = $catalog;
        }
        $files['.well-known/mcp/server-card.json'] = json_encode($this->card, $json) . PHP_EOL;
        if ($this->flags['llms_txt']) {
            $files['llms.txt'] = $this->guide(false);
        }
        if ($this->flags['html_page']) {
            $files['ai/index.html'] = $this->guide(true);
        }
        if ($this->webMcp) {
            $script = file_get_contents(__DIR__ . '/webmcp.js');
            if ($script === false) {
                throw new \RuntimeException('Cannot read WebMCP browser adapter.');
            }
            $files['ai/webmcp.js'] = $script;
        }
        return $files;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** Only consume public catalog and tool metadata, never raw profile fields. */
    private function guide(bool $html): string
    {
        $entry = $this->catalog['entries'][0];
        $links = $this->links + ['MCP Server Card' => $entry['url']];
        if (!$html && $this->flags['html_page']) {
            $links['HTML'] = $this->site . '/ai/';
        }
        $remotes = $this->card['remotes'] ?? [[
            'type' => $this->card['transport']['type'], 'url' => $this->card['transport']['endpoint'],
        ]];
        $tools = [];
        foreach ($this->card['tools'] as $tool) {
            $tools[] = $tool['name'] . ' — ' . $tool['description'];
            if ($tool['name'] === 'search' && isset($tool['inputSchema']['properties']['object_type']['description'])) {
                $tools[] = $tool['inputSchema']['properties']['object_type']['description'];
            }
        }
        $title = $entry['displayName'];
        $description = $entry['description'];
        $sections = ['MCP Tools' => $tools, 'representativeQueries' => $entry['representativeQueries'] ?? []];
        $out = $html
            ? ['<!doctype html>', '<html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">',
                '<title>' . self::escape($title) . '</title>', $this->headHtml(), '</head><body><main>',
                '<h1>' . self::escape($title) . '</h1>', '<p>' . self::escape($description) . '</p>', '<ul>']
            : ['# ' . self::line($title), '', '> ' . self::line($description), '', '## Discovery', ''];
        foreach ($links as $label => $url) {
            $out[] = $html
                ? '<li><a href="' . self::escape($url) . '">' . self::escape($label) . '</a></li>'
                : '- [' . $label . '](' . $url . ')';
        }
        // Opening a Streamable HTTP endpoint as a normal browser link would issue GET and return 405.
        foreach ($remotes as $remote) {
            $method = $remote['type'] === 'streamable-http' ? 'POST' : 'GET';
            $endpoint = $method . ' ' . $remote['url'];
            $out[] = $html
                ? '<li>MCP ' . self::escape($remote['type']) . ' <code>' . self::escape($endpoint) . '</code></li>'
                : '- MCP ' . $remote['type'] . ' `' . $endpoint . '`';
        }
        foreach ($sections as $heading => $items) {
            if (!$items) {
                continue;
            }
            $out[] = $html ? '</ul><h2>' . $heading . '</h2><ul>' : "\n## " . $heading . "\n";
            foreach ($items as $item) {
                $out[] = $html ? '<li>' . self::escape($item) . '</li>' : '- ' . self::line($item);
            }
        }
        if ($html) {
            $out[] = '</ul></main></body></html>';
        }
        $out[] = '<!-- pressmind:discovery -->';
        return implode("\n", $out) . "\n";
    }

    private static function line(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', strip_tags($text)));
    }
}
