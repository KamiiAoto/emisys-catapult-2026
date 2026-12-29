<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Enums\ImportStatus;
use App\Models\GraphReviewCandidate;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\ImportEvidenceDocument;
use App\Services\ImportApplier;
use App\Services\ImportedGraphLinker;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class CandidateBoundaryTest extends TestCase
{
    use DatabaseMigrations;

    public static function inputs(): iterable
    {
        yield 'long' => [str_repeat('あ', 301)];
        yield 'binary' => ['\xFF\xD8\xFF'];
        yield 'version' => ['ok', str_repeat('v', 65), 'alpha'];
        yield 'scope' => ['ok', '2.0', str_repeat('あ', 129)];
        yield 'unrelated oauth' => ['ok', '2.0', 'alpha', false, true];
        yield 'document write failure' => ['ok', '2.0', 'alpha', true];
        yield 'inclusive' => [str_repeat('あ', 255), str_repeat('1', 64), str_repeat('あ', 128)];
    }

    #[DataProvider('inputs')]
    public function test_storage(string $value, string $version = '2.0', string $scope = 'alpha', bool $failWrite = false, bool $oauth = false): void
    {
        $root = sys_get_temp_dir().'/candidate-'.uniqid();
        File::ensureDirectoryExists($root.'/app');
        File::ensureDirectoryExists($root.'/config');
        try {
            $source = <<<PHP
<?php
namespace Sample;
class LoanRule {
    const LIMIT = 125;
    const OTHER = "{$value}";
    function check(\$x) {
        if (\$x > self::LIMIT) return true;
        return \$x === self::OTHER;
    }
}
PHP;
            File::put($root.'/app/LoanRule.php', $source);
            File::put($root.'/config/app.php', "<?php return ['version'=>'$version','scope'=>'$scope'];");
            if ($oauth) {
                File::put($root.'/config/oauth.php', "<?php return ['version'=>'v3','scope'=>'read:user'];");
            }
            File::put($root.'/README.md', 'LoanRule::LIMIT は正式合意済み');
            $import = Import::factory()->create(['status' => ImportStatus::Processing]);
            app(ImportApplier::class)->apply($import, $root);
            if ($failWrite) {
                DB::connection()->beforeExecuting(static function (string $sql): void {
                    if (str_starts_with($sql, 'insert into') && str_contains($sql, 'import_evidence_documents')) {
                        DB::statement('INSERT INTO missing_boundary_table (id) VALUES (1)');
                    }
                });
                try {
                    app(ImportedGraphLinker::class)->run($import->id, $root);
                    self::fail('Expected document insert failure');
                } catch (QueryException $e) {
                    self::assertStringContainsString('missing_boundary_table', $e->getMessage());
                    $run = GraphRun::latestPublished($import->id);
                    self::assertNotNull($run);
                    self::assertSame('not_analyzed', $run->candidate_scan_status);
                    self::assertSame(0, GraphReviewCandidate::where('graph_run_id', $run->id)->count());
                    self::assertNull($import->refresh()->declared_version);
                }

                return;
            }
            try {
                app(ImportedGraphLinker::class)->run($import->id, $root);
            } finally {
                $run = GraphRun::latestPublished($import->id);
                self::assertNotNull($run);
                $rows = GraphReviewCandidate::where('graph_run_id', $run->id)->get()->keyBy('constant_name');
                $docs = ImportEvidenceDocument::where('import_id', $import->id)->get();
                self::assertSame([2, 1, 'completed'], [$rows->count(), $docs->count(), $run->candidate_scan_status]);
            }
            self::assertSame('125', $rows['LIMIT']->origin_value);
            self::assertSame('LoanRule::LIMIT は正式合意済み', $docs->sole()->content);
            $other = $rows['OTHER'];
            self::assertSame(hash('sha256', $source), $other->content_sha256);
            self::assertSame(8, $other->start_line);
            self::assertSame(strpos($source, 'self::OTHER'), $other->start_offset);
            self::assertSame(5, $other->origin_start_line);
            self::assertSame(hash('sha256', $source), $other->origin_content_sha256);
            self::assertTrue($other->g7_verified);
            if ($value === 'ok' || mb_strlen($value) === 255) {
                self::assertSame($value, $other->origin_value);
            } else {
                self::assertNull($other->origin_value);
                self::assertSame('unresolved', $other->origin_status);
            }
            self::assertSame(strlen($version) > 64 ? null : $version, $import->refresh()->declared_version);
            self::assertSame(mb_strlen($scope) > 128 ? null : $scope, $import->declared_scope);
        } finally {
            File::deleteDirectory($root);
        }
    }
}
