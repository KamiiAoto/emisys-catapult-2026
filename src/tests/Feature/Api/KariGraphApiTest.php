<?php

namespace Tests\Feature\Api;

use App\Models\Import;
use App\Models\Kari;
use App\Models\KariLocation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsApiExample;
use Tests\TestCase;

/**
 * G5 API contract & feature tests against the formal route in routes/api.php.
 * Uses artificial DB rows for M2 unit/feature verification (distinct from G6 live persistence).
 */
class KariGraphApiTest extends TestCase
{
    use AssertsApiExample;
    use RefreshDatabase;

    /** @return array{User, Project, Import, Kari, KariLocation} */
    private function fixture(): array
    {
        $user = User::factory()->create();
        $project = Project::factory()->create();
        $project->members()->attach($user);
        $import = Import::factory()->create(['project_id' => $project->id]);
        $kari = Kari::factory()->create(['project_id' => $project->id, 'first_import_id' => $import->id]);
        $location = KariLocation::factory()->create(['kari_id' => $kari->id, 'import_id' => $import->id]);

        return [$user, $project, $import, $kari, $location];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function graphRun(Import $import, string $status = 'succeeded', array $overrides = []): int
    {
        $defaults = [
            'import_id' => $import->id,
            'status' => $status,
            'extractor_version' => 'g5-fixture',
            'coverage_status' => $status === 'succeeded' ? 'partial' : null,
            'coverage_detail' => $status === 'succeeded' ? json_encode([
                'status' => 'partial',
                'unsupported' => [['path' => 'database/schema.sql']],
                'unresolved_references' => [],
                'diagnostics' => [['code' => 'fixture_diagnostic']],
            ], JSON_THROW_ON_ERROR) : null,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        return (int) DB::table('graph_runs')->insertGetId(array_merge($defaults, $overrides));
    }

    private function node(int $run, string $name, string $type = 'METHOD'): int
    {
        return (int) DB::table('graph_nodes')->insertGetId([
            'graph_run_id' => $run,
            'node_key' => hash('sha256', $name),
            'type' => $type,
            'name' => $name,
            'path' => 'app/F.php',
            'start_line' => 1,
            'end_line' => 2,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function edge(int $run, int $source, int $target, ?int $site, string $type = 'CALLS'): void
    {
        DB::table('graph_edges')->insert([
            'graph_run_id' => $run,
            'edge_key' => hash('sha256', "{$source}:{$target}:{$type}:".($site ?? 'null')),
            'source_node_id' => $source,
            'target_node_id' => $target,
            'type' => $type,
            'status' => 'confirmed',
            'origin' => 'parser',
            'site_path' => $site === null ? null : 'app/F.php',
            'site_line' => $site,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function link(
        int $run,
        KariLocation $location,
        ?int $node,
        string $status = 'linked',
        ?string $reason = null,
    ): void {
        DB::table('graph_kari_links')->insert([
            'graph_run_id' => $run,
            'kari_location_id' => $location->id,
            'node_id' => $node,
            'status' => $status,
            'match_level' => $node === null ? null : 'direct',
            'precision' => $node === null ? null : 'method',
            'basis' => $node === null ? 'declared_scope_exclusion' : 'fixture',
            'reason' => $node === null ? ($reason ?? 'unsupported_language') : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function url(Kari $kari, KariLocation $location): string
    {
        return "/api/karis/{$kari->id}/graph?location_id={$location->id}";
    }

    #[Test]
    public function authorization_and_location_ownership_return_401_403_404_and_422(): void
    {
        [$user, $project, $import, $kari, $location] = $this->fixture();
        [, , , , $foreignLocation] = $this->fixture();
        $url = $this->url($kari, $location);

        $this->getJson($url)->assertUnauthorized();
        $this->actingAs(User::factory()->create())->getJson($url)->assertForbidden();
        $this->actingAs($user)->getJson('/api/karis/999999999/graph?location_id=1')->assertNotFound();

        // location_id not belonging to this kari (other project, other kari, or non-existent) => 422
        $this->getJson($this->url($kari, $foreignLocation))->assertUnprocessable()->assertJsonValidationErrors('location_id');
        $other = Kari::factory()->create(['project_id' => $project->id, 'first_import_id' => $import->id]);
        $otherLocation = KariLocation::factory()->create(['kari_id' => $other->id, 'import_id' => $import->id]);
        $this->getJson($this->url($kari, $otherLocation))->assertUnprocessable()->assertJsonValidationErrors('location_id');
        $this->getJson("/api/karis/{$kari->id}/graph?location_id=999999999")->assertUnprocessable()->assertJsonValidationErrors('location_id');
    }

    #[Test]
    public function graph_generation_states_match_api_examples_and_do_not_invent_results(): void
    {
        [$user, , $import, $kari, $location] = $this->fixture();
        $this->actingAs($user);
        $url = $this->url($kari, $location);

        $notGenerated = $this->getJson($url);
        $notGenerated->assertOk()
            ->assertJsonPath('data.status', 'not_generated')
            ->assertJsonPath('data.error_message', '')
            ->assertJsonPath('data.snapshot', null)
            ->assertJsonPath('data.link', null)
            ->assertJsonPath('data.coverage', null);
        $this->assertMatchesApiExample('karis/graph-not-generated', $notGenerated);

        $this->graphRun($import, 'processing');
        $processing = $this->getJson($url);
        $processing->assertOk()
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.error_message', '')
            ->assertJsonPath('data.link', null)
            ->assertJsonPath('data.coverage', null);
        $this->assertMatchesApiExample('karis/graph-processing', $processing);

        $this->graphRun($import, 'failed');
        $failed = $this->getJson($url);
        $failed->assertOk()
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.error_message', 'グラフの生成に失敗しました。')
            ->assertJsonPath('data.link', null)
            ->assertJsonPath('data.coverage', null);
        $this->assertMatchesApiExample('karis/graph-failed', $failed);

        $this->graphRun($import);
        $linkPending = $this->getJson($url);
        $linkPending->assertOk()
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.error_message', '')
            ->assertJsonPath('data.link', null)
            ->assertJsonPath('data.coverage.status', 'partial');
        $this->assertMatchesApiExample('karis/graph-link-pending', $linkPending);
    }

    #[Test]
    public function selects_same_import_latest_published_and_preserves_parallel_edges_with_integer_ids(): void
    {
        [$user, $project, $import, $kari, $location] = $this->fixture();
        $this->graphRun($import);
        $run = $this->graphRun($import);
        $a = $this->node($run, 'a');
        $b = $this->node($run, 'b');
        $this->edge($run, $a, $b, 1);
        $this->edge($run, $a, $b, 2);
        $this->link($run, $location, $a);
        $this->graphRun($import, 'processing');
        $other = Import::factory()->create(['project_id' => $project->id]);
        $this->graphRun($other);

        $response = $this->actingAs($user)->getJson($this->url($kari, $location));
        $response->assertOk()
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.error_message', '')
            ->assertJsonPath('data.snapshot.import_id', $import->id)
            ->assertJsonPath('data.snapshot.graph_run_id', $run)
            ->assertJsonPath('data.center', $a)
            ->assertJsonCount(2, 'data.nodes')
            ->assertJsonCount(2, 'data.edges')
            ->assertJsonPath('data.coverage.status', 'partial')
            ->assertJsonPath('data.truncated', false);
        $this->assertMatchesApiExample('karis/graph', $response);

        // Public IDs are DB integers; internal node_key/edge_key/diagnostics are never exposed
        $this->assertIsInt($response->json('data.snapshot.import_id'));
        $this->assertIsInt($response->json('data.snapshot.graph_run_id'));
        $this->assertIsInt($response->json('data.center'));
        $this->assertIsInt($response->json('data.nodes.0.id'));
        $this->assertIsInt($response->json('data.edges.0.id'));
        $this->assertIsInt($response->json('data.edges.0.source'));
        $this->assertIsInt($response->json('data.edges.0.target'));
        $this->assertArrayNotHasKey('node_key', $response->json('data.nodes.0'));
        $this->assertArrayNotHasKey('edge_key', $response->json('data.edges.0'));
        $this->assertArrayNotHasKey('diagnostics', $response->json('data.coverage'));
        $this->assertArrayNotHasKey('graph_state', $response->json('data'));

        $this->getJson($this->url($kari, $location).'&depth=0')->assertOk()
            ->assertJsonPath('data.coverage.status', 'partial')
            ->assertJsonPath('data.truncated', true);
    }

    #[Test]
    public function latest_published_excludes_legacy_missing_coverage_and_unpublishable_runs(): void
    {
        [$user, , $import, $kari, $location] = $this->fixture();
        $this->actingAs($user);
        $url = $this->url($kari, $location);

        // Only legacy / missing-coverage / unpublishable runs exist => not_generated
        $this->graphRun($import, 'succeeded', ['extractor_version' => 'legacy']);
        $this->graphRun($import, 'completed', ['extractor_version' => 'legacy', 'coverage_status' => null, 'coverage_detail' => null]);
        $this->graphRun($import, 'processing', ['extractor_version' => 'legacy']);
        $this->graphRun($import, 'succeeded', ['coverage_status' => null]);
        $this->graphRun($import, 'succeeded', ['coverage_status' => 'failed']);
        $this->graphRun($import, 'succeeded', ['coverage_detail' => null]);

        $notGenerated = $this->getJson($url);
        $notGenerated->assertOk()
            ->assertJsonPath('data.status', 'not_generated')
            ->assertJsonPath('data.snapshot', null);
        $this->assertMatchesApiExample('karis/graph-not-generated', $notGenerated);

        // Publishable run is chosen even when followed by newer legacy/incomplete/processing/failed runs
        $published = $this->graphRun($import, 'succeeded', [
            'coverage_status' => 'complete_for_declared_scope',
            'coverage_detail' => json_encode([
                'status' => 'complete_for_declared_scope',
                'unsupported' => [],
                'unresolved_references' => [],
                'diagnostics' => [],
            ], JSON_THROW_ON_ERROR),
        ]);
        $node = $this->node($published, 'target');
        $this->link($published, $location, $node);

        $this->graphRun($import, 'succeeded', ['extractor_version' => 'legacy']);
        $this->graphRun($import, 'succeeded', ['coverage_status' => 'failed']);
        $this->graphRun($import, 'succeeded', ['coverage_detail' => null]);
        $this->graphRun($import, 'processing');
        $this->graphRun($import, 'failed');

        $response = $this->getJson($url);
        $response->assertOk()
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.snapshot.graph_run_id', $published)
            ->assertJsonPath('data.coverage.status', 'complete_for_declared_scope')
            ->assertJsonPath('data.center', $node);
        $this->assertMatchesApiExample('karis/graph', $response);
    }

    #[Test]
    public function ambiguous_candidates_cannot_be_silently_dropped_and_match_api_example(): void
    {
        [$user, , $import, $kari, $location] = $this->fixture();
        $run = $this->graphRun($import);
        $a = $this->node($run, 'a');
        $b = $this->node($run, 'b');
        $this->link($run, $location, $a, 'ambiguous');
        $this->link($run, $location, $b, 'ambiguous');
        $url = $this->url($kari, $location);

        $response = $this->actingAs($user)->getJson($url);
        $response->assertOk()
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.center', null)
            ->assertJsonPath('data.link.status', 'ambiguous')
            ->assertJsonPath('data.link.node_ids', [$a, $b]);
        $this->assertMatchesApiExample('karis/graph-ambiguous', $response);

        $this->getJson($url.'&max_nodes=1')->assertUnprocessable()->assertJsonValidationErrors('max_nodes');
    }

    #[Test]
    public function negative_links_unmatched_and_out_of_scope_differ_from_link_pending(): void
    {
        [$user, , $import, $kari, $location] = $this->fixture();
        $this->actingAs($user);
        $url = $this->url($kari, $location);

        // Published run without G6 rows => status=succeeded, link=null
        $runPending = $this->graphRun($import);
        $pending = $this->getJson($url);
        $pending->assertOk()
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.snapshot.graph_run_id', $runPending)
            ->assertJsonPath('data.link', null)
            ->assertJsonPath('data.coverage.status', 'partial');
        $this->assertMatchesApiExample('karis/graph-link-pending', $pending);

        // Published run with unmatched G6 row => status=succeeded, link.status=unmatched
        $runUnmatched = $this->graphRun($import);
        $this->link($runUnmatched, $location, null, 'unmatched', 'snippet_hash_mismatch');
        $unmatched = $this->getJson($url);
        $unmatched->assertOk()
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.snapshot.graph_run_id', $runUnmatched)
            ->assertJsonPath('data.link.status', 'unmatched')
            ->assertJsonPath('data.link.reason', 'snippet_hash_mismatch')
            ->assertJsonPath('data.center', null)
            ->assertJsonPath('data.coverage.status', 'partial')
            ->assertJsonCount(0, 'data.nodes');
        $this->assertMatchesApiExample('karis/graph-unmatched', $unmatched);

        // Published run with out_of_scope G6 row => status=succeeded, link.status=out_of_scope
        $runOutOfScope = $this->graphRun($import);
        $this->link($runOutOfScope, $location, null, 'out_of_scope', 'unsupported_language');
        $outOfScope = $this->getJson($url);
        $outOfScope->assertOk()
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.snapshot.graph_run_id', $runOutOfScope)
            ->assertJsonPath('data.link.status', 'out_of_scope')
            ->assertJsonPath('data.link.reason', 'unsupported_language')
            ->assertJsonPath('data.center', null)
            ->assertJsonCount(0, 'data.nodes');
        $this->assertMatchesApiExample('karis/graph-unmatched', $outOfScope);
    }

    #[Test]
    public function malformed_query_and_duplicate_keys_are_422(): void
    {
        [$user, , , $kari, $location] = $this->fixture();
        $this->actingAs($user)->getJson("/api/karis/{$kari->id}/graph")->assertUnprocessable()->assertJsonValidationErrors('location_id');
        $this->getJson($this->url($kari, $location).'&depth=4')->assertUnprocessable()->assertJsonValidationErrors('depth');
        $this->getJson($this->url($kari, $location).'&edge_types=CALLS,CALLS')->assertUnprocessable()->assertJsonValidationErrors('edge_types');
        $this->getJson($this->url($kari, $location).'&depth=1&depth=2')->assertUnprocessable()->assertJsonValidationErrors('query');
        $this->getJson($this->url($kari, $location).'&unknown=1')->assertUnprocessable()->assertJsonValidationErrors('query');
    }

    #[Test]
    public function corrupt_coverage_detail_fails_closed_with_500(): void
    {
        [$user, , $import, $kari, $location] = $this->fixture();
        $this->graphRun($import, 'succeeded', [
            'coverage_status' => 'partial',
            'coverage_detail' => json_encode(['status' => 'complete_for_declared_scope'], JSON_THROW_ON_ERROR),
        ]);

        $this->actingAs($user)->getJson($this->url($kari, $location))->assertStatus(500);
    }
}
