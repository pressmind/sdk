<?php

declare(strict_types=1);

namespace Pressmind\MCP\Setup;

use Composer\InstalledVersions;
use InvalidArgumentException;
use Pressmind\MCP\ObjectTypeProfiles;

/** Inspect index metadata without opening a database or copying private application settings. */
final class Configuration
{
    private array $index;
    private array $types = [];

    public function __construct(private array $config)
    {
        $this->index = $config['data']['search_mongodb']['search'] ?? [];
        foreach ($this->index['build_for'] ?? [] as $id => $builds) {
            if (!is_int($id) || $id < 1 || !$builds || !is_array($builds)) {
                continue;
            }
            $categories = [];
            foreach ($this->index['categories'][$id] ?? [] as $field => $_) {
                if (is_string($field) && preg_match('/^[a-zA-Z0-9_]+$/D', $field)) {
                    $categories[$field] = $field;
                }
            }
            $this->types[$id] = [
                'enabled' => false, 'alias' => 'type_' . $id,
                'tools' => $categories ? ['search', 'get_categories'] : ['search'],
                'filters' => ['query'], 'categories' => $categories, 'fields' => [],
            ];
        }
    }

    public function inventory(): array
    {
        $lines = [];
        foreach ($this->types as $id => $type) {
            $lines[] = "Index $id — " . (implode(', ', $type['categories']) ?: 'no categories');
        }
        foreach (array_diff_key($this->config['data']['media_types'] ?? [], $this->types) as $id => $_) {
            if (is_int($id)) {
                $lines[] = "Skipped $id — no build_for entry";
            }
        }
        if (!empty($this->index['groups'])) {
            $lines[] = 'Review mcp.search.group_keys against the public website before enabling.';
        }
        return $lines;
    }

    public function draft(): array
    {
        if (!$this->types) {
            throw new InvalidArgumentException('No indexed types in data.search_mongodb.search.build_for.');
        }
        $url = rtrim($this->config['server']['webserver_http'] ?? '', '/');
        if (!preg_match('~^https?://[a-zA-Z0-9.-]+(?::[0-9]+)?$~D', $url)) {
            $url = '';
        }
        $variants = [];
        foreach ($this->types as $id => $_) {
            foreach ($this->index['build_for'][$id] as $build) {
                $language = $build['language'] ?? null;
                if ($language !== null && (!is_string($language) || !preg_match('/^[a-zA-Z0-9_-]+$/D', $language))) {
                    throw new InvalidArgumentException("Invalid language in build_for for $id.");
                }
                $variants[] = ['language_code' => $language, 'touristic_origin' => (int) ($build['origin'] ?? 0)];
            }
        }
        $search = count(array_unique($variants, SORT_REGULAR)) === 1 ? $variants[0] : [];
        return ['mcp' => [
            'enabled' => false, 'site_url' => $url, 'server_title' => '', 'description' => '',
            'mcp_prefix' => 'mcp', 'transport' => ['streamable_http' => true, 'sse' => true],
            'discovery' => [
                'ai_catalog' => true, 'ard' => true, 'http_headers' => true, 'html_links' => true,
                'json_ld' => true, 'robots_agentmap' => true, 'llms_txt' => true, 'html_page' => true,
            ],
            'webmcp' => ['enabled' => false],
            'search' => $search + ['group_keys' => null],
            'default_object_type' => array_key_first($this->types), 'object_types' => $this->types,
        ]];
    }

    public function profiles(): array
    {
        $mcp = $this->config['mcp'] ?? [];
        if (empty($mcp['enabled'])) {
            throw new InvalidArgumentException('MCP profiles are disabled or missing. Review an existing or legacy block manually.');
        }
        if (!isset($mcp['transport'])) {
            throw new InvalidArgumentException('Set mcp.transport explicitly for HTTP setup.');
        }
        if (!empty($mcp['auth_required'])) {
            throw new InvalidArgumentException('Authenticated deployments require a separate gateway. Public setup refused.');
        }
        new ObjectTypeProfiles($mcp);
        if (!empty($this->index['groups']) && empty($mcp['search']['group_keys'])) {
            throw new InvalidArgumentException('Grouped index. Set public mcp.search.group_keys before publishing.');
        }
        foreach ($mcp['object_types'] as $id => $type) {
            if (($type['enabled'] ?? false) !== true) {
                continue;
            }
            if (!isset($this->types[$id])) {
                throw new InvalidArgumentException("Type $id is missing from build_for.");
            }
            if (array_diff($type['categories'] ?? [], $this->types[$id]['categories'])) {
                throw new InvalidArgumentException("Unknown category mapping for type $id.");
            }
            $matches = false;
            foreach ($this->index['build_for'][$id] as $build) {
                if (($build['language'] ?? null) === ($mcp['search']['language_code'] ?? null)
                    && (int) ($build['origin'] ?? 0) === (int) ($mcp['search']['touristic_origin'] ?? 0)) {
                    $matches = true;
                }
            }
            if (!$matches) {
                throw new InvalidArgumentException("Check language_code and touristic_origin against build_for for $id.");
            }
        }
        return $mcp;
    }

    /** Dependencies of the service, which may run in a separate application. */
    public function runtimeIssues(): array
    {
        $issues = [];
        $manifest = json_decode(file_get_contents(dirname(__DIR__, 4) . '/composer.json'), true, 64, JSON_THROW_ON_ERROR);
        $requirements = $manifest['require'] + ['ext-mongodb' => '*'];
        foreach (array_keys($requirements) as $package) {
            if (!str_starts_with($package, 'ext-')) {
                continue;
            }
            $extension = substr($package, 4);
            if (!extension_loaded($extension)) {
                $issues[] = "Missing PHP extension $extension.";
            }
        }
        foreach (['PhpMcp\Server\Server' => 'php-mcp/server ^2.0', 'MongoDB\Client' => 'mongodb/mongodb'] as $class => $package) {
            if (!class_exists($class)) {
                $issues[] = "Missing $package in this runtime.";
            }
        }
        if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('php-mcp/server')) {
            $version = InstalledVersions::getVersion('php-mcp/server');
            if ($version !== null && !str_starts_with($version, '2.')) {
                $issues[] = 'Use php-mcp/server ^2.0 for the profile server.';
            }
        }
        foreach (['host', 'dbname', 'username', 'password'] as $key) {
            if (!isset($this->config['database'][$key])) {
                $issues[] = "Missing database.$key.";
            }
        }
        $mongo = $this->config['data']['search_mongodb'] ?? [];
        if (empty($mongo['enabled']) || empty($mongo['database']['uri']) || empty($mongo['database']['db'])) {
            $issues[] = 'Check data.search_mongodb.enabled and database.uri/db.';
        }
        return $issues;
    }
}
