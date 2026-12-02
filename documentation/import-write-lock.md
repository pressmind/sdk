# Import write serialization

Media-object imports now acquire a MySQL advisory lock before reading import data
or opening their first transaction. The lock covers the selected database and
table prefix, including linked media objects and touristic-only imports.

A lock for an individual object inside a transaction cannot refresh an older
`REPEATABLE READ` snapshot. An import of a linked object may otherwise delete old
relation IDs while leaving another import's newly inserted rows behind.

Nested imports on the same adapter reuse the outer lock. Only the outermost call
releases it, after its transaction has ended. An import started inside an unrelated
open transaction is rejected: finish that transaction before invoking the importer.
Readers and other databases are not serialized by this lock. Schema changes and
direct writes bypassing the importer are outside its scope.

The default wait for another writer is 10 seconds. Configure
`data.import.write_lock_timeout` to change it (seconds, minimum 0). A timeout raises
an exception before the import runs; retry that import later. Concurrent writers
to the same database may therefore take longer or need a retry. The lock is also
released on failure, after rolling back any remaining import transaction.
Queued media-object and touristic updates retain their queue entry on lock timeout.
Bulk import callers receive `WriteLockUnavailableException` and can retry later;
unprocessed IDs are not reported as imported.

The change prevents new races; it does not repair existing duplicate data.
Back up affected data, perform a targeted forced import, and invalidate only the
affected caches after the repair. Check stable routes and relation counts.

## InnoDB regression

Run the integration test against a separate database named
`pressmind_import_lock_test`, with `PM_IMPORT_TEST_DSN` set to its PDO DSN. Optional
credentials are `PM_IMPORT_TEST_USER` and `PM_IMPORT_TEST_PASS`.

```sh
vendor/bin/phpunit tests/Integration/Import/WriteLockTest.php --no-coverage
```

The test demonstrates the unprotected duplicate and exercises the public import
entry points with two real connections, nested transactions and a competing writer.
