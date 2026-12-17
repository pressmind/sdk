<?php

declare(strict_types=1);

namespace Pressmind\MCP\Setup;

use Pressmind\MCP\Discovery\WebsiteDiscovery;
use Pressmind\MCP\HttpEndpoints;
use RuntimeException;

/** Stage only. No writes to application config, webroot, service manager or web server. */
final class Bundle
{
    /** Same public routes and media types for the web server and the live probe. */
    public static function route(string $path): array
    {
        return match ($path) {
            'ai/index.html' => ['ai/', 'text/html'],
            'ai/webmcp.js' => [$path, 'application/javascript'],
            'llms.txt' => [$path, 'text/plain'],
            '.well-known/mcp/server-card.json' => [$path, 'application/mcp-server-card+json'],
            '.well-known/ai-catalog.json', '.well-known/ard.json' => [$path, 'application/ai-catalog+json'],
            default => throw new RuntimeException("Unknown discovery path $path."),
        };
    }

    public static function draft(array $draft): array
    {
        return ['pm-config.mcp.php' => "<?php\n\n// Review groups, index, fields and categories before enabling any type.\nreturn "
            . var_export($draft, true) . ";\n"];
    }

    public static function release(array $mcp, int $port): array
    {
        $discovery = new WebsiteDiscovery($mcp);
        $http = new HttpEndpoints($mcp);
        $files = [];
        $nginx = "# Include in the TLS server block after copying public/ into its document root.\n";
        if ($header = $discovery->linkHeader()) {
            $nginx .= "add_header Link '$header' always;\n";
        }
        if ($head = $discovery->headHtml()) {
            $files['head.html'] = $head . "\n";
        }
        if ($url = $discovery->agentmapUrl()) {
            $files['robots.append.txt'] = "Agentmap: $url\n";
        }
        $routes = [];
        foreach ($discovery->files() as $path => $body) {
            $files['public/' . $path] = $body;
            [$route, $mime] = self::route($path);
            $routes[] = $route;
            $nginx .= "\nlocation = /$route {\n    types { }\n    default_type $mime;\n"
                . "    try_files /$path =404;\n}\n";
        }
        $paths = $http->streamable ? [$http->prefix] : [];
        if ($http->sse) {
            $paths[] = $http->prefix . '/sse';
            $paths[] = $http->prefix . '/message';
        }
        foreach ($paths as $path) {
            if (in_array($path, $routes, true)) {
                throw new RuntimeException("MCP transport conflicts with /$path.");
            }
            $nginx .= "\nlocation = /$path {\n    proxy_pass http://127.0.0.1:$port;\n"
                . "    proxy_http_version 1.1;\n    proxy_set_header Connection \"\";\n"
                . "    proxy_buffering off;\n    proxy_cache off;\n    proxy_intercept_errors off;\n"
                . "    proxy_read_timeout 300s;\n    client_max_body_size 32k;\n}\n";
        }
        $files['nginx.conf'] = $nginx;
        return $files;
    }

    /** Create a private directory. An exact repeat is a no-op, including the original catalog timestamp. */
    public static function write(string $dir, array $files): void
    {
        if (is_link($dir) || !is_dir(dirname($dir))) {
            throw new RuntimeException('Use a new private output directory under an existing parent.');
        }
        if (file_exists($dir)) {
            self::verify($dir, $files);
            return;
        }
        if (!mkdir($dir, 0700)) {
            throw new RuntimeException('Cannot create output directory.');
        }
        $created = [$dir];
        try {
            foreach ($files as $name => $body) {
                $base = $dir;
                $parts = explode('/', $name);
                array_pop($parts);
                foreach ($parts as $part) {
                    $base .= '/' . $part;
                    if (!is_dir($base)) {
                        if (!mkdir($base, 0755)) {
                            throw new RuntimeException("Cannot create directory for $name.");
                        }
                        $created[] = $base;
                    }
                }
                $path = $dir . '/' . $name;
                $handle = fopen($path, 'xb');
                if (!$handle) {
                    throw new RuntimeException("Cannot create $name.");
                }
                $created[] = $path;
                $written = fwrite($handle, $body);
                if (!fclose($handle) || $written !== strlen($body)) {
                    throw new RuntimeException("Cannot write $name.");
                }
            }
        } catch (\Throwable $e) {
            foreach (array_reverse($created) as $path) {
                is_dir($path) ? @rmdir($path) : @unlink($path);
            }
            throw $e;
        }
    }

    private static function verify(string $dir, array $files): void
    {
        $conflict = new RuntimeException('Output differs or contains unmanaged files. Choose a new --output directory.');
        if (!is_dir($dir)) {
            throw $conflict;
        }
        $iterator = new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS);
        foreach (new \RecursiveIteratorIterator($iterator, \RecursiveIteratorIterator::SELF_FIRST) as $entry) {
            if ($entry->isLink()) {
                throw $conflict;
            }
            if ($entry->isDir()) {
                continue;
            }
            $name = substr($entry->getPathname(), strlen($dir) + 1);
            if (!$entry->isFile() || !isset($files[$name])) {
                throw $conflict;
            }
            $old = file_get_contents($entry->getPathname());
            $new = $files[$name];
            if (in_array($name, ['public/.well-known/ai-catalog.json', 'public/.well-known/ard.json'], true)) {
                $old = self::catalog($old);
                $new = self::catalog($new);
            }
            if ($old !== $new) {
                throw $conflict;
            }
            unset($files[$name]);
        }
        if ($files) {
            throw $conflict;
        }
    }

    public static function catalog(string $json): array
    {
        $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        if (!isset($data['entries'][0]['updatedAt'])) {
            throw new RuntimeException('Invalid catalog.');
        }
        unset($data['entries'][0]['updatedAt']);
        return $data;
    }
}
