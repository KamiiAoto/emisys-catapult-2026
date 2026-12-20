<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Enums\ImportStatus;
use App\Jobs\RunImport;
use App\Models\GraphRun;
use App\Models\Import;
use App\Services\GithubRepository;
use App\Services\ImportApplier;
use App\Services\ImportedGraphLinker;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class G6RunImportConnectionTest extends TestCase
{
    use DatabaseMigrations;

    private function import(Import $import, ?string $sample, bool $extraPhp = false): Import
    {
        $root = null;
        $this->mock(GithubRepository::class, function ($mock) use ($sample, $extraPhp, &$root): void {
            $mock->shouldReceive('download')->once()->andReturnUsing(function ($url, $token, $dir) use ($sample, $extraPhp, &$root): array {
                $root = $dir.'/source';
                if ($sample === null) {
                    File::ensureDirectoryExists($root);
                } else {
                    self::assertTrue(File::copyDirectory(base_path('samples/reservation-app/'.$sample), $root));
                }

                if ($extraPhp) {
                    File::ensureDirectoryExists($root.'/routes');
                    File::put($root.'/routes/extra.php', "<?php\nfunction extraRoute(): int { return 1; }\n");
                }

                return ['root' => $root, 'commit_sha' => str_repeat($sample === 'marked' ? 'a' : 'b', 40)];
            });
        });
        app()->call([new RunImport($import->id), 'handle']);
        self::assertIsString($root);
        self::assertDirectoryDoesNotExist(dirname($root));

        return $import->refresh();
    }

    public function test_automatic_job_saves_links_for_both_versions_and_preserves_old_history(): void
    {
        $marked = $this->import(Import::factory()->create(['status' => ImportStatus::Processing]), 'marked');
        self::assertSame(ImportStatus::Succeeded, $marked->status);
        $first = GraphRun::latestPublished($marked->id);
        self::assertNotNull($first);
        self::assertSame(10, $first->kariLinks()->count());
        self::assertSame(7, $first->kariLinks()->where('status', 'linked')->count());
        self::assertSame(3, $first->kariLinks()->where('status', 'out_of_scope')->count());
        $old = $first->kariLinks()->orderBy('id')->get()->toArray();

        $unmarked = $this->import(Import::factory()->create([
            'status' => ImportStatus::Processing, 'project_id' => $marked->project_id,
        ]), 'unmarked');
        self::assertSame(ImportStatus::Succeeded, $unmarked->status);
        $second = GraphRun::latestPublished($unmarked->id);
        self::assertNotNull($second);
        $locations = $unmarked->kariLocations()->where('marker_present', false)->pluck('id')->all();
        self::assertNotEmpty($locations);
        self::assertEqualsCanonicalizing($locations, $second->kariLinks()->pluck('kari_location_id')->all());
        self::assertSame($old, $first->kariLinks()->orderBy('id')->get()->toArray());
    }

    public function test_automatic_import_uses_the_same_app_php_scope_as_g1(): void
    {
        $import = $this->import(Import::factory()->create(['status' => ImportStatus::Processing]), 'marked', extraPhp: true);
        self::assertSame(ImportStatus::Succeeded, $import->status);
        $run = GraphRun::latestPublished($import->id);
        self::assertNotNull($run);
        self::assertSame('app/*.php', $run->coverage_detail['scope']);
        self::assertContains('routes/extra.php', array_column($run->coverage_detail['excluded_paths'], 'path'));
        self::assertFalse($run->nodes()->where('path', 'routes/extra.php')->exists());
        self::assertSame(10, $run->kariLinks()->count());
    }

    public function test_graph_failure_does_not_fail_import_or_publish_partial_rows(): void
    {
        $import = $this->import(Import::factory()->create(['status' => ImportStatus::Processing]), null);
        self::assertSame(ImportStatus::Succeeded, $import->status);
        $failed = GraphRun::query()->where('import_id', $import->id)->sole();
        self::assertSame('failed', $failed->status);
        self::assertSame(0, $failed->nodes()->count());
        self::assertSame(0, $failed->kariLinks()->count());
    }

    public function test_a_different_directory_cannot_be_published_for_a_successful_import(): void
    {
        $import = Import::factory()->create(['status' => ImportStatus::Processing]);
        app(ImportApplier::class)->apply($import, base_path('samples/reservation-app/marked'));
        app(ImportedGraphLinker::class)->run($import->id, base_path('samples/reservation-app/unmarked'));
        self::assertSame(ImportStatus::Succeeded, $import->refresh()->status);
        $failed = GraphRun::query()->where('import_id', $import->id)->sole();
        self::assertSame('failed', $failed->status);
        self::assertContains('import_manifest_mismatch', $failed->coverage_detail['diagnostics']);
        self::assertSame(0, $failed->kariLinks()->count());
    }
}
