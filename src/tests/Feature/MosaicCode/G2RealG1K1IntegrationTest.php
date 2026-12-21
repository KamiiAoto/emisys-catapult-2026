<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Graph\Extractor\DirectorySourceLoader;
use App\MosaicCode\Graph\Extractor\ExtractionLimits;
use App\MosaicCode\Graph\Extractor\PhpGraphExtractionResult;
use App\MosaicCode\Graph\Extractor\PhpProjectGraphExtractor;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\Matching\G1GraphKariMatcher;
use App\MosaicCode\Graph\PathIdentityStatus;
use App\MosaicCode\Graph\SnapshotId;
use App\Services\MarkerScanner;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Real G1 extractor (PR #110) + real K1 MarkerScanner integration tests for G2.
 *
 * Kept strictly separate from G2ReferenceFixed35Test so handcrafted reference-graph passes
 * are never conflated with real extractor integration passes.
 */
final class G2RealG1K1IntegrationTest extends TestCase
{
    private string $tempRoot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempRoot = sys_get_temp_dir().'/g2-real-test-'.bin2hex(random_bytes(6));
        mkdir($this->tempRoot.'/app', 0700, true);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempRoot);
        parent::tearDown();
    }

    public function test_c4_marked_real_g1_graph_and_live_k1_match_positions_nodes_and_classifications(): void
    {
        $srcBase = dirname(__DIR__, 3);
        $relDir = 'samples/reservation-app/marked';
        $fullDir = $srcBase.'/'.$relDir;

        // Live K1 scan MUST agree with expected/marked.json on C4 marked.
        $liveK1 = (new MarkerScanner)->scan($fullDir);
        $expectedJson = file_get_contents($srcBase.'/samples/reservation-app/expected/marked.json');
        self::assertIsString($expectedJson);
        /** @var array<string, mixed> $expectedK1 */
        $expectedK1 = json_decode($expectedJson, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($expectedK1, $liveK1);

        $snapshot = new SnapshotId(
            projectId: 'sample-reservation-app',
            importId: 'imp-c4-marked',
            runId: 'run-g1-c4-marked',
            revision: 'c4:marked',
            rootPath: $relDir,
        );

        foreach ([false, true] as $sampleMode) {
            [$extraction, $sourceBytes] = $this->extractDirectory($srcBase, $relDir, $snapshot, sample: $sampleMode);

            $matcher = new G1GraphKariMatcher($extraction, $snapshot, $sourceBytes);
            $report = $matcher->matchAll($liveK1, $snapshot, $extraction->manifestSha256);

            // Version assurance MUST stay honest: declared match is true, external authenticity is false,
            // and undecided manifest_sha256 contract remains null.
            self::assertTrue($report->sameVersionDeclaredMatch);
            self::assertFalse($report->sameVersionAuthenticityVerified);
            self::assertSame('undecided', $report->manifestContractStatus);
            self::assertNull($report->manifestSha256);
            self::assertSame($extraction->manifestSha256, $report->graphAnalysisManifestSha256);
            self::assertContains('g1_manifest_authenticity_unverified', $report->authenticityCaveats);
            self::assertContains('k1_output_has_no_embedded_snapshot', $report->authenticityCaveats);
            self::assertContains('formal_manifest_contract_undecided', $report->authenticityCaveats);

            self::assertSame([
                'total_locations' => 10,
                'linked_direct' => 3,
                'linked_enclosing_fallback' => 4,
                'ambiguous' => 0,
                'out_of_scope' => 3,
                'unmatched' => 0,
                'stale' => 0,
            ], $report->summary);

            $expectedRows = [
                0 => ['Q-004', 'app/CancellationPolicy.php', 15, 'linked', 'direct', ['method:Sample\\ReservationApp\\CancellationPolicy::canCancel'], 'method', 'same_snapshot_containment', null],
                1 => ['Q-005', 'app/CancellationPolicy.php', 27, 'linked', 'direct', ['method:Sample\\ReservationApp\\CancellationPolicy::fee'], 'method', 'same_snapshot_containment', null],
                2 => ['Q-006', 'app/PriceCalculator.php', 13, 'linked', 'direct', ['method:Sample\\ReservationApp\\PriceCalculator::price'], 'method', 'same_snapshot_containment', null],
                3 => ['Q-001', 'app/ReservationRules.php', 13, 'linked', 'enclosing_fallback', ['class:Sample\\ReservationApp\\ReservationRules'], 'class', 'enclosing_class_fallback', null],
                4 => ['Q-002', 'app/ReservationRules.php', 16, 'linked', 'enclosing_fallback', ['class:Sample\\ReservationApp\\ReservationRules'], 'class', 'enclosing_class_fallback', null],
                5 => ['Q-003', 'app/ReservationRules.php', 21, 'linked', 'enclosing_fallback', ['class:Sample\\ReservationApp\\ReservationRules'], 'class', 'enclosing_class_fallback', null],
                6 => ['Q-007', 'app/ReservationRules.php', 24, 'linked', 'enclosing_fallback', ['class:Sample\\ReservationApp\\ReservationRules'], 'class', 'enclosing_class_fallback', null],
                7 => ['Q-008', 'database/schema.sql', 13, 'out_of_scope', null, [], null, 'declared_scope_exclusion', 'unsupported_language'],
                8 => ['Q-009', 'public/reserve.js', 7, 'out_of_scope', null, [], null, 'declared_scope_exclusion', 'unsupported_language'],
                9 => ['Q-010', 'resources/views/complete.blade.php', 6, 'out_of_scope', null, [], null, 'declared_scope_exclusion', 'unsupported_language'],
            ];

            foreach ($expectedRows as $idx => $exp) {
                $row = $report->results[$idx];
                self::assertSame($idx, $row['input_index']);
                self::assertSame('imp-c4-marked', $row['import_id']);
                self::assertSame($exp[0], $row['code']);
                self::assertSame($exp[1], $row['file']);
                self::assertSame($exp[2], $row['target_line']);
                self::assertSame($exp[3], $row['status']);
                self::assertSame($exp[4], $row['match_level']);
                self::assertSame($exp[5], $row['node_ids']);
                self::assertSame($exp[6], $row['precision']);
                self::assertSame($exp[7], $row['basis']);
                self::assertSame($exp[8], $row['reason']);
            }

            // Verify G1 node metadata projection for matched nodes.
            self::assertSame(
                [
                    'id' => 'class:Sample\\ReservationApp\\ReservationRules',
                    'type' => 'CLASS',
                    'name' => 'Sample\\ReservationApp\\ReservationRules',
                    'path' => 'app/ReservationRules.php',
                    'start_line' => 10,
                    'end_line' => 56,
                ],
                $report->matchedNodes['class:Sample\\ReservationApp\\ReservationRules'],
            );
            self::assertSame(
                [
                    'id' => 'method:Sample\\ReservationApp\\CancellationPolicy::canCancel',
                    'type' => 'METHOD',
                    'name' => 'Sample\\ReservationApp\\CancellationPolicy::canCancel',
                    'path' => 'app/CancellationPolicy.php',
                    'start_line' => 12,
                    'end_line' => 18,
                ],
                $report->matchedNodes['method:Sample\\ReservationApp\\CancellationPolicy::canCancel'],
            );
        }
    }

    public function test_c4_cross_version_matching_never_adopts_different_version_results(): void
    {
        $srcBase = dirname(__DIR__, 3);
        $markedK1 = (new MarkerScanner)->scan($srcBase.'/samples/reservation-app/marked');
        $markedSnapshot = new SnapshotId(
            'sample-reservation-app',
            'imp-c4-marked',
            'run-marked',
            'c4:marked',
            'samples/reservation-app/marked',
        );
        [$markedExtraction] = $this->extractDirectory($srcBase, 'samples/reservation-app/marked', $markedSnapshot, sample: true);

        foreach (['unmarked', 'fixed', 'refactored'] as $otherVariant) {
            $relDir = 'samples/reservation-app/'.$otherVariant;
            $otherSnapshot = new SnapshotId(
                'sample-reservation-app',
                'imp-c4-'.$otherVariant,
                'run-'.$otherVariant,
                'c4:'.$otherVariant,
                $relDir,
            );
            [$otherExtraction, $otherBytes] = $this->extractDirectory($srcBase, $relDir, $otherSnapshot, sample: true);
            $matcher = new G1GraphKariMatcher($otherExtraction, $otherSnapshot, $otherBytes);

            $report = $matcher->matchAll($markedK1, $markedSnapshot, $markedExtraction->manifestSha256);

            self::assertFalse($report->sameVersionDeclaredMatch);
            self::assertFalse($report->sameVersionAuthenticityVerified);
            self::assertSame(10, $report->summary['stale']);
            self::assertSame(0, $report->summary['linked_direct']);
            self::assertSame(0, $report->summary['linked_enclosing_fallback']);
            self::assertSame([], $report->matchedNodes);
            foreach ($report->results as $row) {
                self::assertSame('stale', $row['status']);
                self::assertSame([], $row['node_ids']);
                self::assertSame('snapshot_mismatch', $row['reason']);
            }
        }
    }

    public function test_c4_unmarked_marker_present_false_and_refactored_rename_rejection(): void
    {
        $srcBase = dirname(__DIR__, 3);

        // G0-T14: unmarked/app/ReservationRules.php line 12 has SLOT_MINUTES = 30 with marker_present = false.
        $unmarkedRel = 'samples/reservation-app/unmarked';
        $unmarkedSnapshot = new SnapshotId('sample-reservation-app', 'imp-unmarked', 'run-u', 'c4:unmarked', $unmarkedRel);
        [$unmarkedExtraction, $unmarkedBytes] = $this->extractDirectory($srcBase, $unmarkedRel, $unmarkedSnapshot, sample: true);
        $unmarkedMatcher = new G1GraphKariMatcher($unmarkedExtraction, $unmarkedSnapshot, $unmarkedBytes);

        $snippet = 'public const SLOT_MINUTES = 30;';
        $unmarkedReport = $unmarkedMatcher->matchAll(
            [
                'markers' => [[
                    'code' => 'Q-001',
                    'file' => 'app/ReservationRules.php',
                    'line' => 12,
                    'snippet' => $snippet,
                    'snippet_hash' => hash('sha256', $snippet),
                    'marker_present' => false,
                ]],
                'warnings' => [],
            ],
            $unmarkedSnapshot,
            $unmarkedExtraction->manifestSha256,
        );

        self::assertSame('linked', $unmarkedReport->results[0]['status']);
        self::assertSame('enclosing_fallback', $unmarkedReport->results[0]['match_level']);
        self::assertSame(['class:Sample\\ReservationApp\\ReservationRules'], $unmarkedReport->results[0]['node_ids']);
        self::assertFalse($unmarkedReport->sameVersionAuthenticityVerified);

        // G0-T08: refactored renames SLOT_MINUTES -> SLOT_LENGTH_MINUTES on line 14.
        // Even if someone supplies the old snippet under refactored's snapshot, snippet verification rejects it.
        $refactoredRel = 'samples/reservation-app/refactored';
        $refactoredSnapshot = new SnapshotId('sample-reservation-app', 'imp-refactored', 'run-r', 'c4:refactored', $refactoredRel);
        [$refactoredExtraction, $refactoredBytes] = $this->extractDirectory($srcBase, $refactoredRel, $refactoredSnapshot, sample: true);
        $refactoredMatcher = new G1GraphKariMatcher($refactoredExtraction, $refactoredSnapshot, $refactoredBytes);

        $refactoredReport = $refactoredMatcher->matchAll(
            [
                'markers' => [[
                    'code' => 'Q-001',
                    'file' => 'app/ReservationRules.php',
                    'line' => 14,
                    'snippet' => $snippet,
                    'snippet_hash' => hash('sha256', $snippet),
                    'marker_present' => false,
                ]],
                'warnings' => [],
            ],
            $refactoredSnapshot,
            $refactoredExtraction->manifestSha256,
        );

        self::assertSame('unmatched', $refactoredReport->results[0]['status']);
        self::assertSame('snippet_hash_mismatch', $refactoredReport->results[0]['reason']);
        self::assertSame([], $refactoredReport->results[0]['node_ids']);
    }

    public function test_real_g1_and_k1_direct_function_file_fallback_duplicate_code_and_warnings(): void
    {
        file_put_contents($this->tempRoot.'/app/Functions.php', <<<'PHP'
<?php

declare(strict_types=1);

// KARI(Q-001): top-level constant outside class or function
const TOP_LEVEL_TAX = 10;

function computeFee(int $amount): int
{
    // KARI(Q-001): duplicate landmark code in a separate function location
    return $amount + TOP_LEVEL_TAX;
}

// KARI(Q-002): trailing marker with no following code line produces warning only
PHP);

        $k1 = (new MarkerScanner)->scan($this->tempRoot);
        self::assertCount(2, $k1['markers']);
        self::assertCount(2, $k1['warnings']); // duplicate_code + no_snippet

        $snapshot = new SnapshotId('proj-synth', 'imp-1', 'run-1', 'rev-1', '.');
        [$extraction, $bytes] = $this->extractDirectory($this->tempRoot, '.', $snapshot, sample: true);
        $matcher = new G1GraphKariMatcher($extraction, $snapshot, $bytes);

        $report = $matcher->matchAll($k1, $snapshot, $extraction->manifestSha256);

        // Warnings never invent locations; both Q-001 locations are preserved independently.
        self::assertCount(2, $report->results);

        self::assertSame(0, $report->results[0]['input_index']);
        self::assertSame('Q-001', $report->results[0]['code']);
        self::assertSame(6, $report->results[0]['target_line']);
        self::assertSame('linked', $report->results[0]['status']);
        self::assertSame('enclosing_fallback', $report->results[0]['match_level']);
        self::assertSame('file', $report->results[0]['precision']);
        self::assertSame(['file:app/Functions.php'], $report->results[0]['node_ids']);

        self::assertSame(1, $report->results[1]['input_index']);
        self::assertSame('Q-001', $report->results[1]['code']);
        self::assertSame(11, $report->results[1]['target_line']);
        self::assertSame('linked', $report->results[1]['status']);
        self::assertSame('direct', $report->results[1]['match_level']);
        self::assertSame('function', $report->results[1]['precision']);
        self::assertSame(['function:computeFee'], $report->results[1]['node_ids']);
    }

    public function test_real_g1_and_k1_ambiguous_same_rank_preserves_sorted_candidate_set(): void
    {
        file_put_contents($this->tempRoot.'/app/SameLine.php', <<<'PHP'
<?php

// KARI(Q-011): two functions declared on the same target code line
function zebra(): int { return 1; } function alpha(): int { return 2; }
PHP);

        $k1 = (new MarkerScanner)->scan($this->tempRoot);
        self::assertCount(1, $k1['markers']);

        $snapshot = new SnapshotId('proj-amb', 'imp-1', 'run-1', 'rev-1', '.');
        [$extraction, $bytes] = $this->extractDirectory($this->tempRoot, '.', $snapshot, sample: true);
        $matcher = new G1GraphKariMatcher($extraction, $snapshot, $bytes);

        $report = $matcher->matchAll($k1, $snapshot, $extraction->manifestSha256);

        self::assertCount(1, $report->results);
        $row = $report->results[0];
        self::assertSame('ambiguous', $row['status']);
        self::assertSame('direct', $row['match_level']);
        self::assertSame('function', $row['precision']);
        self::assertSame('same_rank_containment', $row['basis']);
        self::assertSame('multiple_containing_nodes', $row['reason']);
        self::assertSame(['function:alpha', 'function:zebra'], $row['node_ids']);
        self::assertSame(1, $report->summary['ambiguous']);
        self::assertArrayHasKey('function:alpha', $report->matchedNodes);
        self::assertArrayHasKey('function:zebra', $report->matchedNodes);
    }

    public function test_real_g1_and_k1_excluded_path_parse_failed_and_mid_file_truncation(): void
    {
        file_put_contents($this->tempRoot.'/outside.php', <<<'PHP'
<?php
// KARI(Q-020): outside app/*.php in sample mode
$outside = 1;
PHP);
        file_put_contents($this->tempRoot.'/app/Broken.php', <<<'PHP'
<?php
// KARI(Q-021): syntax error file
class {
PHP);
        file_put_contents($this->tempRoot.'/app/Good.php', <<<'PHP'
<?php
class Good
{
    public function run(): int
    {
        // KARI(Q-022): valid method
        return 42;
    }
}
PHP);

        $k1 = (new MarkerScanner)->scan($this->tempRoot);
        self::assertCount(3, $k1['markers']);

        $snapshot = new SnapshotId('proj-scope', 'imp-1', 'run-1', 'rev-1', '.');
        [$extraction, $bytes] = $this->extractDirectory($this->tempRoot, '.', $snapshot, sample: true);
        $matcher = new G1GraphKariMatcher($extraction, $snapshot, $bytes);
        $report = $matcher->matchAll($k1, $snapshot, $extraction->manifestSha256);

        $byCode = [];
        foreach ($report->results as $row) {
            $byCode[$row['code']] = $row;
        }

        self::assertSame('unmatched', $byCode['Q-021']['status']);
        self::assertSame('parse_failed', $byCode['Q-021']['reason']);

        self::assertSame('linked', $byCode['Q-022']['status']);
        self::assertSame('direct', $byCode['Q-022']['match_level']);
        self::assertSame(['method:Good::run'], $byCode['Q-022']['node_ids']);

        self::assertSame('out_of_scope', $byCode['Q-020']['status']);
        self::assertSame('excluded_path', $byCode['Q-020']['reason']);

        // Mid-file truncation (maxNodes: 2 keeps FILE + CLASS but drops METHOD Good::run):
        // MUST NOT falsely fall back to CLASS Good; must classify as unmatched/source_or_scope_unverified.
        [$truncExtraction, $truncBytes] = $this->extractDirectory(
            $this->tempRoot,
            '.',
            $snapshot,
            sample: true,
            limits: new ExtractionLimits(maxNodes: 2),
        );
        self::assertTrue($truncExtraction->truncated);

        $truncMatcher = new G1GraphKariMatcher($truncExtraction, $snapshot, $truncBytes);
        $truncReport = $truncMatcher->matchAll($k1, $snapshot, $truncExtraction->manifestSha256);
        $truncByCode = [];
        foreach ($truncReport->results as $row) {
            $truncByCode[$row['code']] = $row;
        }
        self::assertSame('unmatched', $truncByCode['Q-022']['status']);
        self::assertSame('source_or_scope_unverified', $truncByCode['Q-022']['reason']);
    }

    public function test_f01_invalid_utf8_php_source_does_not_abort_healthy_file_matching(): void
    {
        file_put_contents($this->tempRoot.'/app/Good.php', <<<'PHP'
<?php
class Good
{
    public function run(): int
    {
        // KARI(Q-040): healthy marker
        return 42;
    }
}
PHP);
        file_put_contents($this->tempRoot.'/app/InvalidEncoding.php', "<?php\n// invalid byte: \xFF\n");

        $k1 = (new MarkerScanner)->scan($this->tempRoot);
        self::assertCount(1, $k1['markers']);

        $snapshot = new SnapshotId('proj-f01', 'imp-1', 'run-1', 'rev-1', '.');
        [$extraction, $bytes] = $this->extractDirectory($this->tempRoot, '.', $snapshot, sample: false);
        $matcher = new G1GraphKariMatcher($extraction, $snapshot, $bytes);
        $report = $matcher->matchAll($k1, $snapshot, $extraction->manifestSha256);

        self::assertSame('linked', $report->results[0]['status']);
        self::assertSame('direct', $report->results[0]['match_level']);
        self::assertSame(['method:Good::run'], $report->results[0]['node_ids']);
    }

    public function test_f02_invalid_utf8_filename_does_not_abort_healthy_file_matching(): void
    {
        file_put_contents($this->tempRoot.'/app/Good.php', <<<'PHP'
<?php
class Good
{
    public function run(): int
    {
        // KARI(Q-041): healthy marker
        return 42;
    }
}
PHP);
        file_put_contents($this->tempRoot.'/app/'.chr(0xFF).'.txt', 'unsupported file');

        $k1 = (new MarkerScanner)->scan($this->tempRoot);
        self::assertCount(1, $k1['markers']);

        $snapshot = new SnapshotId('proj-f02', 'imp-1', 'run-1', 'rev-1', '.');
        [$extraction, $bytes] = $this->extractDirectory($this->tempRoot, '.', $snapshot, sample: false);
        $matcher = new G1GraphKariMatcher($extraction, $snapshot, $bytes);
        $report = $matcher->matchAll($k1, $snapshot, $extraction->manifestSha256);

        self::assertSame('linked', $report->results[0]['status']);
        self::assertSame('direct', $report->results[0]['match_level']);
        self::assertSame(['method:Good::run'], $report->results[0]['node_ids']);
    }

    public function test_f03_bom_only_php_file_does_not_abort_healthy_file_matching(): void
    {
        file_put_contents($this->tempRoot.'/app/Good.php', <<<'PHP'
<?php
class Good
{
    public function run(): int
    {
        // KARI(Q-042): healthy marker
        return 42;
    }
}
PHP);
        file_put_contents($this->tempRoot.'/app/BomOnly.php', "\xEF\xBB\xBF");

        $k1 = (new MarkerScanner)->scan($this->tempRoot);
        self::assertCount(1, $k1['markers']);

        $snapshot = new SnapshotId('proj-f03', 'imp-1', 'run-1', 'rev-1', '.');
        [$extraction, $bytes] = $this->extractDirectory($this->tempRoot, '.', $snapshot, sample: false);
        $matcher = new G1GraphKariMatcher($extraction, $snapshot, $bytes);
        $report = $matcher->matchAll($k1, $snapshot, $extraction->manifestSha256);

        self::assertSame('linked', $report->results[0]['status']);
        self::assertSame('direct', $report->results[0]['match_level']);
        self::assertSame(['method:Good::run'], $report->results[0]['node_ids']);
    }

    public function test_f04_cr_only_newlines_never_link_to_an_unrelated_function(): void
    {
        $crSource = "<?php\n"
            .'$text = "before'."\r\r".'after";'."\n\n"
            ."function first(): int {\n"
            ."    return 1;\n"
            ."}\n"
            ."// KARI(Q-043): top-level constant\n"
            ."const TAX_RATE = 10;\n";
        file_put_contents($this->tempRoot.'/app/Shift.php', $crSource);

        $crlfSource = <<<'PHP'
<?php
class CrLf
{
    public function run(): int
    {
        // KARI(Q-044): CRLF control
        return 42;
    }
}
PHP;
        file_put_contents($this->tempRoot.'/app/CrLf.php', str_replace("\n", "\r\n", $crlfSource));

        $k1 = (new MarkerScanner)->scan($this->tempRoot);
        self::assertCount(2, $k1['markers']);
        $markerLines = array_column($k1['markers'], 'line', 'code');
        self::assertSame(8, $markerLines['Q-043']);
        self::assertSame(7, $markerLines['Q-044']);

        $snapshot = new SnapshotId('proj-f04', 'imp-1', 'run-1', 'rev-1', '.');
        [$extraction, $bytes] = $this->extractDirectory($this->tempRoot, '.', $snapshot, sample: false);
        $matcher = new G1GraphKariMatcher($extraction, $snapshot, $bytes);
        $report = $matcher->matchAll($k1, $snapshot, $extraction->manifestSha256);
        $byCode = [];
        foreach ($report->results as $row) {
            $byCode[$row['code']] = $row;
        }

        self::assertSame('unmatched', $byCode['Q-043']['status']);
        self::assertSame('source_or_scope_unverified', $byCode['Q-043']['reason']);
        self::assertSame([], $byCode['Q-043']['node_ids']);
        self::assertSame('linked', $byCode['Q-044']['status']);
        self::assertSame('direct', $byCode['Q-044']['match_level']);
        self::assertSame(['method:CrLf::run'], $byCode['Q-044']['node_ids']);
    }

    public function test_version_authenticity_boundaries_and_tampered_inputs_fail_closed(): void
    {
        file_put_contents($this->tempRoot.'/app/Auth.php', <<<'PHP'
<?php
class Auth
{
    public function check(): bool
    {
        // KARI(Q-030): auth check
        return true;
    }
}
PHP);

        $k1 = (new MarkerScanner)->scan($this->tempRoot);
        $snapshot = new SnapshotId('proj-auth', 'imp-1', 'run-g1', 'rev-1', '.');
        [$extraction, $bytes] = $this->extractDirectory($this->tempRoot, '.', $snapshot, sample: true);
        $matcher = new G1GraphKariMatcher($extraction, $snapshot, $bytes);

        // 1. Missing markerAnalysisManifestSha256 (null) MUST NOT link; fails closed as stale.
        $missingDigest = $matcher->matchAll($k1, $snapshot, null);
        self::assertFalse($missingDigest->sameVersionDeclaredMatch);
        self::assertFalse($missingDigest->sameVersionAuthenticityVerified);
        self::assertSame('stale', $missingDigest->results[0]['status']);
        self::assertSame('manifest_digest_unverified', $missingDigest->results[0]['reason']);
        self::assertContains('marker_analysis_manifest_digest_missing', $missingDigest->authenticityCaveats);

        // 2. Different rootPath MUST return stale.
        $otherRoot = new SnapshotId('proj-auth', 'imp-1', 'run-g1', 'rev-1', 'subdir');
        $rootMismatch = $matcher->matchAll($k1, $otherRoot, $extraction->manifestSha256);
        self::assertFalse($rootMismatch->sameVersionDeclaredMatch);
        self::assertSame('stale', $rootMismatch->results[0]['status']);
        self::assertSame('snapshot_mismatch', $rootMismatch->results[0]['reason']);

        // 3. Different runId on the same source version (project/import/revision/rootPath/manifest) links,
        //    still with sameVersionAuthenticityVerified === false.
        $k1RunSnapshot = new SnapshotId('proj-auth', 'imp-1', 'run-k1', 'rev-1', '.');
        $sameImport = $matcher->matchAll($k1, $k1RunSnapshot, $extraction->manifestSha256);
        self::assertTrue($sameImport->sameVersionDeclaredMatch);
        self::assertFalse($sameImport->sameVersionAuthenticityVerified);
        self::assertSame('linked', $sameImport->results[0]['status']);

        // 4. Malformed digest throws InvalidArgumentException('snapshot_shape').
        try {
            $matcher->matchAll($k1, $snapshot, 'not-a-sha256');
            self::fail('Expected InvalidArgumentException for malformed digest.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('snapshot_shape', $e->getMessage());
        }

        // 5. Tampered source snapshot throws source_snapshot_mismatch.
        try {
            new G1GraphKariMatcher($extraction, new SnapshotId('proj-auth', 'imp-2', 'run-g1', 'rev-1', '.'), $bytes);
            self::fail('Expected InvalidArgumentException for source_snapshot_mismatch.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('source_snapshot_mismatch', $e->getMessage());
        }

        // 6. Tampered source bytes throw source_digest_mismatch.
        try {
            new G1GraphKariMatcher($extraction, $snapshot, array_replace($bytes, ['app/Auth.php' => '<?php // tampered']));
            self::fail('Expected InvalidArgumentException for source_digest_mismatch.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('source_digest_mismatch', $e->getMessage());
        }

        // 7. Tampered G1 GraphResult (bypassing verificationReport binding) throws verification_subject_mismatch.
        $tamperedExtraction = new PhpGraphExtractionResult(
            snapshot: $extraction->snapshot,
            manifestSha256: $extraction->manifestSha256,
            graph: new GraphResult($extraction->snapshot, [], []),
            manifest: $extraction->manifest,
            coverageReport: $extraction->coverageReport,
            verificationReport: $extraction->verificationReport,
            nodeMetadataById: [],
            unresolvedReferences: [],
            diagnostics: [],
            truncated: false,
        );
        try {
            new G1GraphKariMatcher($tamperedExtraction, $snapshot, $bytes);
            self::fail('Expected InvalidArgumentException for tampered G1 graph.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('verification_subject_mismatch', $e->getMessage());
        }
    }

    /**
     * @return array{0: PhpGraphExtractionResult, 1: array<string, string>}
     */
    private function extractDirectory(
        string $baseRoot,
        string $relativePath,
        SnapshotId $snapshot,
        bool $sample,
        ExtractionLimits $limits = new ExtractionLimits,
    ): array {
        $loader = new DirectorySourceLoader;
        $loaded = $loader->load($baseRoot, $relativePath, $limits, sample: $sample);
        $extractor = new PhpProjectGraphExtractor;

        $extraction = $extractor->extractFromSources(
            snapshot: $snapshot,
            rawFilesByRelativePath: $loaded['files'],
            limits: $limits,
            initialTruncated: $loaded['truncated'],
            initialDiagnostics: $loaded['diagnostics'],
            pathIdentityStatus: $loaded['unique'] ? PathIdentityStatus::ResolvedUnique : PathIdentityStatus::LogicalFixtureOnly,
            rejectedEntries: $loaded['rejectedEntries'],
            enumerationFailed: $loaded['enumerationFailed'],
            sample: $sample,
        );

        return [$extraction, $loaded['files']];
    }
}
