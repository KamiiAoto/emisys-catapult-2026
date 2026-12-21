<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\GraphRun;
use App\Models\Import;
use App\Models\Kari;
use App\Models\KariLocation;
use App\Models\Project;
use App\Models\User;
use App\MosaicCode\Graph\SampleGraphWriter;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class KariGraphPublishedDiagnosticsTest extends TestCase
{
    use DatabaseMigrations;

    public function test_published_complete_run_with_duplicate_declaration_warning_remains_readable(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->create();
        $project->members()->attach($user);
        $import = Import::factory()->create(['project_id' => $project->id]);
        $kari = Kari::factory()->create(['project_id' => $project->id, 'first_import_id' => $import->id]);
        $location = KariLocation::factory()->create(['kari_id' => $kari->id, 'import_id' => $import->id]);
        $url = "/api/karis/{$kari->id}/graph?location_id={$location->id}";

        $dir = sys_get_temp_dir().'/g5-diagnostics-'.bin2hex(random_bytes(6));
        mkdir($dir.'/app', 0700, true);

        try {
            file_put_contents($dir.'/app/helpers.php', '<?php function format_price(): int { return 1; }');
            $writer = new SampleGraphWriter;
            $control = $writer->run($import->id, $dir, '.');
            self::assertSame('succeeded', $control->status);
            self::assertSame('complete_for_declared_scope', $control->coverage_status);
            self::assertSame([], $control->coverage_detail['diagnostics']);
            $this->actingAs($user)->getJson($url)->assertOk()
                ->assertJsonPath('data.snapshot.graph_run_id', $control->id);

            file_put_contents($dir.'/app/legacy_helpers.php', '<?php function format_price(): int { return 2; }');
            $warned = $writer->run($import->id, $dir, '.');
            self::assertSame('succeeded', $warned->status);
            self::assertSame('complete_for_declared_scope', $warned->coverage_status);
            self::assertSame([], $warned->coverage_detail['unresolved_references']);
            self::assertStringContainsString(
                "Duplicate or ambiguous function declaration 'format_price'",
                implode("\n", $warned->coverage_detail['diagnostics']),
            );
            self::assertSame($warned->id, GraphRun::latestPublished($import->id)?->id);

            $response = $this->getJson($url)->assertOk()
                ->assertJsonPath('data.status', 'succeeded')
                ->assertJsonPath('data.snapshot.import_id', $import->id)
                ->assertJsonPath('data.snapshot.graph_run_id', $warned->id)
                ->assertJsonPath('data.coverage.status', 'complete_for_declared_scope')
                ->assertJsonPath('data.link', null);
            self::assertArrayNotHasKey('diagnostics', $response->json('data.coverage'));

            // Unresolved references still contradict a complete run. Do not fall back to the older run.
            $detail = $warned->coverage_detail;
            $detail['unresolved_references'] = [['target' => 'missing']];
            $warned->update(['coverage_detail' => $detail]);
            $this->getJson($url)->assertStatus(500);
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
