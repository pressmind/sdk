<?php

declare(strict_types=1);

namespace Pressmind\MCP;

use InvalidArgumentException;

/** Shared HTTP settings for the tool server and its public metadata. */
final class HttpEndpoints
{
    public const VERSIONS = ['2025-11-25', '2025-06-18'];
    public readonly bool $sse;
    public readonly bool $streamable;
    public readonly string $prefix;
    public readonly string $origin;
    public readonly string $name;

    public function __construct(array $mcp)
    {
        $transport = $mcp['transport'] ?? [];
        if (!is_array($transport) || array_diff_key($transport, ['sse' => true, 'streamable_http' => true])
            || array_filter($transport, static fn($flag) => !is_bool($flag))) {
            throw new InvalidArgumentException('Invalid mcp.transport flags.');
        }
        $this->sse = $transport['sse'] ?? true;
        $this->streamable = $transport['streamable_http'] ?? false;
        if (!$this->sse && !$this->streamable) {
            throw new InvalidArgumentException('Enable at least one MCP HTTP transport.');
        }
        $this->prefix = trim($mcp['mcp_prefix'] ?? 'mcp', '/');
        if (!preg_match('~^[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_-]+)*$~D', $this->prefix)) {
            throw new InvalidArgumentException('Invalid mcp_prefix.');
        }
        $this->origin = rtrim($mcp['site_url'] ?? '', '/');
        $host = parse_url($this->origin, PHP_URL_HOST);
        if (!is_string($host) || !preg_match('~^https?://[a-zA-Z0-9.-]+(?::[0-9]+)?$~D', $this->origin)) {
            throw new InvalidArgumentException('Set site_url to the public HTTP(S) origin for MCP.');
        }
        $name = trim($mcp['server_name'] ?? '') ?: 'mcp';
        $this->name = str_contains($name, '/') ? $name : implode('.', array_reverse(explode('.', $host))) . '/' . $name;
        if (!preg_match('~^[a-zA-Z0-9.-]+/[a-zA-Z0-9._-]+$~D', $this->name) || strlen($this->name) > 200) {
            throw new InvalidArgumentException('Invalid MCP server_name.');
        }
    }

    public function remotes(): array
    {
        $base = $this->origin . '/' . $this->prefix;
        $remotes = [];
        if ($this->streamable) {
            $remotes[] = ['type' => 'streamable-http', 'url' => $base, 'supportedProtocolVersions' => self::VERSIONS];
        }
        if ($this->sse) {
            $remotes[] = ['type' => 'sse', 'url' => $base . '/sse', 'supportedProtocolVersions' => ['2024-11-05']];
        }
        return $remotes;
    }
}
