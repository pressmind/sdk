<?php

namespace Pressmind\Tests\Unit\ORM\Object;

use DateTimeImmutable;
use InvalidArgumentException;
use Pressmind\DB\Adapter\AdapterInterface;
use Pressmind\ORM\Object\MediaObject;
use Pressmind\ORM\Object\MediaType\AbstractMediaType;
use Pressmind\Registry;
use Pressmind\Tests\Unit\AbstractTestCase;

class DepartureSectionAccessTest extends AbstractTestCase
{
    private function installPeriods(array $periods, bool $relative = false): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('fetchAll')->willReturnCallback(function ($sql, $params) use ($periods, $relative) {
            self::assertSame([12, 'de', 'beschreibung'], $params);
            $rows = [];
            foreach ($periods as [$from, $to, $value]) {
                $rows[] = (object) [
                    'var_name' => 'beschreibung', 'section' => 'dynamic', 'language' => 'de',
                    'valid_from_departure' => $from, 'valid_to_departure' => $to,
                    'value' => json_encode($value), 'field_columns' => null,
                    'relative_date' => (int) $relative,
                ];
            }
            return $rows;
        });
        Registry::getInstance()->add('db', $db);
    }

    private function makeContent(): AbstractMediaType
    {
        $data = new class extends AbstractMediaType {
            protected $_definitions = ['properties' => [
                'beschreibung_dynamic' => ['type' => 'computed', 'dynamic_var_name' => 'beschreibung'],
                'normal_dynamic' => ['type' => 'string'],
            ]];
        };
        $data->id_media_object = 12;
        $data->language = 'de';
        return $data;
    }

    public function testLanguageViewsSelectInclusiveDatesAndPreserveFalsyValues(): void
    {
        $this->installPeriods([
            ['2027-01-01', '2027-01-01', 0],
            ['2027-03-01', '2027-04-30', false],
            ['2027-05-01', null, ''],
        ]);
        $content = $this->makeContent();
        $hotel = new MediaObject(null, false, new DateTimeImmutable('2027-01-01'));
        $hotel->data = [$content];
        $winter = $hotel->getDataLanguage('DE');
        $spring = $hotel->getDataForLanguage('de', '2027-04-30');
        self::assertSame(0, $winter->beschreibung_dynamic ?? 'missing');
        self::assertFalse($spring->beschreibung_dynamic ?? true);
        self::assertSame('', $hotel->getDataForLanguage('de', '2035-09-10')->beschreibung_dynamic);
        self::assertNull($content->beschreibung_dynamic);
        self::assertCount(3, $winter->getDynamicSection('beschreibung_dynamic'));
        self::assertSame([], $winter->getDynamicSection('beschreibung_dynamic', '2027-01-02'));
        self::assertSame([], $winter->getDynamicSection('beschreibung_dynamic', '2026-12-31'));
        self::assertFalse($winter->getDynamicSection('beschreibung_dynamic', '2035-09-10')[0]['possibly_outdated']);
        self::assertNull($hotel->getDataForLanguage('fr'));
    }

    public function testOpenBeginningLastClosedSeasonAndOrdinaryDynamicName(): void
    {
        $this->installPeriods([[null, '2028-02-29', 'winter']]);
        $content = $this->makeContent();
        $content->normal_dynamic = 'ordinary';
        $dated = $content->withDepartureDate('2028-03-01');
        self::assertSame('ordinary', $dated->normal_dynamic);
        self::assertSame([], $dated->getDynamicSection('normal_dynamic'));
        self::assertSame('winter', $dated->beschreibung_dynamic);
        self::assertTrue($dated->getDynamicSection('beschreibung_dynamic', '2028-03-01')[0]['possibly_outdated']);
        self::assertFalse($dated->getDynamicSection('beschreibung_dynamic', '2020-03-01')[0]['possibly_outdated']);
    }

    public function testAnnualSeasonAndCatalogAlwaysAgreeAndDoNotExpire(): void
    {
        $this->installPeriods([['2000-05-02', '2000-10-31', 's'], ['2000-11-01', '2000-04-30', 'w']], true);
        $content = $this->makeContent();
        $hotel = new MediaObject(null, false, false, '2028-02-29');
        $hotel->departure_periods = [
            ['id' => 'w', 'relative_date' => true, 'valid_from_departure' => '11-01', 'valid_to_departure' => '04-30',
                'assignments' => [['id_tree' => '12', 'items' => [['id' => 'catalog']]]]],
            ['id' => 's', 'relative_date' => true, 'valid_from_departure' => '05-02', 'valid_to_departure' => '10-31', 'assignments' => []],
        ];
        self::assertSame('catalog', $hotel->getDeparturePeriod()['assignments'][0]['items'][0]['id']);
        $all = $content->getDynamicSection('beschreibung_dynamic');
        self::assertTrue($all[0]['relative_date']);
        self::assertSame('04-30', $all[1]['valid_to_departure']);
        foreach (['2026-11-01' => 'w', '2027-04-30' => 'w', '2028-02-29' => 'w', '2029-05-01' => null,
            '2030-05-02' => 's', '2031-10-31' => 's', '2031-12-31' => 'w'] as $date => $expected) {
            self::assertSame($expected, $hotel->getDeparturePeriod($date)['id'] ?? null);
            self::assertSame($expected, $content->withDepartureDate($date)->beschreibung_dynamic);
            $rows = $content->getDynamicSection('beschreibung_dynamic', $date);
            self::assertSame($expected === null ? [] : [false], array_column($rows, 'possibly_outdated'));
        }
    }

    public function testInvalidCalendarDateIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new MediaObject(departureDate: '2027-02-29');
    }

    public function testFixedCatalogPeriodsCanBeUnsortedAndKeepTheLastClosedPeriod(): void
    {
        $hotel = new MediaObject();
        $hotel->departure_periods = [
            ['id' => 'summer', 'valid_from_departure' => '2027-05-02', 'valid_to_departure' => '2027-10-31'],
            ['id' => 'winter', 'valid_from_departure' => null, 'valid_to_departure' => '2027-04-30'],
        ];
        self::assertNull($hotel->getDeparturePeriod());
        self::assertSame('winter', $hotel->getDeparturePeriod('2027-04-30')['id']);
        self::assertNull($hotel->getDeparturePeriod('2027-05-01'));
        self::assertFalse($hotel->getDeparturePeriod('2027-10-31')['possibly_outdated']);
        $expired = $hotel->getDeparturePeriod(new DateTimeImmutable('2027-11-01'));
        self::assertSame('summer', $expired['id']);
        self::assertTrue($expired['possibly_outdated']);
    }

    public function testNewFieldCanBeReadUsingLegacyGeneratedClass(): void
    {
        $this->installPeriods([[null, null, false]]);
        $legacy = new class extends AbstractMediaType {
            protected $_definitions = ['properties' => []];
        };
        $legacy->id_media_object = 12;
        $legacy->language = 'de';
        $dated = $legacy->withDepartureDate('2028-01-01');
        self::assertFalse($dated->beschreibung_dynamic ?? true);
        self::assertFalse($dated->getDynamicSection('beschreibung_dynamic')[0]['value']);
    }

    public function testDatedObjectAndSelectedRowAgreeOnOutdatedState(): void
    {
        $this->installPeriods([['2027-01-01', '2027-01-31', 'winter']]);
        $hotel = new MediaObject(departureDate: '2027-02-01');
        $hotel->section_control = \Pressmind\Import\MediaObject::extractSectionControl([
            (object) ['section_control' => true, 'section' => 'dynamic', 'var_name' => 'Beschreibung',
                'valid_from_departure' => '2027-01-01', 'valid_to_departure' => '2027-01-31'],
        ]);
        $hotel->data = [$this->makeContent()];
        self::assertTrue($hotel->isSectionControlled('Beschreibung'));
        self::assertTrue($hotel->isPossiblyOutdated('Beschreibung', 'DE'));
        self::assertFalse($hotel->isPossiblyOutdated('Beschreibung', 'fr'));
    }

    public function testOldClassMapsPropertyToOriginalWebcoreName(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('fetchAll')->willReturnCallback(function ($sql, $params) {
            if (count($params) === 2) {
                return [(object) ['var_name' => 'Hotel-Info']];
            }
            if ($params[2] === 'Hotel-Info') {
                return [(object) ['var_name' => 'Hotel-Info', 'section' => 'dynamic', 'language' => 'de',
                    'valid_from_departure' => null, 'valid_to_departure' => null,
                    'value' => '"hotel"', 'field_columns' => null]];
            }
            return [];
        });
        Registry::getInstance()->add('db', $db);
        $old = $this->makeContent()->withDepartureDate('2027-01-01');
        self::assertSame('hotel', $old->hotel_info_dynamic);
    }

    public function testLoadingOldObjectCacheWithoutControlledProperty(): void
    {
        $this->installPeriods([[null, null, 'imported']]);
        $content = $this->makeContent();
        $content->fromCache((object) ['normal_dynamic' => 'ordinary']);
        self::assertSame('imported', $content->withDepartureDate('2027-06-30')->beschreibung_dynamic);
    }
}
