<?php

declare(strict_types=1);

namespace Pressmind\Tests\Unit\MCP;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Pressmind\MCP\ObjectTypeProfiles;
use Pressmind\MCP\ProfileTools;
use Pressmind\MCP\ServerFactory;
use Pressmind\MCP\Discovery\AiCatalogGenerator;
use Pressmind\MCP\Discovery\ServerCardGenerator;
use Pressmind\MCP\Discovery\ProfileToolProvider;

final class ObjectTypeProfilesTest extends TestCase
{
    private function config(): array
    {
        return [
            'enabled' => true, 'default_object_type' => 42, 'currency' => 'EUR',
            'search' => ['group_keys' => ['private-group']],
            'pagination' => ['default' => 3, 'max' => 7],
            'object_types' => [
                42 => [
                    'enabled' => true, 'alias' => 'trip', 'description' => 'Bookable offers',
                    'tools' => ['search', 'fetch', 'get_calendar', 'get_categories'],
                    'filters' => ['query', 'price_max', 'duration_min', 'date_from', 'date_to'],
                    'categories' => ['region' => 'region_default'],
                    'touristic' => ['price_basis' => 'per_unit', 'default_occupancy' => 2, 'bookable_only' => true],
                ],
                55 => [
                    'enabled' => true, 'alias' => 'article', 'tools' => ['search', 'fetch'],
                    'filters' => ['query'], 'categories' => ['class' => 'class_default'],
                ],
                99 => ['enabled' => false, 'alias' => 'employee', 'tools' => ['fetch']],
            ],
        ];
    }

    public function testConfiguredDiscoveryAndServerHaveIdenticalTools(): void
    {
        $config = $this->config();
        $config['object_types'][42]['touristic']['itinerary_section'] = 'public_program';
        $provider = new ProfileToolProvider(new ObjectTypeProfiles($config));
        $options = ['site_url' => 'https://example.org'];
        $card = (new ServerCardGenerator($provider))->build($options);
        $catalog = (new AiCatalogGenerator($provider))->build($options);
        self::assertSame(array_column($card['tools'], 'name'), $catalog['entries'][0]['capabilities']);
        self::assertArrayNotHasKey('representativeQueries', $catalog['entries'][0]);
        self::assertEqualsCanonicalizing(['search', 'fetch', 'get_calendar', 'get_categories'], $catalog['entries'][0]['capabilities']);
        self::assertStringNotContainsString('employee', json_encode($card));
        self::assertStringNotContainsString('private-group', json_encode($card));
        $tools = array_column($card['tools'], 'inputSchema', 'name');
        self::assertStringContainsString('itinerary_days', $tools['fetch']['properties']['object_type']['description']);
        self::assertStringNotContainsString('public_program', json_encode($card));
        self::assertSame(['trip', 'article'], $tools['search']['properties']['object_type']['enum']);
        self::assertSame(['trip'], $tools['get_calendar']['properties']['object_type']['enum']);
        self::assertSame(7, $tools['search']['properties']['page_size']['maximum']);
        self::assertStringContainsString('per_unit', $tools['search']['properties']['object_type']['description']);
        self::assertStringContainsString('bookable only', $tools['search']['properties']['object_type']['description']);
        self::assertStringContainsString('full-text', $tools['search']['properties']['categories']['description']);
        self::assertArrayNotHasKey('board_type', $tools['search']['properties']);
        if (class_exists(\PhpMcp\Server\Server::class)) {
            $server = ServerFactory::create(['mcp' => $config] + $options);
            $actual = [];
            foreach ($server->getRegistry()->allTools() as $tool) {
                $actual[] = $tool->toArray();
            }
            self::assertSame($card['tools'], $actual);
        }
    }

    public function testSearchUsesOnlySelectedProfileAndCompletesRanges(): void
    {
        $profiles = new ObjectTypeProfiles($this->config());
        $args = $profiles->searchArguments(42, ['categories' => ['region' => 'r1'], 'price_max' => 2000, 'duration_min' => 5]);
        self::assertSame('42', $args['object_type']);
        self::assertSame(['region_default' => 'r1'], $args['categories']);
        self::assertSame(3, $args['page_size']);
        self::assertSame(1, $args['price_min']);
        self::assertSame(365, $args['duration_max']);
        self::assertSame(0, $profiles->searchArguments(55, [])['occupancy']);
    }

    public function testAvailabilityLabelsRequireAMapping(): void
    {
        $config = $this->config();
        $config['object_types'][42]['touristic']['state_labels'] = 'Bookable';
        $this->expectException(InvalidArgumentException::class);
        new ObjectTypeProfiles($config);
    }

    public function testInvalidConfigAndCallsFailClosed(): void
    {
        $config = $this->config();
        $profiles = new ObjectTypeProfiles($config);
        foreach ([
            fn() => new ObjectTypeProfiles(['enabled' => false] + $config),
            fn() => new ObjectTypeProfiles(array_replace_recursive($config, ['object_types' => [42 => ['search_title' => 'internal']]])),
            fn() => new ObjectTypeProfiles(array_replace_recursive($config, ['object_types' => [42 => ['touristic' => ['itinerary_section' => '*']]]])),
            fn() => new ObjectTypeProfiles(['object_types' => []] + $config),
            fn() => new ObjectTypeProfiles(['default_object_type' => 99] + $config),
            fn() => $profiles->resolve('fetch', 'employee'),
            fn() => $profiles->resolve('get_calendar', 'article'),
            fn() => $profiles->searchArguments(55, ['price_max' => 1000]),
            fn() => $profiles->searchArguments(55, ['categories' => ['region' => 'r1']]),
            fn() => $profiles->searchArguments(42, ['object_type' => '99']),
            fn() => $profiles->searchArguments(42, ['date_from' => '2027-02-29', 'date_to' => '2027-03-01']),
            fn() => $profiles->searchArguments(42, ['page_size' => 8]),
        ] as $call) {
            try {
                $call();
                self::fail('Expected disallowed configuration or input to be rejected.');
            } catch (InvalidArgumentException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
        }
    }
}
