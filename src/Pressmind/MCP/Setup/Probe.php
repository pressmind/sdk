<?php

declare(strict_types=1);

namespace Pressmind\MCP\Setup;

use Pressmind\MCP\Discovery\WebsiteDiscovery;
use Pressmind\MCP\HttpEndpoints;
use RuntimeException;

/** Compare the configured release with the public service. Never follow URLs supplied by a tool. */
final class Probe
{
    private HttpEndpoints $http;
    private WebsiteDiscovery $discovery;

    public function __construct(private array $mcp)
    {
        $this->http = new HttpEndpoints($mcp);
        $this->discovery = new WebsiteDiscovery($mcp);
    }

    public function run(array $samples, callable $log): void
    {
        $types = array_filter($this->mcp['object_types'], static fn($type) => ($type['enabled'] ?? false) === true);
        if (array_diff(array_keys($samples), array_column($types, 'alias'))) {
            throw new RuntimeException('Sample references an unknown or disabled type.');
        }
        $tools = $this->documents(new Session($this->http), $log);
        foreach ($this->http->remotes() as $remote) {
            $session = new Session($this->http);
            try {
                if ($session->connect($remote) != $tools) {
                    throw new RuntimeException('tools/list differs from the server card.');
                }
                $log($remote['type'] . ' — initialize, tools/list');
                foreach ($types as $type) {
                    $this->exercise($session, $type, $samples[$type['alias']] ?? null, $log);
                }
            } catch (\Throwable $e) {
                throw new RuntimeException($remote['type'] . ' — ' . $e->getMessage(), 0, $e);
            } finally {
                $session->close();
            }
        }
    }

    private function documents(Session $session, callable $log): array
    {
        $tools = [];
        foreach ($this->discovery->files() as $file => $expected) {
            [$route, $mime] = Bundle::route($file);
            $path = '/' . $route;
            [$body] = $session->get($path, $mime);
            if ($mime === 'application/ai-catalog+json') {
                $matches = Bundle::catalog($body) == Bundle::catalog($expected);
            } elseif ($mime === 'application/mcp-server-card+json') {
                $card = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
                $matches = $card == json_decode($expected, true, 64, JSON_THROW_ON_ERROR);
                $tools = $card['tools'] ?? [];
            } else {
                $matches = trim($body) === trim($expected);
            }
            if (!$matches) {
                throw new RuntimeException("Discovery differs from local configuration at $path.");
            }
            $log($path);
        }
        if ($url = $this->discovery->agentmapUrl()) {
            [$robots] = $session->get('/robots.txt', 'text/plain');
            if (!in_array("Agentmap: $url", preg_split('/\R/', $robots), true)) {
                throw new RuntimeException('Missing Agentmap in robots.txt.');
            }
            $log('/robots.txt — Agentmap');
        }
        $link = $this->discovery->linkHeader();
        $html = $this->discovery->headHtml();
        if ($link || $html) {
            [$home, $headers] = $session->get('/', 'text/html');
            $head = preg_split('~</head\s*>~i', $home, 2)[0];
            foreach (array_filter(explode(', ', $link)) as $value) {
                if (!preg_match('~^Link:.*' . preg_quote($value, '~') . '~im', $headers)) {
                    throw new RuntimeException('Missing Link header on homepage.');
                }
            }
            foreach (array_filter(explode("\n", $html)) as $tag) {
                if (!str_contains($head, $tag)) {
                    throw new RuntimeException('Missing or modified discovery tag in homepage head.');
                }
            }
            $log('/ — website hints');
        }
        return $tools;
    }

    private function exercise(Session $session, array $type, ?string $sample, callable $log): void
    {
        $alias = $type['alias'];
        $base = ['object_type' => $alias];
        $row = null;
        $keys = [
            'search' => 'results', 'get_categories' => 'available_fields', 'get_filter_options' => 'filters',
            'fetch' => 'fields', 'get_calendar' => 'dates', 'get_cheapest_prices' => 'prices',
            'get_touristic_options' => 'options', 'get_starting_points' => 'entries',
        ];
        foreach (array_intersect_key($keys, array_flip($type['tools'])) as $tool => $key) {
            $args = $base;
            if ($tool === 'search') {
                $args['page_size'] = 1;
            } elseif (!in_array($tool, ['get_categories', 'get_filter_options'], true)) {
                $args['id'] = $sample ?? $row['id'] ?? throw new RuntimeException("No public ID for $alias. Use --sample=$alias:ID.");
            }
            try {
                $result = $session->call($tool, $args);
            } catch (\Throwable $e) {
                throw new RuntimeException("$alias / $tool failed. Check service logs and the public sample ID.", 0, $e);
            }
            if (($result['object_type'] ?? null) !== $alias || !is_array($result[$key] ?? null)) {
                throw new RuntimeException("Invalid result for $alias / $tool.");
            }
            if (isset($args['id']) && (string) ($result['id'] ?? $result['id_media_object'] ?? '') !== $args['id']) {
                throw new RuntimeException("Unexpected ID for $alias / $tool.");
            }
            if ($tool === 'search') {
                $row = $result['results'][0] ?? null;
                if (!$row || !preg_match('/^[1-9][0-9]{0,17}$/D', $row['id'] ?? '')) {
                    throw new RuntimeException("No public search result for $alias. Check index and group keys.");
                }
            }
            if ($tool === 'fetch' && $row && $row['id'] === $args['id']
                && (empty($row['url']) || $row['url'] !== ($result['url'] ?? null))) {
                throw new RuntimeException("Inconsistent search and fetch URLs for $alias.");
            }
            $log("$alias / $tool");
        }
    }
}
