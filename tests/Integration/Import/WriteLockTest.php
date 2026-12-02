<?php

namespace Pressmind\Tests\Integration\Import;

use PHPUnit\Framework\TestCase;
use Pressmind\DB\Adapter\Pdo;
use Pressmind\Import;
use Pressmind\Registry;

class WriteLockTest extends TestCase
{
    private \PDO $a;
    private \PDO $b;
    private string $parent;
    private string $child;

    protected function setUp(): void
    {
        $dsn = getenv('PM_IMPORT_TEST_DSN');
        if (!$dsn) {
            $this->markTestSkipped('Set PM_IMPORT_TEST_DSN for the isolated InnoDB regression.');
        }
        if (!preg_match('/(?:^|;)dbname=pressmind_import_lock_test(?:;|$)/', $dsn)) {
            throw new \RuntimeException('Only the isolated pressmind_import_lock_test database is allowed.');
        }
        $this->a = new \PDO($dsn, getenv('PM_IMPORT_TEST_USER') ?: 'root', getenv('PM_IMPORT_TEST_PASS') ?: '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->b = new \PDO($dsn, getenv('PM_IMPORT_TEST_USER') ?: 'root', getenv('PM_IMPORT_TEST_PASS') ?: '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        foreach ([$this->a, $this->b] as $db) {
            $db->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        }
        $prefix = 'pm_import_lock_' . bin2hex(random_bytes(5));
        $this->parent = $prefix . '_parent';
        $this->child = $prefix . '_child';
        $this->a->exec('CREATE TABLE ' . $this->parent . ' (id INT PRIMARY KEY) ENGINE=InnoDB');
        $this->a->exec('CREATE TABLE ' . $this->child . ' (id INT AUTO_INCREMENT PRIMARY KEY, parent_id INT, picture_id INT) ENGINE=InnoDB');
        $this->a->exec('INSERT INTO ' . $this->parent . ' VALUES (42)');
        $this->a->exec('INSERT INTO ' . $this->child . ' (parent_id,picture_id) VALUES (42,7001)');
        Registry::clear();
        Registry::getInstance()->add('config', ['logging' => ['enable_database_query_logging' => false]]);
    }

    protected function tearDown(): void
    {
        foreach (['a', 'b'] as $name) {
            if (isset($this->$name) && $this->$name->inTransaction()) {
                $this->$name->rollBack();
            }
        }
        if (isset($this->parent)) {
            $this->a->exec('DROP TABLE IF EXISTS ' . $this->child . ',' . $this->parent);
        }
        Registry::clear();
    }

    private function adapter(\PDO $connection): Pdo
    {
        $class = new \ReflectionClass(Pdo::class);
        $adapter = $class->newInstanceWithoutConstructor();
        $property = $class->getProperty('databaseConnection');
        $property->setValue($adapter, $connection);
        return $adapter;
    }

    private function importer(Pdo $db, callable $handler): WriteLockImportProbe
    {
        $importer = (new \ReflectionClass(WriteLockImportProbe::class))->newInstanceWithoutConstructor();
        foreach (['_db' => $db, '_config' => ['database' => ['dbname' => 'pressmind_import_lock_test'], 'data' => ['import' => ['write_lock_timeout' => 0]]]] as $name => $value) {
            (new \ReflectionProperty(Import::class, $name))->setValue($importer, $value);
        }
        $importer->handler = $handler;
        return $importer;
    }

    private function replaceObject(\PDO $db): void
    {
        $db->exec('DELETE FROM ' . $this->parent . ' WHERE id=42');
        $old = $db->query('SELECT id FROM ' . $this->child . ' WHERE parent_id=42')->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($old as $id) {
            $db->exec('DELETE FROM ' . $this->child . ' WHERE id=' . (int)$id);
        }
        $db->exec('INSERT INTO ' . $this->parent . ' VALUES (42)');
        $db->exec('INSERT INTO ' . $this->child . ' (parent_id,picture_id) VALUES (42,7001)');
    }

    public function testUnprotectedOverlappingSnapshotsProduceDuplicatePictures(): void
    {
        $this->b->beginTransaction();
        $this->b->query('SELECT * FROM ' . $this->parent)->fetchAll();
        $this->a->beginTransaction();
        $this->replaceObject($this->a);
        $this->a->commit();
        $this->replaceObject($this->b);
        $this->b->commit();
        $this->assertSame(2, (int)$this->a->query('SELECT COUNT(*) FROM ' . $this->child)->fetchColumn());
    }

    public function testPublicImportEntryPointsSerializeNestedImportsBeforeTheirSnapshot(): void
    {
        $a = $this->adapter($this->a);
        $b = $this->adapter($this->b);
        $peerRan = false;
        $peer = $this->importer($b, function () use ($b, &$peerRan) {
            $peerRan = true;
            $b->beginTransaction();
            $this->replaceObject($this->b);
            $b->commit();
            return true;
        });
        $owner = null;
        $owner = $this->importer($a, function ($id) use ($a, $peer, &$owner, &$peerRan) {
            $a->beginTransaction();
            if ($id === 99) {
                $this->a->query('SELECT * FROM ' . $this->parent)->fetchAll();
                try {
                    $peer->importTouristicDataOnly(42);
                    $this->fail('A competing writer must wait outside the import transaction.');
                } catch (\RuntimeException $error) {
                    $this->assertStringContainsString('Another import', $error->getMessage());
                }
                $this->assertFalse($peerRan);
                $owner->importMediaObject(42);
                $this->assertTrue($a->inTransaction());
            } else {
                $this->replaceObject($this->a);
            }
            $a->commit();
            return true;
        });
        $this->assertTrue($owner->importMediaObject(99));
        $this->assertTrue($peer->importMediaObject(42));
        $this->assertTrue($peerRan);
        $this->assertSame(1, (int)$this->a->query('SELECT COUNT(*) FROM ' . $this->child)->fetchColumn());
    }
}

class WriteLockImportProbe extends Import
{
    public $handler;

    protected function _importMediaObject($id_media_object, $import_linked_objects = true, $force = false)
    {
        return ($this->handler)($id_media_object);
    }

    protected function _importTouristicDataOnly($id_media_object)
    {
        return ($this->handler)($id_media_object);
    }
}
