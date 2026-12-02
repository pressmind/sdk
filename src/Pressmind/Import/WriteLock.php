<?php

namespace Pressmind\Import;

use Pressmind\DB\Adapter\AdapterInterface;

/**
 * Serialize import trees before their first database snapshot is created.
 * A per-object row lock cannot refresh an existing outer transaction's snapshot.
 */
class WriteLock
{
    private static array $held = [];

    public static function run(AdapterInterface $db, string $database, callable $operation, int $timeout = 10)
    {
        $connection = spl_object_id($db);
        $name = 'pressmind_import_' . sha1($database . ':' . $db->getTablePrefix());
        if (isset(self::$held[$connection])) {
            if (self::$held[$connection] !== $name) {
                throw new \RuntimeException('Cannot change the database during a nested import.');
            }
            return $operation();
        }
        if ($db->inTransaction()) {
            throw new \RuntimeException('Start the import outside an existing transaction to avoid a stale snapshot.');
        }
        if ($database === '') {
            throw new \RuntimeException('The import database name is required for the write lock.');
        }
        $lock = $db->fetchRow('SELECT GET_LOCK(?, ?) AS locked', [$name, max(0, $timeout)]);
        if ((int)($lock->locked ?? 0) !== 1) {
            throw new WriteLockUnavailableException('Another import is writing to this database; retry the import later.');
        }
        self::$held[$connection] = $name;
        $error = null;
        try {
            $result = $operation();
            if ($db->inTransaction()) {
                throw new \RuntimeException('The import left a database transaction open.');
            }
            return $result;
        } catch (\Throwable $failure) {
            $error = $failure;
            if ($db->inTransaction()) {
                $db->rollback();
            }
            throw $failure;
        } finally {
            unset(self::$held[$connection]);
            try {
                $released = $db->fetchRow('SELECT RELEASE_LOCK(?) AS locked', [$name]);
                if ((int)($released->locked ?? 0) !== 1) {
                    throw new \RuntimeException('The import write lock could not be released.');
                }
            } catch (\Throwable $releaseFailure) {
                if ($error === null) {
                    throw $releaseFailure;
                }
            }
        }
    }
}
