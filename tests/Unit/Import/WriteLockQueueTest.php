<?php

namespace Pressmind\Tests\Unit\Import;

use Pressmind\DB\Adapter\AdapterInterface;
use Pressmind\Import;
use Pressmind\Import\WriteLockUnavailableException;
use Pressmind\Registry;
use Pressmind\Tests\Unit\AbstractTestCase;

class WriteLockQueueTest extends AbstractTestCase
{
    private function busyImporter(array $entries = []): Import
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('getTablePrefix')->willReturn('');
        $db->method('inTransaction')->willReturn(false);
        $db->method('fetchRow')->willReturn((object)['locked' => 0]);
        $db->method('fetchAll')->willReturn($entries);
        $db->method('delete')->willReturnCallback(function ($table) {
            $this->assertStringNotContainsString('pmt2core_import_queue', $table);
        });
        $db->expects($this->never())->method('rollback');
        Registry::getInstance()->add('db', $db);
        Registry::getInstance()->add('config', $this->createMockConfig([
            'data' => ['schema_migration' => ['mode' => 'log_only'], 'import' => ['write_lock_timeout' => 0]],
        ]));
        return new Import('mediaobject');
    }

    public function testBusyQueueEntriesAreKeptAndNotMarkedImported(): void
    {
        $importer = $this->busyImporter([
            (object)['id_media_object' => 42, 'action' => 'mediaobject'],
            (object)['id_media_object' => 43, 'action' => 'touristic'],
        ]);
        $this->assertSame([], $importer->processQueue());
        $this->assertSame([], $importer->getImportedIds());
    }

    public function testBusyBulkImportPropagatesRetryWithoutMarkingTheObjectImported(): void
    {
        $importer = $this->busyImporter();
        try {
            $importer->importMediaObjectsFromArray([42]);
            $this->fail('The caller must receive the retry condition.');
        } catch (WriteLockUnavailableException $error) {
            $this->assertSame([], $importer->getImportedIds());
        }
    }
}
