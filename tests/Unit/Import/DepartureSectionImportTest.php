<?php

namespace Pressmind\Tests\Unit\Import;

use PHPUnit\Framework\Attributes\DataProvider;
use Pressmind\DB\Adapter\AdapterInterface;
use Pressmind\Import\MediaObjectData;
use Pressmind\ORM\Object\MediaType\AbstractMediaType;
use Pressmind\Registry;
use Pressmind\Tests\Unit\AbstractTestCase;

class DepartureSectionImportTest extends AbstractTestCase
{
    private function field(string $language, ?string $from, ?string $to, $value): object
    {
        return (object) [
            'section_control' => true, 'section' => 'dynamic', 'var_name' => 'beschreibung',
            'type' => 'text', 'language' => $language, 'valid_from_departure' => $from,
            'valid_to_departure' => $to, 'value' => $value,
            'sections' => [(object) ['id' => 'dynamic', 'name' => 'dynamic', 'language' => $language]],
        ];
    }

    private function import(array $fields): array
    {
        if (!class_exists('Custom\\MediaType\\Seasonalfixture', false)) {
            class_alias(DepartureImportMediaType::class, 'Custom\\MediaType\\Seasonalfixture');
        }
        Registry::getInstance()->add('config', $this->createMockConfig(['logging' => ['mode' => 'OFF'], 'data' => [
            'languages' => ['default' => 'de', 'allowed' => ['de', 'en']],
            'media_types' => [10 => 'Seasonalfixture'], 'sections' => ['replace' => []],
        ]]));
        return (new MediaObjectData((object) ['id_media_objects_data_type' => 10, 'data' => $fields], 123, 'full'))->import();
    }

    public function testSeasonalImportReplacesSnapshotAndKeepsValuesAndLanguages(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('inTransaction')->willReturn(true);
        $db->method('fetchOne')->willReturn(123);
        $db->expects($this->once())->method('delete')->with('pmt2core_media_object_dynamic_sections', ['id_media_object = ?', 123]);
        $rows = [];
        $db->expects($this->once())->method('batchInsert')->willReturnCallback(static function ($table, $columns, $values) use (&$rows) {
            foreach ($values as $row) {
                $rows[] = array_combine($columns, $row);
            }
            return count($rows);
        });
        Registry::getInstance()->add('db', $db);
        $english = $this->field('EN', null, null, [(object) ['v' => 0]]);
        $english->type = 'key_value';
        $english->columns = [(object) ['var_name' => 'v']];
        $result = $this->import([
            $this->field('DE', null, '2027-04-30', 'Winter'),
            $this->field('DE', '2027-05-01', null, null),
            $english, $this->field('FR', null, null, 'exclu'),
        ]);
        $this->assertSame(['de', 'en'], array_values($result['languages']));
        $this->assertSame(['de', 'de', 'en'], array_column($rows, 'language'));
        $this->assertSame(['"Winter"', 'null', '[{"v":0}]'], array_column($rows, 'value'));
        $this->assertSame('[{"var_name":"v"}]', $rows[2]['field_columns']);
        $this->assertSame([null, '2027-05-01', null], array_column($rows, 'valid_from_departure'));
    }

    public function testSeasonalRelationsRetainObjectDependenciesAndRepeatedFormColumns(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('inTransaction')->willReturn(true);
        $db->method('fetchOne')->willReturn(123);
        $db->expects($this->once())->method('batchInsert')->willReturnCallback(function ($table, $columns, $values) {
            $form = array_combine($columns, $values[1]);
            $this->assertSame(['text', 'teaser'], array_column(json_decode($form['field_columns'], true), 'varName'));
            return count($values);
        });
        Registry::getInstance()->add('db', $db);
        $link = $this->field('DE', null, null, (object) ['objects' => [812]]);
        $link->var_name = 'verweis';
        $link->type = 'objectlink';
        $link->id_object_type = 10;
        $form = $this->field('DE', null, null, []);
        $form->var_name = 'zusatz';
        $form->type = 'repeated_form';
        $form->repeated_form = (object) [
            'fields' => [(object) ['varName' => 'text', 'type' => 'string']],
            'ibe_teaser' => [(object) ['varName' => 'teaser', 'type' => 'string']],
        ];
        $result = $this->import([$link, $form]);
        $this->assertSame([812], $result['linked_media_object_ids']);
    }

    public static function invalidIntervals(): array
    {
        return [
            'inclusive end overlaps next start' => ['2027-01-15', '2027-02-01'],
            'duplicate' => ['2027-01-01', '2027-01-15'],
            'open beginning overlaps preceding interval' => [null, '2027-12-31'],
            'reversed' => ['2027-03-01', '2027-02-01'],
            'invalid leap day' => ['2027-02-29', null],
            'invalid format' => ['01.05.2027', null],
        ];
    }

    public function testAnnualDatesUseLeapYearOnlyForStorage(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('inTransaction')->willReturn(true);
        $db->method('fetchOne')->willReturn(123);
        $db->expects($this->once())->method('batchInsert')->willReturnCallback(function ($table, $columns, $rows) {
            $this->assertSame([1, 1], array_column($rows, 'relative_date'));
            $this->assertSame(['2000-11-01', '2000-03-01'], array_column($rows, 'valid_from_departure'));
            $this->assertSame(['2000-02-29', '2000-10-31'], array_column($rows, 'valid_to_departure'));
            return count($rows);
        });
        Registry::getInstance()->add('db', $db);
        $winter = $this->field('de', '11-01', '02-29', 'Winter');
        $summer = $this->field('de', '03-01', '10-31', 'Sommer');
        $winter->relative_date = $summer->relative_date = true;
        $this->import([$winter, $summer]);
    }

    public static function invalidAnnualDates(): array
    {
        return [
            ['04-30', '10-31', true], ['01-11', '02-10', true], ['12-01', '03-31', true],
            ['05-01', null, true], ['05-01', '09-31', true], ['2027-05-01', '2027-10-01', false],
        ];
    }

    public function testLanguageCannotSwitchAnObjectToAnotherDateMode(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects($this->never())->method('batchInsert');
        Registry::getInstance()->add('db', $db);
        $winter = $this->field('de', '11-01', '04-30', 'Winter');
        $winter->relative_date = true;
        $this->expectException(\UnexpectedValueException::class);
        $this->import([$winter, $this->field('en', '2027-01-01', null, 'Winter')]);
    }

    #[DataProvider('invalidAnnualDates')]
    public function testAnnualDatesRejectOverlapsMissingBoundsAndMixedModes($from, $to, $relative): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->expects($this->never())->method('batchInsert');
        Registry::getInstance()->add('db', $db);
        $winter = $this->field('de', '11-01', '04-30', 'Winter');
        $winter->relative_date = true;
        $other = $this->field('de', $from, $to, 'Other');
        $other->relative_date = $relative;
        $this->expectException(\UnexpectedValueException::class);
        $this->import([$winter, $other]);
    }

    #[DataProvider('invalidIntervals')]
    public function testInvalidIntervalsRollBackBeforeReplacingTheSnapshot($from, $to): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('fetchAll')->willReturn([]);
        $db->expects($this->once())->method('beginTransaction');
        $db->expects($this->once())->method('rollback');
        $db->expects($this->never())->method('commit');
        $db->expects($this->never())->method('delete');
        $db->expects($this->never())->method('batchInsert');
        Registry::getInstance()->add('db', $db);
        $this->expectException(\UnexpectedValueException::class);
        $this->import([
            $this->field('DE', '2027-01-01', '2027-01-15', 'A'),
            $this->field('DE', $from, $to, 'B'),
        ]);
    }

    public function testStaticDynamicAndLegacyResolvedSectionArePreserved(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('inTransaction')->willReturn(true);
        $db->expects($this->never())->method('batchInsert');
        $db->expects($this->once())->method('insert')->willReturnCallback(function ($table, $values) {
            $this->assertSame('Statische Sektion', $values['bezeichnung_dynamic']);
            $this->assertSame('Alte Webcore-Ausgabe', $values['bezeichnung_default']);
            return 321;
        });
        Registry::getInstance()->add('db', $db);
        $static = (object) [
            'var_name' => 'bezeichnung', 'type' => 'text', 'section_control' => false,
            'sections' => [(object) ['id' => 'uuid', 'name' => 'dynamic', 'language' => 'de']],
            'value' => (object) ['uuid' => 'Statische Sektion'],
        ];
        $legacy = (object) [
            'var_name' => 'bezeichnung', 'type' => 'text', 'section_control' => true, 'possibly_outdated' => true,
            'sections' => [(object) ['id' => 'default', 'name' => 'default', 'language' => 'de']],
            'value' => (object) ['default' => 'Alte Webcore-Ausgabe'],
        ];
        $this->import([$static, $legacy]);
    }

    public function testEmptySnapshotRemovesFormerSeasons(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('inTransaction')->willReturn(true);
        $db->expects($this->once())->method('delete')->with('pmt2core_media_object_dynamic_sections', ['id_media_object = ?', 123]);
        $db->expects($this->never())->method('batchInsert');
        Registry::getInstance()->add('db', $db);
        $this->import([]);
    }
}

class DepartureImportMediaType extends AbstractMediaType
{
    protected function getExistingTableColumns(): array
    {
        return ['id', 'id_media_object', 'language', 'bezeichnung_dynamic', 'bezeichnung_default'];
    }

    protected $_definitions = [
        'class' => ['name' => 'Seasonalfixture'],
        'database' => ['table_name' => 'objectdata_departure_import_test', 'primary_key' => 'id'],
        'properties' => [
            'id' => ['type' => 'integer'],
            'id_media_object' => ['type' => 'integer'],
            'language' => ['type' => 'string'],
        ],
    ];
}
