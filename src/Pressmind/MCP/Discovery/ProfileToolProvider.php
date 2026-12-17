<?php

declare(strict_types=1);

namespace Pressmind\MCP\Discovery;

use Pressmind\MCP\ObjectTypeProfiles;
use Pressmind\MCP\ProfileTools;

/** One schema source for the static discovery documents and MCP tools/list. */
final class ProfileToolProvider extends ToolMetadataProvider
{
    public function __construct(private ObjectTypeProfiles $profiles)
    {
        parent::__construct([ProfileTools::class]);
    }

    public function getTools(): array
    {
        $tools = [];
        foreach (parent::getTools() as $tool) {
            $name = $tool['name'];
            $types = $this->profiles->forTool($name);
            if (!$types) {
                continue;
            }

            $aliases = [];
            $filters = [];
            $categories = [];
            $descriptions = [];
            foreach ($types as $id => $type) {
                $aliases[$id] = $type['alias'];
                $keys = array_keys($type['categories']);
                $filters = array_merge($filters, $type['filters']);
                $categories = array_merge($categories, $keys);
                $line = $type['alias'] . ' – ' . rtrim($type['description'] ?? $type['alias'], '. ');
                if (isset($type['touristic']['price_basis']) && in_array($name, ['search', 'get_filter_options', 'get_cheapest_prices', 'get_calendar'], true)) {
                    $line .= '. Price basis: ' . $type['touristic']['price_basis'];
                }
                if ($name === 'fetch' && isset($type['touristic']['itinerary_section'])) {
                    $line .= '. fields.itinerary_days lists day_from, day_to, title and description when available';
                }
                if ($name === 'search') {
                    if (isset($type['touristic'])) {
                        $line .= ($type['touristic']['bookable_only'] ?? true)
                            ? '. Availability: bookable only'
                            : '. Availability: bookable and on request. Check state_label for the displayed price';
                    }
                    $line .= '. Filters: ' . implode(', ', $type['filters']);
                }
                if ($keys && in_array($name, ['search', 'get_categories'], true)) {
                    $line .= '. Categories: ' . implode(', ', $keys);
                }
                $descriptions[] = $line;
            }

            $schema = $tool['inputSchema'];
            $schema['additionalProperties'] = false;
            $properties = &$schema['properties'];
            $properties['object_type'] = [
                'type' => 'string', 'enum' => array_values($aliases),
                'description' => implode("\n", $descriptions),
            ];
            if (isset($aliases[$this->profiles->defaultType])) {
                $properties['object_type']['default'] = $aliases[$this->profiles->defaultType];
            } else {
                $schema['required'][] = 'object_type';
            }
            if ($name === 'search') {
                foreach (array_diff(ObjectTypeProfiles::FILTERS, $filters) as $key) {
                    unset($properties[$key]);
                }
                $properties['page_size'] += ['default' => $this->profiles->pageSize, 'maximum' => $this->profiles->maxPageSize];
                $properties['categories'] = [
                    'type' => 'object', 'additionalProperties' => false,
                    'description' => 'For an exact filter, use get_categories and pass the category alias and ID here. Omit query unless you also want a full-text match.',
                ];
                foreach (array_unique($categories) as $alias) {
                    $properties['categories']['properties'][$alias] = ['type' => 'string', 'pattern' => '^[a-zA-Z0-9_-]{1,100}$'];
                }
                if (!$categories) {
                    unset($properties['categories']);
                }
            }
            if ($name === 'get_categories' && $categories) {
                $properties['field_name']['enum'] = array_values(array_unique($categories));
            }
            foreach ($properties as $key => &$property) {
                $property += match ($key) {
                    'id' => ['pattern' => '^[1-9][0-9]{0,17}$', 'description' => 'Public object ID returned by search.'],
                    'page' => ['minimum' => 1, 'maximum' => 10000, 'description' => 'Page number starting at 1.'],
                    'page_size' => ['minimum' => 1, 'description' => 'Results per page.'],
                    'limit' => ['minimum' => 1, 'maximum' => 100, 'description' => 'Maximum number of prices.'],
                    'query' => ['maxLength' => 256, 'description' => 'Full-text keyword. A mention in the text does not imply category membership. Omit to list all.'],
                    'occupancy' => ['minimum' => 1, 'maximum' => 100, 'description' => 'Persons per unit, e.g. 2.'],
                    'month' => ['pattern' => '^[0-9]{4}-(0[1-9]|1[0-2])$', 'description' => 'Departure month, e.g. 2027-07.'],
                    'date_from', 'date_to' => ['format' => 'date', 'description' => 'Inclusive departure date. Supply both bounds as YYYY-MM-DD.'],
                    'date_expression' => ['maxLength' => 80, 'description' => 'Relative range such as next month instead of explicit dates.'],
                    'price_min', 'price_max' => ['minimum' => $key === 'price_min' ? 0 : 1, 'maximum' => 9999999,
                        'description' => 'Inclusive price bound ' . ($this->profiles->config['currency'] ?? '')],
                    'duration_min', 'duration_max' => ['minimum' => 1, 'maximum' => 365, 'description' => 'Inclusive duration bound in days.'],
                    'order' => ['enum' => ['price-asc', 'price-desc', 'date_departure-asc', 'date_departure-desc'], 'description' => 'Sort by price or departure.'],
                    'field_name' => ['description' => 'Category alias for this type. Omit to discover aliases.'],
                    'type' => ['enum' => ['extra', 'ticket', 'sightseeing'], 'description' => 'Option type. Omit for all.'],
                    'parent_id', 'id_booking_package', 'board_type', 'transport_type' => [
                        'pattern' => '^[a-zA-Z0-9_-]{1,100}$', 'description' => 'Use an ID or code from the matching object or filter list.',
                    ],
                    default => [],
                };
            }
            unset($property, $properties);
            $tool['inputSchema'] = $schema;
            $tools[] = $tool;
        }
        return $tools;
    }
}
