<?php

namespace Tests\Feature\Database;

use App\Models\GraphEdge;
use App\Models\GraphKariLink;
use App\Models\GraphNode;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\KariLocation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * G1 #29：グラフの 4 表の列と制約（docs/db.md §3）。
 * マイグレーションを戻して当て直すテストがあるので、RefreshDatabase ではなく DatabaseMigrations を使う。
 */
class GraphTablesTest extends TestCase
{
    use DatabaseMigrations;

    #[Test]
    public function 重複や別の地図の点は_db_が断る(): void
    {
        $run = GraphRun::factory()->create();
        $a = GraphNode::factory()->create(['graph_run_id' => $run->id]);
        $other = GraphNode::factory()->create();
        $edge = GraphEdge::factory()->create(['graph_run_id' => $run->id, 'source_node_id' => $a->id]);
        $link = GraphKariLink::factory()->create(['graph_run_id' => $run->id, 'node_id' => $a->id, 'status' => 'ambiguous']);

        $this->assertRejected(fn () => $a->replicate()->save());
        $this->assertRejected(fn () => $edge->replicate()->save());
        $this->assertRejected(fn () => $edge->refresh()->update(['target_node_id' => $other->id]));
        $this->assertRejected(fn () => $edge->refresh()->update(['source_node_id' => $other->id]));
        $this->assertRejected(fn () => $link->replicate()->save());
        $this->assertRejected(fn () => $link->refresh()->update(['node_id' => $other->id]));

        // 別の候補の点なら、同じ目印に 2 行目を入れられる（ambiguous）
        $link->refresh()->replicate()->fill(['node_id' => $edge->refresh()->target_node_id])->save();
        $this->assertSame(2, $run->kariLinks()->count());
    }

    #[Test]
    public function ダミーのリンクは_取込みもプロジェクトもそろう(): void
    {
        $link = GraphKariLink::factory()->create();
        $import = $link->run->import;

        $this->assertSame($import->id, $link->kariLocation->import_id);
        $this->assertSame($import->project_id, $link->kariLocation->kari->project_id);
    }

    #[Test]
    public function 読む側は_完了していて被覆のある_id_が一番大きい_run_を使う(): void
    {
        $import = Import::factory()->create();
        $make = fn (array $values) => GraphRun::factory()->create($values + [
            'import_id' => $import->id,
            'status' => 'succeeded',
            'coverage_status' => 'partial',
            'coverage_detail' => ['diagnostics' => []],
        ]);

        $latestId = fn () => GraphRun::latestPublished($import->id)?->id;

        $partial = $make([]);
        $this->assertSame($partial->id, $latestId());
        $expected = $make(['coverage_status' => 'complete_for_declared_scope']);
        $make(['status' => 'processing']);
        $make(['status' => 'failed']);
        $make(['coverage_status' => 'failed']);
        $make(['coverage_status' => null]);
        $make(['coverage_detail' => null]);
        $make(['extractor_version' => 'legacy']);
        $make(['import_id' => Import::factory()->create()->id]);

        $this->assertSame($expected->id, $latestId());
        $this->assertSame(['diagnostics' => []], $expected->refresh()->coverage_detail);
    }

    #[Test]
    public function 列を足す前の行は残り_重複したリンクがあれば始める前に止まる(): void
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

        $stopped = false;
        try {
            $migration->up();
        } catch (RuntimeException) {
            $stopped = true;
        }
        $this->assertTrue($stopped);
        $this->assertFalse(Schema::hasColumn('graph_runs', 'coverage_detail'));
        $this->assertSame(2, DB::table('graph_kari_links')->count());

        // node_id が空の行どうしの重複では止まらない（G6 で守る）
        DB::table('graph_kari_links')->where('id', $duplicate)->delete();
        $unmatched = ['node_id' => null, 'status' => 'unmatched'] + $row;
        DB::table('graph_kari_links')->insert([$unmatched, $unmatched]);
        $migration->up();

        $old = GraphRun::findOrFail($run);
        $this->assertSame('completed', $old->status);
        $this->assertSame('legacy', $old->extractor_version);
        $this->assertNull(GraphRun::latestPublished($import->id));
        $this->assertSame('old-key', $old->nodes->sole()->node_key);
        $this->assertSame('old-edge', $old->edges->sole()->edge_key);
        $this->assertSame($node, $old->kariLinks->whereNotNull('node_id')->sole()->node_id);
        $this->assertSame(3, $old->kariLinks->count());
    }

    private function assertRejected(callable $write): void
    {
        try {
            $write();
        } catch (QueryException $e) {
            $this->assertSame('23000', (string) $e->getCode());

            return;
        }
        $this->fail('DB が断るはずの行が入った');
    }
}
