<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Models\GraphEdge;
use App\Models\GraphKariLink;
use App\Models\GraphNode;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\KariLocation;
use App\MosaicCode\Graph\SampleGraphWriter;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

final class G1PersistenceTest extends TestCase
{
    use DatabaseMigrations;

    private const MARKED = 'samples/reservation-app/marked';

    public function test_chained_same_method_calls_with_identical_start_positions_keep_three_keys(): void
    {
        $dir = sys_get_temp_dir().'/g1-chain-'.bin2hex(random_bytes(6));
        mkdir($dir.'/app', 0700, true);
        try {
            file_put_contents($dir.'/app/Query.php', <<<'PHP'
                <?php
                final class Query {
                    public function where(string $v): self { return $this; }
                    public function run(): void { $this->where("a")->where("b")->where("a"); }
                }
                PHP);
            $writer = new SampleGraphWriter;
            $import = Import::factory()->create();
            $keys = [];
            for ($i = 0; $i < 2; $i++) {
                $run = $writer->run($import->id, $dir, '.');
                self::assertSame('complete_for_declared_scope', $run->coverage_status);
                $calls = $run->edges()->where('type', 'CALLS')->orderBy('edge_key')->get();
                self::assertCount(3, $calls);
                self::assertCount(3, $calls->pluck('edge_key')->unique());
                foreach ($calls as $edge) {
                    self::assertSame(4, $edge->site_line);
                    self::assertSame('Query::run', $edge->source->name);
                    self::assertSame('Query::where', $edge->target->name);
                }
                $keys[] = $calls->pluck('edge_key')->all();
            }
            self::assertSame($keys[0], $keys[1]);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_sample_publication_history_and_deterministic_keys_across_runs(): void
    {
        $writer = new SampleGraphWriter;
        $import = Import::factory()->create();
        $first = $writer->run($import->id, base_path(), self::MARKED);
        self::assertSame('succeeded', $first->status);
        self::assertSame('partial', $first->coverage_status);
        self::assertSame('partial', $first->coverage_detail['status']);
        self::assertCount(11, $first->coverage_detail['unresolved_references']);
        self::assertCount(14, $first->nodes);
        self::assertCount(13, $first->edges);
        self::assertCount(0, $first->kariLinks);
        $call = $first->edges()->where('site_path', 'app/ReservationRules.php')->where('site_line', 35)->firstOrFail();
        self::assertStringEndsWith('::errors', $call->source->name);
        self::assertStringEndsWith('::minutes', $call->target->name);
        $second = $writer->run($import->id, base_path(), self::MARKED);
        foreach (['nodes' => 'node_key', 'edges' => 'edge_key'] as $relation => $column) {
            self::assertNotSame($first->$relation->first()->id, $second->$relation->first()->id);
            self::assertSame($first->$relation->pluck($column)->sort()->values()->all(), $second->$relation->pluck($column)->sort()->values()->all());
        }
        GraphRun::factory()->create(['import_id' => $import->id]);
        self::assertSame($second->id, GraphRun::latestPublished($import->id)?->id);
        foreach (['unmarked', 'fixed', 'refactored'] as $version) {
            $other = Import::factory()->create(['project_id' => $import->project_id]);
            $new = $writer->run($other->id, base_path(), 'samples/reservation-app/'.$version);
            self::assertSame('succeeded', $new->status);
            self::assertSame($new->id, GraphRun::latestPublished($other->id)?->id);
        }
        self::assertSame($second->id, GraphRun::latestPublished($import->id)->id);
        self::assertSame(13, $first->edges()->count());
        self::assertSame($import->manifest_sha256, $import->fresh()->manifest_sha256);
    }

    public function test_real_insert_failure_rolls_back_nodes_edges_and_preserves_last_success(): void
    {
        $writer = new SampleGraphWriter;
        $import = Import::factory()->create();
        $previous = $writer->run($import->id, base_path(), self::MARKED);
        $observed = [];
        GraphRun::created(function (GraphRun $run) use (&$observed) {
            $observed[] = [$run->status, $run->coverage_status, DB::transactionLevel(), GraphRun::latestPublished($run->import_id)?->id];
        });
        $writes = 0;
        GraphEdge::creating(function (GraphEdge $edge) use (&$writes) {
            if (++$writes === 2) {
                $edge->target_node_id = 0;
            }
        });
        $failed = $writer->run($import->id, base_path(), self::MARKED);
        self::assertSame([['processing', null, 0, $previous->id]], $observed);
        self::assertSame(2, $writes);
        self::assertSame('failed', $failed->status);
        self::assertSame('partial', $failed->coverage_status);
        self::assertStringContainsString('persistence_failed', $failed->coverage_detail['diagnostics'][0]);
        self::assertSame(0, $failed->nodes()->count());
        self::assertSame(0, $failed->edges()->count());
        $bad = $writer->run($import->id, base_path(), '../bad');
        self::assertSame('failed', $bad->coverage_status);
        self::assertSame('failed', $bad->status);
        self::assertSame($previous->id, GraphRun::latestPublished($import->id)?->id);
        self::assertSame($import->getRawOriginal('status'), $import->fresh()->getRawOriginal('status'));
    }

    public function test_case_distinct_files_long_identifier_and_same_line_calls_survive_db(): void
    {
        $dir = sys_get_temp_dir().'/g1-'.bin2hex(random_bytes(6));
        mkdir($dir.'/app', 0700, true);
        $name = str_repeat('Ab', 350);
        $file = str_repeat('a', 248).'.php';
        try {
            file_put_contents($dir.'/app/Foo.php', '<?php function a(){a(); b(); b();}');
            file_put_contents($dir.'/app/foo.php', '<?php function b(){a();}');
            file_put_contents($dir.'/app/'.$file, "<?php function {$name}(){}");
            $run = (new SampleGraphWriter)->run(Import::factory()->create()->id, $dir, '.');
            self::assertSame('succeeded', $run->status);
            self::assertSame('complete_for_declared_scope', $run->coverage_status);
            self::assertCount(6, $run->nodes);
            self::assertContains($name, $run->nodes->pluck('name')->all());
            self::assertContains('app/'.$file, $run->nodes->pluck('path')->all());
            $calls = $run->edges->where('type', 'CALLS');
            self::assertCount(4, $calls);
            self::assertCount(4, $calls->pluck('edge_key')->unique());
            foreach ($calls as $call) {
                self::assertSame(1, $call->site_line);
                self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $call->edge_key);
            }
            file_put_contents($dir.'/app/too.php', '<?php function '.str_repeat('x', 1025).'(){}');
            $tooLong = (new SampleGraphWriter)->run($run->import_id, $dir, '.');
            self::assertSame('failed', $tooLong->status);
            self::assertCount(0, $tooLong->nodes);
            self::assertSame($run->id, GraphRun::latestPublished($run->import_id)?->id);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_unverified_failure_at_final_transition_never_publishes_even_complete_analysis(): void
    {
        $dir = sys_get_temp_dir().'/g1-'.bin2hex(random_bytes(6));
        mkdir($dir.'/app', 0700, true);
        try {
            file_put_contents($dir.'/app/Good.php', '<?php function a(){a();}');
            file_put_contents($dir.'/app/Bad.php', '<?php class {');
            $writer = new SampleGraphWriter;
            $import = Import::factory()->create();
            $partial = $writer->run($import->id, $dir, '.');
            self::assertSame('succeeded', $partial->status);
            self::assertSame('partial', $partial->coverage_status);
            self::assertSame('app/Bad.php', $partial->coverage_detail['failed_paths'][0]['path']);
            self::assertCount(2, $partial->nodes);

            file_put_contents($dir.'/app/Bad.php', '<?php class B{}');
            $beforeCommit = [];
            GraphRun::updating(function (GraphRun $run) use (&$beforeCommit, $import) {
                $beforeCommit = [$run->nodes()->count(), $run->edges()->count(),
                    GraphRun::latestPublished($import->id)?->id, DB::transactionLevel()];

                return false;
            });
            $failed = $writer->run($import->id, $dir, '.');
            self::assertSame([4, 3, $partial->id, 1], $beforeCommit);
            self::assertSame('failed', $failed->status);
            self::assertSame('complete_for_declared_scope', $failed->coverage_status);
            self::assertCount(0, $failed->nodes);
            self::assertCount(0, $failed->edges);
            self::assertSame($partial->id, GraphRun::latestPublished($import->id)?->id);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_database_driver_and_referential_checks_are_enabled(): void
    {
        $driver = DB::getDriverName();
        if ($driver === 'mysql') {
            self::assertSame(1, (int) DB::scalar('SELECT @@foreign_key_checks'));
            self::assertStringStartsWith('8.', (string) DB::scalar('SELECT VERSION()'));
        } else {
            self::assertSame('sqlite', $driver);
            self::assertSame(1, (int) DB::scalar('PRAGMA foreign_keys'));
        }
        self::assertSame(getenv('G1_EXPECT_DRIVER') ?: $driver, $driver);
    }

    public function test_constraints_even_when_bypassing_the_writer(): void
    {
        $run = GraphRun::factory()->create();
        $a = GraphNode::factory()->create(['graph_run_id' => $run->id]);
        $other = GraphNode::factory()->create();
        $edge = GraphEdge::factory()->create(['graph_run_id' => $run->id, 'source_node_id' => $a->id]);
        $link = GraphKariLink::factory()->create(['graph_run_id' => $run->id, 'node_id' => $a->id, 'status' => 'ambiguous']);
        $this->rejected(fn () => $a->replicate()->save());
        $this->rejected(fn () => $edge->replicate()->save());
        $this->rejected(fn () => $edge->update(['target_node_id' => 0]));
        $this->rejected(fn () => $edge->refresh()->update(['target_node_id' => $other->id]));
        $this->rejected(fn () => $edge->refresh()->update(['source_node_id' => $other->id]));
        $this->rejected(fn () => $link->replicate()->save());
        $this->rejected(fn () => $link->update(['node_id' => $other->id]));
        $link->refresh()->replicate()->fill(['node_id' => $edge->refresh()->target_node_id])->save();
        self::assertSame(2, $run->kariLinks()->count());
    }

    private function rejected(callable $write): void
    {
        try {
            $write();
            self::fail('DB accepted invalid row');
        } catch (QueryException $e) {
            self::assertSame('23000', (string) $e->getCode());
        }
    }

    public function test_upgrade_after_d1_preserves_history_and_preflights_duplicate_candidates(): void
    {
        $migration = require database_path('migrations/2026_12_13_000001_extend_graph_tables.php');
        $migration->down();
        $import = Import::factory()->create();
        $location = KariLocation::factory()->create(['import_id' => $import->id]);
        $run = DB::table('graph_runs')->insertGetId(['import_id' => $import->id, 'status' => 'completed']);
        $node = DB::table('graph_nodes')->insertGetId(['graph_run_id' => $run, 'node_key' => 'old-key']);
        DB::table('graph_edges')->insert(['graph_run_id' => $run, 'edge_key' => 'old-edge', 'source_node_id' => $node, 'target_node_id' => $node]);
        $row = ['graph_run_id' => $run, 'kari_location_id' => $location->id, 'node_id' => $node, 'status' => 'ambiguous'];
        DB::table('graph_kari_links')->insert($row);
        $duplicate = DB::table('graph_kari_links')->insertGetId($row);
        try {
            $migration->up();
            self::fail('Duplicate was not detected');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('graph_kari_links に同じ候補の行が重複しています', $e->getMessage());
        }
        self::assertFalse(Schema::hasColumn('graph_runs', 'coverage_detail'));
        self::assertSame(2, DB::table('graph_kari_links')->count());
        DB::table('graph_kari_links')->where('id', $duplicate)->delete();
        $migration->up();
        $old = GraphRun::findOrFail($run);
        self::assertSame('completed', $old->status);
        self::assertSame('legacy', $old->extractor_version);
        self::assertNull($old->coverage_status);
        self::assertNull(GraphRun::latestPublished($import->id));
        self::assertSame('old-key', $old->nodes->sole()->node_key);
        self::assertSame('old-edge', $old->edges->sole()->edge_key);
        self::assertSame($node, $old->kariLinks->sole()->node_id);
        self::assertSame('succeeded', (new SampleGraphWriter)->run($import->id, base_path(), self::MARKED)->status);
        self::assertSame(1, $old->kariLinks()->count());
    }
}
