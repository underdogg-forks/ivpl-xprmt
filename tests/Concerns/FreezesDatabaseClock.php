<?php

namespace Tests\Concerns;

/**
 * Pin NOW() on a CodeIgniter database connection, so that a query on "this month" or "last quarter"
 * can be tested for any day of the year. Only the given connection is affected.
 */
trait FreezesDatabaseClock
{
    protected function freezeDatabaseClock(object $db, string $datetime): void
    {
        $db->query('SET SESSION timestamp = UNIX_TIMESTAMP(' . $db->escape($datetime) . ')');

        self::assertSame($datetime, $db->query('SELECT NOW() AS now_value')->row()->now_value, 'the database clock must be frozen for the periods to be deterministic');
    }

    protected function releaseDatabaseClock(object $db): void
    {
        $db->query('SET SESSION timestamp = DEFAULT');
    }
}
