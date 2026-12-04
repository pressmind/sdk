<?php

namespace Pressmind\Tests\Integration\ORM;

use Custom\MediaType\Sdk_key_value_language;
use Pressmind\DB\Scaffolder\Mysql as Scaffolder;
use Pressmind\ObjectTypeScaffolder;
use Pressmind\ORM\Object\MediaObject\DataType\Key_value;
use Pressmind\Tests\Integration\AbstractIntegrationTestCase;

class KeyValueLanguageIntegrationTest extends AbstractIntegrationTestCase
{
    private const MEDIA_ID = 990143;

    public function testKeyValueRelationsRemainSeparateWhenOneLanguageIsReimportedAndDeleted(): void
    {
        if ($this->db === null) {
            self::markTestSkipped('MySQL not available');
        }
        foreach ([new Key_value(), new Key_value\Row(), new Key_value\Row\Column()] as $model) {
            (new Scaffolder($model))->run();
        }
        $scaffolder = new ObjectTypeScaffolder((object) ['name' => 'sdk_key_value_language'], 'sdk_key_value_language');
        $scaffolder->generateORMFile([
            ['id', 'integer', 'integer'],
            ['id_media_object', 'integer', 'integer'],
            ['language', 'longtext', 'string'],
            ['termine_default', 'key_value', 'relation'],
            ['termine_sidebar', 'key_value', 'relation'],
        ]);
        try {
            (new Scaffolder(new Sdk_key_value_language()))->run();
            $this->db->beginTransaction();
            $this->writeDates('de', '2027-01-01', '2027-02-01');
            $this->writeDates('en', '2028-03-01', '2028-04-01');
            $german = $this->assertDates('de', '2027-01-01', '2027-02-01');
            $german->delete(true);
            $this->writeDates('de', '2029-01-01', '2029-02-01');
            $this->assertDates('de', '2029-01-01', '2029-02-01')->delete(true);
            $this->assertDates('en', '2028-03-01', '2028-04-01');
            self::assertSame(0, (int) $this->db->fetchOne(
                'SELECT COUNT(*) FROM pmt2core_media_object_key_value WHERE id_media_object = ? AND language = ?',
                [self::MEDIA_ID, 'de']
            ));
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollback();
            }
            $this->db->execute('DROP TABLE IF EXISTS objectdata_sdk_key_value_language');
            unlink(APPLICATION_PATH . '/Custom/MediaType/Sdk_key_value_language.php');
        }
    }

    private function writeDates(string $language, string $mainDate, string $sidebarDate): void
    {
        $columns = [(object) ['sort' => 1, 'name' => 'Tag', 'var_name' => 'tag', 'type' => 'DATE']];
        $model = new Sdk_key_value_language();
        $model->fromImport([
            'id_media_object' => self::MEDIA_ID,
            'language' => $language,
            'termine_default' => ['columns' => $columns, 'values' => [(object) ['sort' => 1, 'value_1_string' => $mainDate]]],
            'termine_sidebar' => ['columns' => $columns, 'values' => [(object) ['sort' => 1, 'value_1_string' => $sidebarDate]]],
        ]);
        $model->create();
    }

    private function assertDates(string $language, string $mainDate, string $sidebarDate): Sdk_key_value_language
    {
        $model = new Sdk_key_value_language();
        $model->read(self::MEDIA_ID, $language);
        foreach (['termine_default' => $mainDate, 'termine_sidebar' => $sidebarDate] as $property => $expected) {
            self::assertCount(1, $model->$property);
            $cell = $model->$property[0]->rows[0]->columns[0];
            self::assertSame('date', $cell->datatype);
            self::assertSame($expected, $cell->value_string);
        }
        return $model;
    }
}
