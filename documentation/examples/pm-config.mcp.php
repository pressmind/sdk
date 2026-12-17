<?php

// Example only. Replace IDs and field names with the mappings from your own index.
// In pm-config.php, set $env to the target environment and define $config[$env] first.
// $config[$env]['mcp'] = (require __DIR__ . '/pm-config.mcp.php')['mcp'];
// Date state 2 allows requests. The corresponding price state is 1.
$dateFilter = isset($env) ? ($config[$env]['data']['touristic']['date_filter'] ?? []) : [];
$allowRequests = ($dateFilter['active'] ?? false) === true
    && is_array($dateFilter['allowed_states'] ?? null)
    && in_array(2, $dateFilter['allowed_states'], true);

return [
    'mcp' => [
        'enabled' => true,
        'site_url' => 'https://catalog.example.org',
        'server_name' => 'example-catalog',
        'server_title' => 'Example catalog',
        'description' => 'Find public offers and places.',
        // Generate files with bin/ai-catalog. Use WebsiteDiscovery for the host site's headers and HTML.
        'discovery' => [
            'ai_catalog' => true,
            'ard' => true,
            'http_headers' => true,
            'html_links' => true,
            'json_ld' => true,
            'llms_txt' => true,
            'html_page' => true,
            'robots_agentmap' => true,
        ],
        // Forward POST /mcp, GET /mcp/sse and POST /mcp/message to the same server.
        'mcp_prefix' => 'mcp',
        'transport' => ['sse' => true, 'streamable_http' => true],
        // Experimental, same-origin public tools only. Requires Streamable HTTP.
        'webmcp' => ['enabled' => false],
        // Replace with public questions supported by this installation's enabled profiles.
        'representative_queries' => [
            'Which offers cost up to €500 per person?',
            'Which places are in the Lake District?',
            'What facilities are available at this place?',
        ],
        'locale' => 'en-GB',
        'currency' => 'EUR',
        'search' => [
            'group_keys' => ['public'],
            'language_code' => 'en',
            'touristic_origin' => 0,
        ],
        'pagination' => ['default' => 10, 'max' => 25],
        'default_object_type' => 101,
        'object_types' => [
            101 => [
                'enabled' => true,
                'alias' => 'offer',
                'search_title' => 'headline',
                'description' => 'Offers with dates and prices',
                'tools' => [
                    'search', 'fetch', 'get_categories', 'get_filter_options',
                    'get_calendar', 'get_cheapest_prices', 'get_touristic_options', 'get_starting_points',
                ],
                'filters' => [
                    'query', 'date_from', 'date_to', 'date_expression', 'price_min', 'price_max',
                    'duration_min', 'duration_max', 'occupancy', 'order', 'transport_type', 'board_type',
                ],
                'categories' => [
                    'region' => 'region_default',
                    'topic' => 'topic_default',
                ],
                'fields' => [
                    'title' => ['field' => 'headline_default', 'type' => 'string'],
                    'description' => ['field' => 'description_default', 'type' => 'text'],
                    'images' => ['field' => 'images_default', 'type' => 'picture', 'multiple' => true, 'derivative' => 'teaser'],
                    'places' => ['field' => 'places_default', 'type' => 'objectlink', 'multiple' => true, 'target' => 202],
                ],
                'touristic' => [
                    'price_basis' => 'per_person',
                    'itinerary_section' => 'master_text',
                    'state_labels' => [3 => 'Bookable', 1 => 'On request'],
                    'default_occupancy' => 2,
                    'bookable_only' => !$allowRequests,
                    'results_with_date_range' => 'departures',
                ],
            ],
            202 => [
                'enabled' => true,
                'alias' => 'place',
                'description' => 'Editorial entries without price data',
                'tools' => ['search', 'fetch', 'get_categories'],
                'filters' => ['query'],
                'categories' => ['region' => 'area_default', 'facility' => 'facilities_default'],
                'fields' => [
                    'title' => ['field' => 'name_default', 'type' => 'string'],
                    'facilities' => ['field' => 'facilities_default', 'type' => 'categorytree', 'multiple' => true],
                    'download' => ['field' => 'document_default', 'type' => 'file'],
                ],
            ],
        ],
    ],
];
