<?php

declare(strict_types=1);

namespace Pressmind\Tests\Unit\MCP;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Pressmind\MCP\FieldMapper;
use Pressmind\MCP\ObjectTypeProfiles;
use Pressmind\MCP\ProfileTools;
use Pressmind\MCP\Service\ProfilePrices;
use Pressmind\MCP\Service\ProfileService;
use Pressmind\MCP\Service\SearchService;
use Pressmind\ORM\Object\MediaObject;
use Pressmind\Search\CheapestPrice;
use Pressmind\Search\Condition\MongoDB\OfferState;
use Pressmind\Search\Query;
use Pressmind\Search\Query\Filter;

final class ProfileServiceTest extends TestCase
{
    private function profiles(): ObjectTypeProfiles
    {
        return new ObjectTypeProfiles([
            'enabled' => true, 'default_object_type' => 101,
            'search' => ['language_code' => 'en', 'group_keys' => ['public']],
            'object_types' => [
                101 => [
                    'enabled' => true, 'alias' => 'event', 'tools' => ['search', 'fetch', 'get_categories'],
                    'categories' => ['topic' => 'topic_index'],
                    'fields' => [
                        'title' => ['field' => 'label', 'type' => 'string'],
                        'places' => ['field' => 'links', 'type' => 'objectlink', 'multiple' => true, 'target' => 202],
                        'authors' => ['field' => 'links', 'type' => 'objectlink', 'multiple' => true, 'target' => 303],
                    ],
                ],
                202 => ['enabled' => true, 'alias' => 'place', 'tools' => ['fetch']],
                303 => ['enabled' => false, 'alias' => 'staff', 'tools' => ['fetch']],
            ],
        ]);
    }

    public function testFetchChecksTypeAndEveryLinkAndRestoresSearchGlobals(): void
    {
        $item = $this->createMock(MediaObject::class);
        $item->expects(self::never())->method('getItinerarySteps');
        $item->expects(self::once())->method('getDataForLanguage')->with('en')->willReturn((object) [
            'label' => 'Public event', 'internal' => 'never publish',
            'links' => [(object) ['id_media_object_link' => 2], (object) ['id_media_object_link' => 3]],
        ]);
        $service = new class($this->profiles(), 'https://example.org') extends ProfileService {
            public MediaObject $item;
            public array $calls = [];
            protected function load(int $id): MediaObject
            {
                return $this->item;
            }
            protected function query(Filter $filter): array
            {
                $id = $filter->request['pm-id'];
                $this->calls[] = [$id, Query::$group_keys, $filter->allowed_visibilities];
                return ['items' => $id === '3' ? [] : [['id_media_object' => $id, 'id_object_type' => $id === '1' ? 101 : 202, 'url' => '/item']]];
            }
        };
        $service->item = $item;
        $before = Query::$group_keys;
        $result = json_decode((new ProfileTools($service))->fetch('1'), true);
        self::assertSame(['title' => 'Public event', 'places' => [['object_type' => 'place', 'id' => '2']]], $result['fields']);
        self::assertSame('https://example.org/item', $result['url']);
        self::assertSame([['1', ['public'], [30]], ['2', ['public'], [30]], ['3', ['public'], [30]]], $service->calls);
        self::assertSame($before, Query::$group_keys);
        try {
            $service->execute('fetch', ['id' => '2']);
            self::fail('Mismatched type should not reach ORM.');
        } catch (InvalidArgumentException $e) {
            self::assertSame($before, Query::$group_keys);
        }
    }

    public function testSearchHeadlineRequiresOptInAndFallsBackToName(): void
    {
        $map = new \ReflectionMethod(SearchService::class, 'mapItemToResult');
        $row = ['name' => 'Product', 'headline' => 'Public title'];
        self::assertSame('Product', $map->invoke(new SearchService(), $row)['title']);
        $service = new SearchService(['profile_search_title' => 'headline']);
        self::assertSame('Public title', $map->invoke($service, $row)['title']);
        $row['headline'] = '  ';
        self::assertSame('Product', $map->invoke($service, $row)['title']);
    }

    public function testFetchProjectsOnlySelectedItineraryAndPreservesDayRanges(): void
    {
        $profiles = new ObjectTypeProfiles([
            'enabled' => true, 'default_object_type' => 101, 'search' => ['language_code' => 'en'],
            'object_types' => [101 => [
                'enabled' => true, 'alias' => 'offer', 'tools' => ['fetch'],
                'fields' => ['itinerary' => ['type' => 'text', 'field' => 'route']],
                'touristic' => ['itinerary_section' => 'public_text'],
            ]],
        ]);
        $service = new class($profiles, '') extends ProfileService {
            public MediaObject $item;
            protected function load(int $id): MediaObject { return $this->item; }
            protected function query(Filter $filter): array
            {
                return ['items' => [['id_media_object' => 1, 'id_object_type' => 101]]];
            }
        };
        $item = $service->item = $this->createMock(MediaObject::class);
        $item->method('getDataForLanguage')->willReturn((object) ['route' => 'A–B']);
        $section = static fn($key, $lang, $title) => (object) [
            'varname' => $key, 'language' => $lang,
            'content' => (object) ['headline' => $title, 'description' => '<p>Bus &amp; train</p><p>Arrival</p>'],
        ];
        $public = $section('public_text', 'en', '<b>Start</b>');
        $private = $section('private', 'en', 'Internal');
        $foreign = $section('public_text', 'fr', 'Départ');
        $item->expects(self::once())->method('getItinerarySteps')->willReturn([
            (object) ['type' => 'course', 'id_variant' => 9, 'sections' => [$public]],
            (object) ['type' => 'course', 'board' => [1, 2], 'sections' => [$private, $foreign, $public]],
            (object) ['type' => 'course_port', 'board' => [], 'sections' => [$private]],
            (object) ['type' => 'course_port', 'sections' => [$public]],
        ]);
        $fields = (array) $service->execute('fetch', ['id' => '1'])['fields'];
        self::assertSame('A–B', $fields['itinerary']);
        $text = ['title' => 'Start', 'description' => 'Bus & train Arrival'];
        self::assertSame([
            ['day_from' => 1, 'day_to' => 2] + $text,
            ['day_from' => 4, 'day_to' => 4] + $text,
        ], $fields['itinerary_days']);
    }

    public function testProjectionPreservesZeroFalseAndEditorialStrings(): void
    {
        $data = (object) [
            'text' => '<b>Hall &amp; Park</b>', 'price_text' => 'ab 19,90', 'num' => '0',
            'decimal' => '4.5', 'flag' => 'false', 'date' => '2030-07-12', 'timestamp' => new \DateTimeImmutable('2030-07-12T10:00:00Z'),
            'topic' => [(object) ['id_item' => 't', 'item' => (object) ['name' => 'Arts', 'id_parent' => 'p']]],
            'image' => [new class {
                public string $alt = 'Garden';
                public string $caption = '<b>View from park</b>';
                public function getUri(string $name): string { return '/' . $name . '.png'; }
            }, (object) ['disabled' => true]],
            'download' => new class {
                public string $mime_type = 'application/pdf';
                public function getUri(): string { return '/file.pdf'; }
            },
        ];
        $fields = [];
        foreach (['text' => 'text', 'price_text' => 'string', 'num' => 'integer', 'decimal' => 'float',
            'flag' => 'boolean', 'date' => 'date', 'timestamp' => 'datetime', 'topic' => 'categorytree',
            'image' => 'picture', 'download' => 'file'] as $name => $type) {
            $fields[$name] = ['field' => $name, 'type' => $type];
        }
        $fields['image'] += ['multiple' => true, 'derivative' => 'preview'];
        $out = (new FieldMapper('https://example.org'))->project($data, $fields, static fn() => null);
        self::assertSame('Hall & Park', $out['text']);
        self::assertSame('ab 19,90', $out['price_text']);
        self::assertSame(0, $out['num']);
        self::assertSame(4.5, $out['decimal']);
        self::assertFalse($out['flag']);
        self::assertSame('2030-07-12', $out['date']);
        self::assertSame('2030-07-12T10:00:00+00:00', $out['timestamp']);
        self::assertSame(['id' => 't', 'name' => 'Arts', 'parent_id' => 'p'], $out['topic']);
        self::assertSame([['url' => 'https://example.org/preview.png', 'title' => null, 'alt' => 'Garden', 'caption' => 'View from park']], $out['image']);
        self::assertSame('https://example.org/file.pdf', $out['download']['url']);
    }

    public function testFacetsUseConfiguredAliasesAndHideUnlistedCategories(): void
    {
        $service = new class($this->profiles(), '') extends ProfileService {
            protected function query(Filter $filter): array
            {
                TestCase::assertSame('101', $filter->request['pm-ot']);
                TestCase::assertNull($filter->occupancy);
                return ['categories' => ['private' => [], 'topic_index' => [[
                    (object) ['id_item' => 'a', 'name' => 'Arts', 'id_parent' => null, 'count_in_system' => 4],
                ]]]];
            }
        };
        self::assertSame(['topic'], $service->execute('get_categories', [])['available_fields']);
        self::assertSame('Arts', $service->execute('get_categories', ['field_name' => 'topic'])['categories'][0]['name']);
        $this->expectException(InvalidArgumentException::class);
        $service->execute('get_categories', ['field_name' => 'private']);
    }

    public function testSearchUsesTheSameStateCodesAndLabelsAsPrices(): void
    {
        $map = new \ReflectionMethod(SearchService::class, 'mapItemToResult');
        $mixed = new SearchService(['profile_bookable_only' => false, 'profile_state_labels' => [1 => 'Auf Anfrage', 3 => 'Buchbar']]);
        $item = ['cheapest_price' => (object) ['state' => 200]];
        self::assertArrayNotHasKey('state', $map->invoke(new SearchService(), $item));
        $request = $map->invoke($mixed, $item);
        self::assertSame(1, $request['state']);
        self::assertSame('Auf Anfrage', $request['state_label']);
        $item['cheapest_price']->state = 100;
        $bookable = $map->invoke($mixed, $item);
        self::assertSame(3, $bookable['state']);
        self::assertSame('Buchbar', $bookable['state_label']);
        self::assertSame('Bookable', $map->invoke(new SearchService(['profile_bookable_only' => true]), $item)['state_label']);
    }

    public function testBookableOnlyAppliesToIndexAndPriceRows(): void
    {
        self::assertSame([100], (new OfferState(true))->getQuery()['prices']['$elemMatch']['state']['$in']);
        self::assertSame([100, 200], (new OfferState(false))->getQuery('prices_filter')[0]['$in'][1]);
        $service = new class('EUR') extends ProfilePrices {
            protected function rows(int $id, CheapestPrice $filter, array $order): iterable
            {
                TestCase::assertSame([], $filter->state_fallback_order);
                TestCase::assertSame([2], $filter->occupancies);
                TestCase::assertSame('2099-02-28', $filter->date_to->format('Y-m-d'));
                foreach ([5, 1, 3, 3] as $i => $state) {
                    yield (object) [
                        'state' => $state, 'id_option' => 'opt-' . $i, 'price_total' => 10 + $i, 'id_origin' => Query::$touristic_origin,
                        'date_departure' => new \DateTime('2099-02-01'), 'date_arrival' => null, 'duration' => 5,
                        'is_virtual_created_price' => false, 'option_name' => 'Standard', 'option_occupancy' => 2,
                        'id_date' => 'd', 'id_booking_package' => 'p', 'id_housing_package' => 'h', 'transport_type' => 'BUS',
                    ];
                }
            }
        };
        $settings = ['price_basis' => 'per_person', 'state_labels' => [3 => 'Buchbar', 1 => 'Auf Anfrage']];
        $dates = $service->get(1, ['bookable_only' => true] + $settings, ['month' => '2099-02'], true);
        self::assertSame([12], array_column($dates['dates'], 'price_total'));
        self::assertSame('per_person', $dates['dates'][0]['price_basis']);
        self::assertSame('opt-2', $dates['dates'][0]['id_option']);
        self::assertSame('Buchbar', $dates['dates'][0]['state_label']);
        $prices = $service->get(1, ['bookable_only' => false] + $settings, ['month' => '2099-02'], false);
        self::assertSame(['opt-1', 'opt-2', 'opt-3'], array_column($prices['prices'], 'id_option'));
        self::assertSame(['Auf Anfrage', 'Buchbar', 'Buchbar'], array_column($prices['prices'], 'state_label'));
        self::assertSame([1, 3, 3], array_column($prices['prices'], 'state'));
        self::assertSame([11, 12, 13], array_column($prices['prices'], 'price_total'));
    }
}
