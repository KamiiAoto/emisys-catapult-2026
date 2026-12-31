<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Enums\ImportStatus;
use App\Models\GraphReviewCandidate;
use App\Models\GraphRun;
use App\Models\Import;
use App\Services\ImportApplier;
use App\Services\ImportedGraphLinker;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use ReflectionMethod;
use Tests\TestCase;

final class GraphReviewCandidatePersistenceTest extends TestCase
{
    use DatabaseMigrations;

    public function test_snippet_over_65535_bytes_is_fitted_without_changing_g7_hash_or_verification(): void
    {
        $tempDir = sys_get_temp_dir().'/emisys-pr218-long-snippet-'.uniqid();
        File::ensureDirectoryExists($tempDir.'/app');

        try {
            // 65,535 バイト境界をマルチバイト UTF-8 文字（3 バイト「あ」）でまたぐ長い比較行
            $padding = str_repeat('あ', 22000); // 66,000 bytes
            $source = <<<PHP
<?php
namespace Sample\Boundary;

final class LongLineRules
{
    public const LIMIT = 10;

    public function check(int \$value): bool
    {
        \$label = '{$padding}'; if (\$value > self::LIMIT) { return \$label !== ''; }
        return false;
    }
}
PHP;
            $expectedSha = hash('sha256', $source);
            File::put($tempDir.'/app/LongLineRules.php', $source);

            $import = Import::factory()->create(['status' => ImportStatus::Processing]);
            app(ImportApplier::class)->apply($import, $tempDir);
            app(ImportedGraphLinker::class)->run($import->id, $tempDir);

            $run = GraphRun::latestPublished($import->id);
            self::assertNotNull($run);
            self::assertSame('completed', $run->candidate_scan_status);

            $cand = GraphReviewCandidate::query()->where('graph_run_id', $run->id)->sole();
            // G7 側の原文上限検証（raw_limit）は緩めずそのまま維持しつつ、DB 保存時は TEXT 上限に丸める
            self::assertFalse($cand->g7_verified);
            self::assertSame('rejected', $cand->g7_outcome);
            self::assertSame('raw_limit', $cand->g7_classification);
            self::assertSame($expectedSha, $cand->content_sha256);
            self::assertLessThanOrEqual(ImportApplier::MAX_TEXT_BYTES, strlen($cand->snippet));
            self::assertTrue(mb_check_encoding($cand->snippet, 'UTF-8'));
            self::assertGreaterThan(60000, strlen($cand->snippet));
        } finally {
            File::deleteDirectory($tempDir);
        }
    }

    public function test_saving_2700_candidates_uses_chunked_transaction_and_rolls_back_on_failure(): void
    {
        $tempDir = sys_get_temp_dir().'/emisys-pr218-2700-'.uniqid();
        File::ensureDirectoryExists($tempDir.'/app');

        try {
            $source = <<<'PHP'
<?php
namespace Sample\Bulk;

final class BulkRules
{
    public const LIMIT = 10;

    public function check(int $v): bool
    {
        return $v > self::LIMIT;
    }
}
PHP;
            File::put($tempDir.'/app/BulkRules.php', $source);

            $import = Import::factory()->create(['status' => ImportStatus::Processing]);
            app(ImportApplier::class)->apply($import, $tempDir);
            app(ImportedGraphLinker::class)->run($import->id, $tempDir);

            $run = GraphRun::latestPublished($import->id);
            self::assertNotNull($run);
            $node = $run->nodes()->firstOrFail();

            // 別 run を用意し、saveCandidates() の 2,700 件保存と途中失敗ロールバックを検証する
            $bulkRun = GraphRun::query()->create([
                'import_id' => $import->id,
                'status' => 'succeeded',
                'extractor_version' => 'g1-import-1',
                'coverage_status' => 'complete_for_declared_scope',
                'coverage_detail' => $run->coverage_detail,
                'candidate_scan_status' => 'not_analyzed',
            ]);
            $bulkNode = $bulkRun->nodes()->create([
                'node_key' => hash('sha256', 'bulk-node'),
                'type' => 'CLASS',
                'name' => 'Sample\\Bulk\\BulkRules',
                'path' => 'app/BulkRules.php',
                'start_line' => 1,
                'end_line' => 12,
            ]);

            $linker = app(ImportedGraphLinker::class);
            $method = new ReflectionMethod($linker, 'saveCandidates');

            $makeRows = static function (int $count, string $nodeKey, bool $withDuplicateLast = false): array {
                $rows = [];
                $longLine = str_repeat('a', 100);
                for ($i = 0; $i < $count; $i++) {
                    $offset = $withDuplicateLast && $i === $count - 1 ? 0 : $i * 10;
                    $rows[] = [
                        'node_key' => $nodeKey,
                        'file_path' => 'app/BulkRules.php',
                        'start_line' => 1,
                        'end_line' => 1,
                        'start_offset' => $offset,
                        'end_offset' => $offset + 5,
                        'constant_name' => 'LIMIT',
                        'match_kind' => 'direct',
                        'origin_kind' => 'class_const',
                        'origin_symbol' => 'LIMIT',
                        'origin_value' => '10',
                        'origin_status' => 'unresolved',
                        'origin_location' => null,
                        'origin_content_sha256' => null,
                        'via_variable' => null,
                        'via_location' => null,
                        'comparison_expression' => '$v > self::LIMIT',
                        'evidence_status' => 'insufficient',
                        'uncertainty_reason' => null,
                        'structural_features_json' => [],
                        'unresolved_relations_json' => [],
                        'canonical_form' => null,
                        'operator' => '>',
                        'side' => 'right',
                        'enclosing_scope' => null,
                        'snippet' => $longLine,
                        'content_sha256' => hash('sha256', 'bulk'),
                        'g7_verified' => true,
                        'g7_outcome' => 'candidate',
                        'g7_classification' => 'candidate',
                        'g7_request_binding' => hash('sha256', 'binding'),
                        'overlaps_kari_code' => null,
                        'overlap_reason' => null,
                        'counts_as_new' => true,
                    ];
                }

                return $rows;
            };

            // 1. 2,700 件がチャンク分割保存され、全件保存＆status=completed になること
            $method->invoke($linker, $bulkRun, $makeRows(2700, $bulkNode->node_key), [$bulkNode->node_key => $bulkNode->id], 'completed');
            self::assertSame(2700, GraphReviewCandidate::query()->where('graph_run_id', $bulkRun->id)->count());
            self::assertSame('completed', $bulkRun->refresh()->candidate_scan_status);

            // 2. 最終チャンクで一意制約違反が発生した場合、先行チャンクも含めて全ロールバックされ not_analyzed のままになること
            $failRun = GraphRun::query()->create([
                'import_id' => $import->id,
                'status' => 'succeeded',
                'extractor_version' => 'g1-import-1',
                'coverage_status' => 'complete_for_declared_scope',
                'coverage_detail' => $run->coverage_detail,
                'candidate_scan_status' => 'not_analyzed',
            ]);
            $failNode = $failRun->nodes()->create([
                'node_key' => hash('sha256', 'fail-node'),
                'type' => 'CLASS',
                'name' => 'Sample\\Bulk\\BulkRules',
                'path' => 'app/BulkRules.php',
                'start_line' => 1,
                'end_line' => 12,
            ]);

            $failed = false;
            try {
                $method->invoke($linker, $failRun, $makeRows(2700, $failNode->node_key, withDuplicateLast: true), [$failNode->node_key => $failNode->id], 'completed');
            } catch (QueryException) {
                $failed = true;
            }
            self::assertTrue($failed, 'Expected QueryException on duplicate span in final chunk.');
            self::assertSame(0, GraphReviewCandidate::query()->where('graph_run_id', $failRun->id)->count());
            self::assertSame('not_analyzed', $failRun->refresh()->candidate_scan_status);
        } finally {
            File::deleteDirectory($tempDir);
        }
    }
}
