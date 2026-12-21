<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Models\GraphRun;
use App\Models\Import;
use App\Models\KariLocation;
use App\MosaicCode\Graph\SampleGraphWriter;
use App\Services\GraphKariLinkWriter;
use DomainException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

final class G6PublicationRaceTest extends TestCase
{
    use DatabaseMigrations;

    private const SAMPLE = 'samples/reservation-app/marked';

    private static function batch(int $location): array
    {
        return [['kari_location_id' => $location, 'status' => 'unmatched', 'node_ids' => [],
            'match_level' => null, 'precision' => null, 'basis' => 'in_scope_lookup_failed', 'reason' => 'no_containing_node']];
    }

    private function fixture(): array
    {
        $id = Import::factory()->create()->id;
        $old = (new SampleGraphWriter)->run($id, base_path(), self::SAMPLE);
        self::assertSame('succeeded', $old->status);
        $location = KariLocation::factory()->create(['import_id' => $id])->id;

        return [$id, $old, $location];
    }

    public function test_both_writers_reject_outer_read_views(): void
    {
        [$id,$old,$location] = $this->fixture();
        DB::transaction(function () use ($id, $old, $location) {
            GraphRun::latestPublished($id);
            foreach ([fn () => (new SampleGraphWriter)->run($id, base_path(), self::SAMPLE),
                fn () => (new GraphKariLinkWriter)->save($id, $old->id, self::batch($location))] as $operation) {
                try {
                    $operation();
                    self::fail('Nested writer accepted');
                } catch (LogicException) {
                    self::assertSame(1, DB::transactionLevel());
                }
            }
        });
        self::assertSame(1, GraphRun::query()->count());
        self::assertSame(0, $old->kariLinks()->count());
    }

    public function test_first_two_reads_and_history(): void
    {
        [$id,$old,$location] = $this->fixture();
        /** @var \ArrayObject<int, string> $reads */
        $reads = new \ArrayObject;
        DB::listen(function (QueryExecuted $event) use ($reads) {
            if ($event->connection->transactionLevel() && str_starts_with($event->sql, 'select')) {
                $reads[] = $event->sql;
            }
        });
        $history = [];
        foreach ([fn () => (new GraphKariLinkWriter)->save($id, $old->id, self::batch($location)),
            fn () => (new SampleGraphWriter)->run($id, base_path(), self::SAMPLE)] as $operation) {
            $reads->exchangeArray([]);
            $operation();
            foreach (['imports', 'graph_runs'] as $index => $table) {
                self::assertStringContainsString($table, $reads[$index]);
                if (DB::getDriverName() === 'mysql') {
                    self::assertStringEndsWith('for update', $reads[$index]);
                }
            }
            $history[] = $old->kariLinks()->get()->toArray();
        }
        self::assertCount(1, $history[0]);
        self::assertSame($history[0], $history[1]);
        self::assertGreaterThan($old->id, GraphRun::latestPublished($id)?->id);
    }

    public static function schedules(): array
    {
        return ['R1 late' => ['latest'], 'R1 early' => ['exists'], 'save rollback' => ['insert'],
            'publish commit' => ['commit'], 'publish rollback' => ['rollback']];
    }

    // 別 PHP プロセス。DB 設定はコマンドラインに出さず標準入力から受け取る。
    public static function worker(): void
    {
        [$config,$publish,$id,$run,$location] = json_decode(trim((string) fgets(STDIN)), true, flags: JSON_THROW_ON_ERROR);
        if (! app()->environment('testing') || $config['driver'] !== 'mysql') {
            throw new LogicException('Isolated MySQL required');
        }
        config(['database.connections.race' => $config]);
        DB::setDefaultConnection('race');
        DB::statement('set session innodb_lock_wait_timeout=15');
        $ready = static function () {
            echo 'ready '.DB::scalar('select connection_id()')."\n";
            fflush(STDOUT);
            if (fgets(STDIN) !== "go\n") {
                throw new RuntimeException('Missing release');
            }
        };
        if ($publish) {
            DB::listen(static function (QueryExecuted $q) use ($ready) {
                // processing の作成を確定させてから親に制御を戻す。
                if (str_starts_with($q->sql, 'insert into `graph_runs`')) {
                    $ready();
                }
            });
            $new = (new SampleGraphWriter)->run($id, base_path(), self::SAMPLE);
            echo $new->status;
        } else {
            $ready();
            try {
                echo (new GraphKariLinkWriter)->save($id, $run, self::batch($location));
            } catch (DomainException $e) {
                echo $e->getMessage();
            }
        }
    }

    private function awaitImportLock(Process $child, int $connection): void
    {
        $deadline = microtime(true) + 8;
        $seen = 0;
        while ($child->isRunning() && microtime(true) < $deadline) {
            foreach (DB::connection('observer')->select('SHOW FULL PROCESSLIST') as $row) {
                $sql = (string) $row->Info;
                if ((int) $row->Id === $connection && str_contains($sql, 'from `imports`') && str_ends_with($sql, 'for update')) {
                    if (++$seen >= 3) {
                        return;
                    }
                }
            }
            usleep(20000);
        }
        self::fail('No imports lock wait: '.$child->getOutput().$child->getErrorOutput());
    }

    #[DataProvider('schedules')]
    public function test_mysql_publication_race(string $point): void
    {
        if (DB::getDriverName() !== 'mysql') {
            self::markTestSkipped('Requires two MySQL sessions.');
        }
        [$id,$old,$location] = $this->fixture();
        $publish = in_array($point, ['latest', 'exists', 'insert'], true);
        $config = config('database.connections.'.DB::getDefaultConnection());
        config(['database.connections.observer' => $config]);
        $input = new InputStream;
        $input->write(json_encode([$config, $publish, $id, $old->id, $location], JSON_THROW_ON_ERROR)."\n");
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            Tests\Feature\MosaicCode\G6PublicationRaceTest::worker();
            PHP;
        $child = new Process([PHP_BINARY, '-r', $code], base_path(), ['APP_ENV' => 'testing'], $input, 30);
        $child->start();
        try {
            self::assertTrue($child->waitUntil(fn ($type, $data) => str_contains($data, 'ready ')), $child->getErrorOutput());
            $connection = (int) substr($child->getOutput(), 6);
            self::assertGreaterThan(0, $connection);
            $hit = false;
            DB::listen(function (QueryExecuted $q) use ($point, $input, $child, $connection, &$hit) {
                if ($hit || $q->connectionName === 'observer') {
                    return;
                }
                $sql = $q->sql;
                $target = match ($point) {
                    'latest' => str_contains($sql, 'from `graph_runs`') && str_contains($sql, 'order by'),
                    'exists' => str_contains($sql, 'exists') && str_contains($sql, 'graph_kari_links'),
                    'insert' => str_starts_with($sql, 'insert into `graph_kari_links`'),
                    default => str_starts_with($sql, 'update `graph_runs`') && in_array('succeeded', $q->bindings, true),
                };
                if ($target) {
                    $hit = true;
                    $input->write("go\n");
                    $input->close();
                    $this->awaitImportLock($child, $connection);
                    if (in_array($point, ['insert', 'rollback'], true)) {
                        throw new RuntimeException('abort after write');
                    }
                }
            });
            if ($publish) {
                try {
                    self::assertSame(1, (new GraphKariLinkWriter)->save($id, $old->id, self::batch($location)));
                    self::assertNotSame('insert', $point);
                } catch (RuntimeException $e) {
                    self::assertSame('insert', $point);
                    self::assertSame('abort after write', $e->getMessage());
                }
            } else {
                (new SampleGraphWriter)->run($id, base_path(), self::SAMPLE);
            }
            self::assertTrue($hit);
            self::assertSame(0, $child->wait(), $child->getErrorOutput());
            $expected = $publish ? 'succeeded' : ($point === 'commit' ? 'Import or graph is not published.' : '1');
            self::assertSame("ready $connection\n".$expected, $child->getOutput());
            $new = GraphRun::query()->latest('id')->firstOrFail();
            self::assertGreaterThan($old->id, $new->id);
            $failed = $point === 'rollback';
            self::assertSame($failed ? 'failed' : 'succeeded', $new->status);
            self::assertSame($failed ? 0 : 14, $new->nodes()->count());
            self::assertSame($failed ? 0 : 13, $new->edges()->count());
            self::assertSame($failed ? $old->id : $new->id, GraphRun::latestPublished($id)?->id);
            self::assertSame(in_array($point, ['insert', 'commit'], true) ? 0 : 1, $old->kariLinks()->count());
            self::assertSame(0, $new->kariLinks()->count());
        } finally {
            $child->stop(1);
            DB::purge('observer');
        }
    }

    public function test_publication_conflict_on_shared_database(): void
    {
        if (DB::connection()->getDatabaseName() === ':memory:') {
            self::markTestSkipped('Requires shared database.');
        }
        [$id, $old, $location] = $this->fixture();
        $mysql = DB::getDriverName() === 'mysql';
        config(['database.connections.peer' => config('database.connections.'.DB::getDefaultConnection())]);
        $peer = DB::connection('peer');
        if ($mysql) {
            DB::statement('set session innodb_lock_wait_timeout=1');
        } else {
            $peer->statement('pragma busy_timeout=40');
        }
        $hit = false;
        DB::listen(function (QueryExecuted $q) use ($mysql, $peer, $id, $old, $location, &$hit) {
            if ($hit || ! str_starts_with($q->sql, $mysql ? 'insert into `graph_runs`' : 'update "graph_runs"')) {
                return;
            }
            $hit = true;
            if ($mysql) {
                $peer->beginTransaction();
                $peer->table('imports')->where('id', $id)->lockForUpdate()->first();

                return;
            }
            try {
                DB::usingConnection('peer', fn () => (new GraphKariLinkWriter)->save($id, $old->id, self::batch($location)));
                self::fail('Expected SQLite write conflict');
            } catch (PDOException $e) {
                self::assertSame(5, $e->errorInfo[1]);
                self::assertFalse($peer->getPdo()->inTransaction());
            }
        });
        try {
            $new = (new SampleGraphWriter)->run($id, base_path(), self::SAMPLE);
            self::assertTrue($hit);
            self::assertSame($mysql ? 'failed' : 'succeeded', $new->status);
            self::assertSame($mysql ? 0 : 14, $new->nodes()->count());
            self::assertSame($mysql ? $old->id : $new->id, GraphRun::latestPublished($id)?->id);
            self::assertSame(0, $old->kariLinks()->count());
            self::assertFalse(DB::getPdo()->inTransaction());
        } finally {
            $peer->rollBack();
            DB::purge('peer');
        }
    }

    public function test_rollback_on_lock_failure(): void
    {
        $mysql = DB::getDriverName() === 'mysql';
        if (! $mysql && DB::connection()->getDatabaseName() === ':memory:') {
            self::markTestSkipped('Requires shared database.');
        }
        [$id,$old,$location] = $this->fixture();
        config(['database.connections.holder' => config('database.connections.'.DB::getDefaultConnection())]);
        $holder = DB::connection('holder');
        DB::statement($mysql ? 'set session innodb_lock_wait_timeout=1' : 'pragma busy_timeout=40');
        $holder->beginTransaction();
        try {
            // SQLite の読取ロックは DELETE journal の COMMIT を止める。
            $holder->table('imports')->where('id', $id)->lockForUpdate()->first();
            if (! $mysql && DB::scalar('pragma journal_mode') === 'wal') {
                $holder->statement('update imports set status=status where id=?', [$id]);
            }
            try {
                (new GraphKariLinkWriter)->save($id, $old->id, self::batch($location));
                self::fail('Expected lock failure');
            } catch (PDOException $e) {
                self::assertSame($mysql ? 1205 : 5, $e->errorInfo[1]);
                self::assertSame(0, DB::transactionLevel());
                self::assertFalse(DB::getPdo()->inTransaction());
            }
        } finally {
            $holder->rollBack();
            DB::purge('holder');
        }
        self::assertSame(0, $old->kariLinks()->count());
        self::assertSame(1, (new GraphKariLinkWriter)->save($id, $old->id, self::batch($location)));
    }
}
