<?php

namespace Pressmind\Tests\Unit\Import;

use Pressmind\DB\Adapter\AdapterInterface;
use Pressmind\Import\WriteLock;
use Pressmind\Tests\Unit\AbstractTestCase;

class WriteLockTest extends AbstractTestCase
{
    public function testNestedImportsKeepTheLockUntilTheOutermostImportFinishes(): void
    {
        $events = [];
        $transaction = false;
        $db = $this->createMock(AdapterInterface::class);
        $db->method('getTablePrefix')->willReturn('');
        $db->method('inTransaction')->willReturnCallback(static function () use (&$transaction) {
            return $transaction;
        });
        $db->expects($this->exactly(2))->method('fetchRow')->willReturnCallback(
            function ($sql, $params) use (&$events) {
                $this->assertLessThanOrEqual(64, strlen($params[0]));
                $events[] = strpos($sql, 'GET_LOCK') !== false ? 'acquire' : 'release';
                return (object)['locked' => 1];
            }
        );

        $result = WriteLock::run($db, 'test', function () use ($db, &$transaction, &$events) {
            $transaction = true;
            $events[] = 'outer';
            WriteLock::run($db, 'test', static function () use (&$events) {
                $events[] = 'nested';
            });
            $events[] = 'commit';
            $transaction = false;
            return 42;
        });

        $this->assertSame(42, $result);
        $this->assertSame(['acquire', 'outer', 'nested', 'commit', 'release'], $events);
    }

    public function testBusyLockDoesNotRunTheImport(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('inTransaction')->willReturn(false);
        $db->method('getTablePrefix')->willReturn('');
        $db->method('fetchRow')->willReturn((object)['locked' => 0]);
        $called = false;
        try {
            WriteLock::run($db, 'test', static function () use (&$called) {
                $called = true;
            }, 0);
            $this->fail('A busy import must not run a second writer.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('import', $error->getMessage());
        }
        $this->assertFalse($called);
    }

    public function testExistingExternalTransactionIsRejectedBeforeAcquiringTheLock(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('inTransaction')->willReturn(true);
        $db->expects($this->never())->method('fetchRow');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('transaction');
        WriteLock::run($db, 'test', static function () {});
    }

    public function testFailureRollsBackBeforeReleasingTheLock(): void
    {
        $events = [];
        $transaction = false;
        $db = $this->createMock(AdapterInterface::class);
        $db->method('getTablePrefix')->willReturn('');
        $db->method('inTransaction')->willReturnCallback(static function () use (&$transaction) {
            return $transaction;
        });
        $db->method('fetchRow')->willReturnCallback(static function ($sql) use (&$events) {
            $events[] = strpos($sql, 'GET_LOCK') !== false ? 'acquire' : 'release';
            return (object)['locked' => 1];
        });
        $db->expects($this->once())->method('rollback')->willReturnCallback(
            static function () use (&$events, &$transaction) {
                $events[] = 'rollback';
                $transaction = false;
            }
        );
        $expected = new \RuntimeException('fixture failure');
        try {
            WriteLock::run($db, 'test', static function () use (&$transaction, $expected) {
                $transaction = true;
                throw $expected;
            });
            $this->fail('The import failure must be propagated.');
        } catch (\RuntimeException $error) {
            $this->assertSame($expected, $error);
        }
        $this->assertSame(['acquire', 'rollback', 'release'], $events);
    }

    public function testUnclosedTransactionIsRolledBack(): void
    {
        $transaction = false;
        $db = $this->createMock(AdapterInterface::class);
        $db->method('getTablePrefix')->willReturn('');
        $db->method('fetchRow')->willReturn((object)['locked' => 1]);
        $db->method('inTransaction')->willReturnCallback(static function () use (&$transaction) {
            return $transaction;
        });
        $db->expects($this->once())->method('rollback')->willReturnCallback(
            static function () use (&$transaction) { $transaction = false; }
        );
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('transaction');
        WriteLock::run($db, 'test', static function () use (&$transaction) {
            $transaction = true;
        });
    }
}
