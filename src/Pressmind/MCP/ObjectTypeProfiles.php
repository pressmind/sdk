<?php

declare(strict_types=1);

namespace Pressmind\MCP;

use InvalidArgumentException;
use Pressmind\MCP\Service\NaturalDateRangeParser;

/** Opt-in allowlist shared by discovery and tool execution. */
final class ObjectTypeProfiles
{
    public const TOOLS = [
        'search', 'fetch', 'get_categories', 'get_filter_options', 'get_calendar',
        'get_cheapest_prices', 'get_touristic_options', 'get_starting_points',
    ];
    public const FILTERS = [
        'query', 'date_from', 'date_to', 'date_expression', 'price_min', 'price_max',
        'duration_min', 'duration_max', 'occupancy', 'transport_type', 'board_type', 'order',
    ];

    private array $types = [];
    private array $aliases = [];
    public readonly int $defaultType;
    public readonly int $pageSize;
    public readonly int $maxPageSize;

    public static function fromConfig(array $mcp): ?self
    {
        if (!array_key_exists('enabled', $mcp) && !array_key_exists('object_types', $mcp)) {
            return null;
        }
        return new self($mcp);
    }

    public function __construct(public readonly array $config)
    {
        if (($config['enabled'] ?? false) !== true || !is_array($config['object_types'] ?? null)) {
            throw new InvalidArgumentException('MCP disabled or missing mcp.object_types.');
        }
        $this->maxPageSize = $config['pagination']['max'] ?? 25;
        $this->pageSize = $config['pagination']['default'] ?? min(10, $this->maxPageSize);
        if ($this->pageSize < 1 || $this->pageSize > $this->maxPageSize || $this->maxPageSize > 100) {
            throw new InvalidArgumentException('Invalid MCP pagination limits.');
        }
        foreach ($config['object_types'] as $id => $type) {
            if (($type['enabled'] ?? false) !== true) {
                continue;
            }
            $type += ['filters' => [], 'categories' => [], 'fields' => [], 'tools' => []];
            $alias = $type['alias'] ?? '';
            if (!is_int($id) || $id < 1 || !preg_match('/^[a-z][a-z0-9_]*$/D', $alias) || isset($this->aliases[$alias])) {
                throw new InvalidArgumentException('Expected positive object type ID and unique MCP alias.');
            }
            if (!$type['tools'] || array_diff($type['tools'], self::TOOLS) || array_diff($type['filters'], self::FILTERS)) {
                throw new InvalidArgumentException("Invalid MCP tools or filters for $alias.");
            }
            if (!in_array($type['search_title'] ?? 'name', ['name', 'headline'], true)) {
                throw new InvalidArgumentException("Invalid search title for $alias.");
            }
            $section = $type['touristic']['itinerary_section'] ?? null;
            if ($section !== null && (!is_string($section) || !preg_match('/^[a-zA-Z0-9_]+$/D', $section)
                || array_key_exists('itinerary_days', $type['fields']))) {
                throw new InvalidArgumentException("Invalid itinerary section or duplicate itinerary_days field for $alias.");
            }
            $basis = $type['touristic']['price_basis'] ?? 'unspecified';
            if (!is_string($basis) || !preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $basis)) {
                throw new InvalidArgumentException("Invalid price basis for $alias.");
            }
            $labels = $type['touristic']['state_labels'] ?? [];
            if (!is_array($labels)) {
                throw new InvalidArgumentException("Expected availability labels by state for $alias.");
            }
            foreach ($labels as $state => $label) {
                if (!is_int($state) || !is_string($label) || trim($label) === '') {
                    throw new InvalidArgumentException("Invalid availability label for $alias.");
                }
            }
            foreach ($type['categories'] as $key => $field) {
                if (!preg_match('/^[a-zA-Z0-9_]+$/D', (string) $key) || !preg_match('/^[a-zA-Z0-9_]+$/D', $field)) {
                    throw new InvalidArgumentException("Invalid category mapping for $alias.");
                }
            }
            foreach ($type['fields'] as $field) {
                FieldMapper::validate($field);
            }
            $this->types[$id] = $type;
            $this->aliases[$alias] = $id;
        }
        $this->defaultType = $config['default_object_type'] ?? array_key_first($this->types) ?? 0;
        if (!isset($this->types[$this->defaultType])) {
            throw new InvalidArgumentException('MCP requires an enabled default object type.');
        }
    }

    public function forTool(string $name): array
    {
        return array_filter($this->types, static fn(array $p) => in_array($name, $p['tools'], true));
    }

    public function resolve(string $tool, ?string $alias): int
    {
        $id = $alias === null ? $this->defaultType : ($this->aliases[$alias] ?? 0);
        if (!isset($this->forTool($tool)[$id])) {
            throw new InvalidArgumentException('Object type unavailable for this tool.');
        }
        return $id;
    }

    public function type(int $id): array
    {
        return $this->types[$id] ?? throw new InvalidArgumentException('Object type unavailable.');
    }

    public function searchArguments(int $id, array $args): array
    {
        $type = $this->forTool('search')[$id] ?? throw new InvalidArgumentException('Search unavailable.');
        $allowed = array_merge($type['filters'], ['page', 'page_size', 'categories']);
        if (array_diff(array_keys($args), $allowed)) {
            throw new InvalidArgumentException('Filter unavailable for this object type.');
        }
        $args += ['page' => 1, 'page_size' => $this->pageSize, 'object_type' => (string) $id];
        if ($args['page'] < 1 || $args['page'] > 10000 || $args['page_size'] < 1 || $args['page_size'] > $this->maxPageSize) {
            throw new InvalidArgumentException('Invalid pagination.');
        }
        $categories = $args['categories'] ?? [];
        unset($args['categories']);
        foreach ($categories as $key => $value) {
            if (!isset($type['categories'][$key]) || !is_string($value) || !preg_match('/^[a-zA-Z0-9_-]{1,100}$/D', $value)) {
                throw new InvalidArgumentException('Unknown category or invalid ID. Use get_categories.');
            }
            $args['categories'][$type['categories'][$key]] = $value;
        }
        // Editorial objects do not require a touristic price index.
        $args['occupancy'] ??= $type['touristic']['default_occupancy'] ?? (isset($type['touristic']) ? 2 : 0);
        return self::ranges($args);
    }

    public static function ranges(array $args): array
    {
        if (isset($args['date_expression']) && (isset($args['date_from']) || isset($args['date_to']) ||
            !NaturalDateRangeParser::parse($args['date_expression']))) {
            throw new InvalidArgumentException('Use one date expression or two explicit dates.');
        }
        if (isset($args['date_from']) || isset($args['date_to'])) {
            foreach (['date_from', 'date_to'] as $key) {
                $value = $args[$key] ?? '';
                $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
                if (!$date || $date->format('Y-m-d') !== $value) {
                    throw new InvalidArgumentException('Supply date_from and date_to as YYYY-MM-DD.');
                }
            }
            if ($args['date_from'] > $args['date_to']) {
                throw new InvalidArgumentException('date_from exceeds date_to.');
            }
        }
        // The shop query accepts only paired bounds.
        foreach (['price' => 9999999, 'duration' => 365] as $key => $max) {
            if (isset($args[$key . '_min']) || isset($args[$key . '_max'])) {
                $args[$key . '_min'] ??= 1;
                $args[$key . '_max'] ??= $max;
                if ($args[$key . '_min'] > $args[$key . '_max'] || $args[$key . '_max'] < 1) {
                    throw new InvalidArgumentException("Invalid $key range.");
                }
            }
        }
        return $args;
    }
}
