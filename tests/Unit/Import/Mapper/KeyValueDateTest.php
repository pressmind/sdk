<?php

namespace Pressmind\Tests\Unit\Import\Mapper;

use Pressmind\DB\Adapter\AdapterInterface;
use Pressmind\Import\Mapper\Key_value as KeyValueMapper;
use Pressmind\ORM\Object\MediaObject\DataType\Key_value;
use Pressmind\ORM\Object\MediaObject\DataType\Key_value\Row\Column;
use Pressmind\Registry;
use Pressmind\Tests\Unit\AbstractTestCase;

class KeyValueDateTest extends AbstractTestCase
{
    public function testWebcoreCalendarDatesKeepTheirTypeAndOriginalValue(): void
    {
        $field = json_decode('{
            "columns": [
                {"sort": 3, "name": "Preis", "var_name": "preis", "type": "NUMBER"},
                {"sort": 2, "name": "Text", "var_name": "text", "type": "PLAINTEXT"},
                {"sort": 1, "name": "Termin", "var_name": "termin", "type": "DATE"}
            ],
            "values": [
                {"sort": 1, "value_1_string": "2028-02-29", "value_2_string": "29.02.2028", "value_3_decimal": "12,50"},
                {"sort": 2, "value_1_string": "31.02.2028 <offen>"},
                {"sort": 3, "value_1_string": ""},
                {"sort": 4},
                {"sort": 5, "value_1_string": "0"},
                {"sort": 6, "value_1_string": "null"}
            ]
        }');
        $mapped = (new KeyValueMapper())->map(42, 'de', 'termine_default', (array) $field);
        $table = new Key_value();
        $table->fromStdClass($mapped[0]);

        foreach (['2028-02-29', '31.02.2028 <offen>', '', null, '0', 'null'] as $i => $expected) {
            $cell = $table->rows[$i]->columns[0];
            self::assertSame('date', $cell->datatype);
            self::assertSame($expected, $cell->value_string);
        }
        self::assertSame('string', $table->rows[0]->columns[1]->datatype);
        self::assertSame('29.02.2028', $table->rows[0]->columns[1]->value_string);
        self::assertSame(12.5, $table->rows[0]->columns[2]->value_float);
        $html = $table->asHTML(null, false);
        self::assertStringContainsString('2028-02-29', $html);
        self::assertStringContainsString('31.02.2028 &lt;offen&gt;', $html);
    }

    public function testDatabaseWritesKeepMissingNumericCellsDistinctFromZero(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $writes = [];
        $db->method('insert')->willReturnCallback(static function ($table, $values) use (&$writes) {
            $writes[] = [$values['value_float'], $values['value_integer']];
            return count($writes);
        });
        Registry::getInstance()->add('db', $db);
        foreach ([null, '', 0, '0'] as $value) {
            $cell = new Column();
            $cell->value_float = $value;
            $cell->value_integer = $value;
            $cell->create();
        }
        self::assertSame([[null, null], [null, null], [0.0, 0], [0.0, 0]], $writes);
    }
}
