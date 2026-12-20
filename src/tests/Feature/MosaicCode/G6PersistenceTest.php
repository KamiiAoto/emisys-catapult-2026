<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Enums\ImportStatus;
use App\Models\GraphKariLink;
use App\Models\GraphNode;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\KariLocation;
use App\MosaicCode\Graph\SampleGraphWriter;
use App\Services\GraphKariLinkWriter;
use DomainException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class G6PersistenceTest extends TestCase
{
    use DatabaseMigrations;

    private function published(Import $import): GraphRun
    {
        return GraphRun::factory()->create([
            'import_id' => $import->id, 'status' => 'succeeded',
            'coverage_status' => 'partial', 'coverage_detail' => ['status' => 'partial'],
        ]);
    }

    /**
     * @param  list<int>  $nodes
     * @return array<string, mixed>
     */
    private function locationResult(int $location, string $status = 'unmatched', array $nodes = []): array
    {
        return [
            'kari_location_id' => $location, 'status' => $status, 'node_ids' => $nodes,
            'match_level' => $nodes ? 'direct' : null, 'precision' => $nodes ? 'method' : null,
            'basis' => match ($status) {
                'linked' => 'same_snapshot_containment',
                'ambiguous' => 'same_rank_containment',
                'out_of_scope' => 'declared_scope_exclusion',
                default => 'in_scope_lookup_failed',
            },
            'reason' => match ($status) {
                'linked' => null,
                'ambiguous' => 'multiple_containing_nodes',
                'out_of_scope' => 'unsupported_language',
                default => 'no_containing_node',
            },
        ];
    }

    /** @param list<array<string, mixed>> $batch */
    private function rejected(GraphRun $run, array $batch, ?int $importId = null): void
    {
        $before = GraphKariLink::query()->orderBy('id')->get()->toArray();
        try {
            (new GraphKariLinkWriter)->save($importId ?? $run->import_id, $run->id, $batch);
            self::fail('Expected the entire batch to be rejected.');
        } catch (DomainException) {
            self::assertSame($before, GraphKariLink::query()->orderBy('id')->get()->toArray());
        }
    }

    public function test_all_locations_and_candidates_are_saved_once_on_a_real_g1_run(): void
    {
        $import = Import::factory()->create();
        $run = (new SampleGraphWriter)->run($import->id, base_path(), 'samples/reservation-app/marked');
        $method = $run->nodes()->where('type', 'METHOD')->firstOrFail();
        $class = $run->nodes()->where('type', 'CLASS')->firstOrFail();
        $ids = $run->nodes()->where('type', 'METHOD')->orderBy('id')->limit(3)->pluck('id')->all();
        $first = KariLocation::factory()->create(['import_id' => $import->id]);
        $second = KariLocation::factory()->create([
            'import_id' => $import->id, 'kari_id' => $first->kari_id, 'marker_present' => false,
        ]);
        [$a, $b, $c] = KariLocation::factory()->count(3)->create(['import_id' => $import->id]);
        $fallback = $this->locationResult($second->id, 'linked', [$class->id]);
        $fallback['match_level'] = 'enclosing_fallback';
        $fallback['precision'] = 'class';
        $fallback['basis'] = 'enclosing_class_fallback';
        $batch = [
            $this->locationResult($c->id, 'out_of_scope'), $fallback, $this->locationResult($a->id, 'ambiguous', $ids),
            $this->locationResult($first->id, 'linked', [$method->id]), $this->locationResult($b->id),
        ];
        self::assertSame(7, (new GraphKariLinkWriter)->save($import->id, $run->id, $batch));
        self::assertSame(7, $run->kariLinks()->count());
        foreach ($batch as $result) {
            $expected = $result['node_ids'] ?: [null];
            unset($result['node_ids']);
            foreach ($expected as $node) {
                $this->assertDatabaseHas('graph_kari_links', $result + ['graph_run_id' => $run->id, 'node_id' => $node]);
            }
        }
        $this->rejected($run, $batch);
        self::assertFalse($second->refresh()->marker_present);
        self::assertSame('partial', $run->refresh()->coverage_status);
    }

    public function test_wrong_import_other_run_and_incomplete_or_mixed_sets_are_rejected(): void
    {
        $import = Import::factory()->create();
        $other = Import::factory()->create(['project_id' => $import->project_id, 'commit_sha' => $import->commit_sha]);
        $old = $this->published($import);
        $foreign = GraphNode::factory()->create(['graph_run_id' => $old->id]);
        $run = $this->published($import);
        $node = GraphNode::factory()->create(['graph_run_id' => $run->id]);
        [$a, $b] = KariLocation::factory()->count(2)->create(['import_id' => $import->id]);
        $wrong = KariLocation::factory()->create(['import_id' => $other->id]);
        $one = $this->locationResult($a->id);
        $two = $this->locationResult($b->id);
        $this->rejected($run, [$one, $two], $other->id);
        $this->rejected($run, [$one]);
        $this->rejected($run, [$one, $two, $two]);
        $this->rejected($run, [$one, $two, $this->locationResult($b->id, 'linked', [$node->id])]);
        foreach ([
            $this->locationResult($wrong->id),
            $this->locationResult($b->id, 'linked', [$foreign->id]),
            $this->locationResult($b->id, 'ambiguous', [$node->id, $foreign->id]),
            $this->locationResult($b->id, 'ambiguous', [$node->id, $node->id]),
            $this->locationResult($b->id, 'ambiguous', [$node->id]),
            $this->locationResult($b->id, 'linked'),
            $this->locationResult($b->id, 'out_of_scope', [$node->id]),
            $this->locationResult($b->id, 'stale'),
            $this->locationResult($b->id, 'unknown'),
            ['basis' => str_repeat('あ', 65)] + $two,
            ['basis' => null] + $two,
            ['match_level' => 'direct'] + $two,
            ['kari_location_id' => (string) $b->id] + $two,
            ['import_id' => $other->id] + $two,
        ] as $invalid) {
            $this->rejected($run, [$one, $invalid]);
        }
        self::assertSame(0, GraphKariLink::query()->count());
    }

    public function test_even_a_single_existing_null_link_blocks_the_whole_run_but_not_a_new_run(): void
    {
        $import = Import::factory()->create();
        $run = $this->published($import);
        [$a, $b] = KariLocation::factory()->count(2)->create(['import_id' => $import->id]);
        $link = GraphKariLink::factory()->create(['graph_run_id' => $run->id, 'kari_location_id' => $a->id]);
        $batch = [$this->locationResult($b->id), $this->locationResult($a->id, 'out_of_scope')];
        $this->rejected($run, $batch);
        $next = $this->published($import);
        self::assertSame(2, (new GraphKariLinkWriter)->save($import->id, $next->id, $batch));
        $this->rejected($next, $batch);
        self::assertSame(2, $next->kariLinks()->whereNull('node_id')->count());
        self::assertSame([$link->id], $run->kariLinks()->pluck('id')->all());
    }

    public function test_publication_and_import_state_are_rechecked_even_for_empty_input(): void
    {
        $import = Import::factory()->create();
        $old = $this->published($import);
        $run = $this->published($import);
        $this->rejected($old, []);
        foreach (['processing', 'failed'] as $status) {
            $run->update(['status' => $status]);
            $this->rejected($run, []);
        }
        $run->update(['status' => 'succeeded', 'extractor_version' => 'legacy']);
        $this->rejected($run, []);
        $run->update(['extractor_version' => 'fixture', 'coverage_detail' => null]);
        $this->rejected($run, []);
        $run->update(['coverage_detail' => ['status' => 'partial']]);
        $import->update(['status' => ImportStatus::Failed]);
        $this->rejected($run, []);
        $import->update(['status' => ImportStatus::Succeeded]);
        self::assertSame(0, (new GraphKariLinkWriter)->save($import->id, $run->id, []));
        self::assertSame(0, $run->kariLinks()->count());
    }

    public function test_run_lock_and_replay_of_a_null_link(): void
    {
        $import = Import::factory()->create();
        $run = $this->published($import);
        $location = KariLocation::factory()->create(['import_id' => $import->id]);
        $batch = [$this->locationResult($location->id)];
        $mysql = DB::getDriverName() === 'mysql';
        $shared = DB::connection()->getDatabaseName() !== ':memory:';
        $observed = false;
        $writer = new GraphKariLinkWriter;
        if ($shared) {
            config(['database.connections.competitor' => config('database.connections.'.DB::getDefaultConnection())]);
            self::assertSame('competitor', DB::connection('competitor')->getName());
            self::assertNotSame(DB::connection()->getPdo(), DB::connection('competitor')->getPdo());
            DB::connection('competitor')->statement($mysql ? 'SET SESSION innodb_lock_wait_timeout = 1' : 'PRAGMA busy_timeout = 50');
        }
        DB::listen(function (QueryExecuted $query) use ($mysql, $shared, &$observed, $writer, $import, $run, $batch) {
            // MySQL は親行をロックした直後、SQLite は書込み開始後に別接続で競合させる。
            $target = $mysql
                ? str_contains($query->sql, 'graph_runs') && str_contains($query->sql, 'for update')
                : str_starts_with($query->sql, 'insert into') && str_contains($query->sql, 'graph_kari_links');
            if ($observed || ! $target) {
                return;
            }
            $observed = true;
            self::assertSame(1, DB::transactionLevel());
            if (! $shared) {
                return;
            }
            try {
                DB::usingConnection('competitor', fn () => $writer->save($import->id, $run->id, $batch));
                self::fail('Concurrent writer must not commit.');
            } catch (QueryException $e) {
                self::assertSame($mysql ? 1205 : 5, $e->errorInfo[1]);
            }
        });
        try {
            self::assertSame(1, $writer->save($import->id, $run->id, $batch));
            self::assertTrue($observed);
            $this->rejected($run, $batch);
            self::assertSame(1, $run->kariLinks()->whereNull('node_id')->count());
        } finally {
            DB::purge('competitor');
        }
    }

    public function test_database_failure_after_a_written_chunk_rolls_back_and_retry_is_complete(): void
    {
        $import = Import::factory()->create();
        $run = $this->published($import);
        $location = KariLocation::factory()->create(['import_id' => $import->id]);
        $ids = GraphNode::factory()->count(91)->create(['graph_run_id' => $run->id])->pluck('id')->all();
        $batch = [$this->locationResult($location->id, 'ambiguous', $ids)];
        $observed = 0;
        DB::listen(function (QueryExecuted $query) use ($run, &$observed) {
            if ($observed === 0 && str_starts_with($query->sql, 'insert into') && str_contains($query->sql, 'graph_kari_links')) {
                $observed = $run->kariLinks()->count();
                self::assertSame(1, DB::transactionLevel());
                // 既に書けた候補を重複させ、実際の一意制約エラーを発生させる。
                $run->kariLinks()->firstOrFail()->replicate()->save();
            }
        });
        $writer = new GraphKariLinkWriter;
        try {
            $writer->save($import->id, $run->id, $batch);
            self::fail('Expected a duplicate candidate error.');
        } catch (QueryException $e) {
            self::assertSame('23000', (string) $e->getCode());
        }
        self::assertSame(90, $observed);
        self::assertSame(0, $run->kariLinks()->count());
        self::assertSame('succeeded', $run->refresh()->status);
        self::assertSame(ImportStatus::Succeeded, $import->refresh()->status);
        self::assertSame(91, $writer->save($import->id, $run->id, $batch));
        self::assertSame($ids, $run->kariLinks()->orderBy('node_id')->pluck('node_id')->all());
    }
}
