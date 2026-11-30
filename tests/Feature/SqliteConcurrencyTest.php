<?php

namespace Tests\Feature;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * EA-2 P-01: production is one SQLite file written by web requests, the queue worker and the scheduler at once.
 *
 * The page save reads the revision, then writes. Under the old DEFERRED setting, a save whose snapshot went stale (someone
 * else saved in between) is refused at once with "database is locked", whatever the busy timeout. Under IMMEDIATE the save
 * holds the write lock from its first statement, so nobody can slip a write in between: the other writer waits (busy
 * timeout) instead. A second PDO connection to the same file plays "someone else".
 */
class SqliteConcurrencyTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = (string) tempnam(sys_get_temp_dir(), 'dd-sqlite-');
        $pdo = new \PDO('sqlite:'.$this->file);
        $pdo->exec('PRAGMA journal_mode=wal');
        $pdo->exec('CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT)');
        $pdo->exec("INSERT INTO notes (body) VALUES ('first')");
    }

    protected function tearDown(): void
    {
        DB::purge('probe');
        foreach ([$this->file, $this->file.'-wal', $this->file.'-shm'] as $f) {
            @unlink($f);
        }
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $overrides */
    private function probe(array $overrides = []): Connection
    {
        DB::purge('probe');
        config(['database.connections.probe' => array_merge(config('database.connections.sqlite'), ['database' => $this->file], $overrides)]);

        return DB::connection('probe');
    }

    /** Someone else's connection, which gives up at once instead of waiting. */
    private function other(): \PDO
    {
        $pdo = new \PDO('sqlite:'.$this->file, null, null, [\PDO::ATTR_TIMEOUT => 0]);
        $pdo->exec('PRAGMA busy_timeout = 0');

        return $pdo;
    }

    public function test_the_shipped_settings_are_applied_to_a_file_database(): void
    {
        $pdo = $this->probe()->getPdo();

        $this->assertSame('wal', strtolower((string) $pdo->query('PRAGMA journal_mode')->fetchColumn()));
        $this->assertGreaterThanOrEqual(5000, (int) $pdo->query('PRAGMA busy_timeout')->fetchColumn());
        $this->assertSame(1, (int) $pdo->query('PRAGMA synchronous')->fetchColumn(), 'NORMAL');
        $this->assertSame('IMMEDIATE', strtoupper((string) config('database.connections.sqlite.transaction_mode')));
    }

    public function test_under_deferred_a_save_on_a_stale_snapshot_is_refused_at_once(): void
    {
        $db = $this->probe(['transaction_mode' => 'DEFERRED']);
        $other = $this->other();

        try {
            $db->transaction(function () use ($db, $other) {
                $db->table('notes')->count();
                $other->exec("INSERT INTO notes (body) VALUES ('someone else')");
                $db->table('notes')->insert(['body' => 'mine']);
            });
            $this->fail('The stale write should have been refused.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('locked', $e->getMessage());
        }
    }

    public function test_under_immediate_nobody_can_write_between_the_read_and_the_write(): void
    {
        $db = $this->probe();
        $other = $this->other();
        $refused = false;

        $db->transaction(function () use ($db, $other, &$refused) {
            $db->table('notes')->count();

            try {
                $other->exec("INSERT INTO notes (body) VALUES ('someone else')");
            } catch (\PDOException $e) {
                $refused = str_contains($e->getMessage(), 'locked');
            }

            $db->table('notes')->insert(['body' => 'mine']);
        });

        $this->assertTrue($refused, 'the other writer must be held off (it waits for the busy timeout in real use)');
        $this->assertSame(2, $db->table('notes')->count());

        $other->exec("INSERT INTO notes (body) VALUES ('someone else, after')");
        $this->assertSame(3, $db->table('notes')->count());
    }
}
