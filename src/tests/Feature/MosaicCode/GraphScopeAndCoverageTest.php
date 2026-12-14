<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\CoverageClaim;
use App\MosaicCode\Graph\CoverageReport;
use App\MosaicCode\Graph\CoverageVerdict;
use App\MosaicCode\Graph\ExpectedGraphFixture;
use App\MosaicCode\Graph\ExpectedRelation;
use App\MosaicCode\Graph\ExpectedStructure;
use App\MosaicCode\Graph\FileAnalysisStatus;
use App\MosaicCode\Graph\FileCoverageRecord;
use App\MosaicCode\Graph\FixtureComparisonResult;
use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\GraphScopeValidator;
use App\MosaicCode\Graph\GraphVerificationReport;
use App\MosaicCode\Graph\ManifestFileEntry;
use App\MosaicCode\Graph\PathIdentityStatus;
use App\MosaicCode\Graph\RelationCoverageRecord;
use App\MosaicCode\Graph\RelationCoverageStatus;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\SourceRange;
use App\MosaicCode\Graph\StructureNode;
use App\MosaicCode\Graph\StructureRef;
use App\MosaicCode\Graph\StructureType;
use App\MosaicCode\Graph\TargetScopeStatus;
use App\MosaicCode\Graph\TypedEdge;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class GraphScopeAndCoverageTest extends TestCase
{
    private const REVISION = '0123456789abcdef0123456789abcdef01234567';

    private const OTHER_REVISION = 'fedcba9876543210fedcba9876543210fedcba98';

    public function test_valid_single_file_graph_at_exact_final_line_passes_level_a_and_b_without_claiming_level_c(): void
    {
        $snapshot = self::snapshot();
        $raw = "<?php\nclass Alpha {\n    public function run(): void {}\n}\n";
        $entry = ManifestFileEntry::fromRawContent($snapshot, 'src/Alpha.php', $raw);
        self::assertSame(4, $entry->lineCount);

        $fileRef = new StructureRef($snapshot, 'file:alpha');
        $classRef = new StructureRef($snapshot, 'class:alpha');
        $methodRef = new StructureRef($snapshot, 'method:alpha:run');

        $graph = new GraphResult(
            $snapshot,
            [
                new StructureNode($fileRef, StructureType::File, null),
                new StructureNode($classRef, StructureType::ClassDefinition, new SourceRange($snapshot, 'src/Alpha.php', 2, 4, $entry->contentSha256)),
                new StructureNode($methodRef, StructureType::Method, new SourceRange($snapshot, 'src/Alpha.php', 3, 3, $entry->contentSha256)),
            ],
            [
                new TypedEdge('contains-class', $fileRef, $classRef, RelationType::Contains, null),
                new TypedEdge('contains-method', $classRef, $methodRef, RelationType::Contains, null),
            ],
        );

        $manifest = new AnalysisTargetManifest(
            $snapshot,
            [$entry],
            [StructureType::File, StructureType::ClassDefinition, StructureType::Method],
            [RelationType::Contains],
        );

        $coverage = new CoverageReport(
            $snapshot,
            CoverageClaim::CompleteForDeclaredScope,
            [new FileCoverageRecord($snapshot, 'src/Alpha.php', $entry->contentSha256, FileAnalysisStatus::Parsed)],
            [new RelationCoverageRecord($snapshot, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope)],
        );

        $report = (new GraphScopeValidator)->validate($graph, $manifest, $coverage);

        self::assertTrue($report->referenceIntegrityPassed);
        self::assertTrue($report->manifestInternallyConsistent);
        self::assertFalse($report->manifestExternallyAuthenticatedClaim);
        self::assertFalse($report->manifestAuthenticityVerified);
        self::assertTrue($report->declaredScopeCoveragePassed);
        self::assertTrue($report->isVerifiedForDeclaredScope());
        self::assertSame(CoverageVerdict::DeclaredScopeCovered, $report->coverageVerdict);
        self::assertFalse($report->realCodeExtractionCompletenessProven);
        self::assertSame([], $report->allViolations);
    }

    public function test_multifile_graph_with_cycles_self_edges_parallel_edges_and_excluded_file_passes(): void
    {
        [$graph, $manifest, $coverage, $fixture] = self::buildSyntheticMultiFileScenario();

        $report = (new GraphScopeValidator)->validate($graph, $manifest, $coverage, $fixture);

        self::assertTrue($report->referenceIntegrityPassed);
        self::assertTrue($report->declaredScopeCoveragePassed);
        self::assertSame(CoverageVerdict::DeclaredScopeCovered, $report->coverageVerdict);
        self::assertSame([], $report->allViolations);
        self::assertNotNull($report->fixtureComparison);
        self::assertTrue($report->fixtureComparison->matched);
        self::assertFalse($report->fixtureComparison->provesRealCodeCompleteness);
        self::assertFalse($report->realCodeExtractionCompletenessProven);
    }

    #[DataProvider('lineCountProvider')]
    public function test_line_counting_handles_empty_lf_crlf_and_trailing_newlines_without_normalizing_raw_hash(
        string $rawBytes,
        int $expectedLines,
    ): void {
        $snapshot = self::snapshot();
        $entry = ManifestFileEntry::fromRawContent($snapshot, 'src/Lines.php', $rawBytes);

        self::assertSame($expectedLines, GraphInput::countLines($rawBytes));
        self::assertSame($expectedLines, $entry->lineCount);
        self::assertSame(hash('sha256', $rawBytes), $entry->contentSha256);
    }

    /**
     * @return array<string, array{0: string, 1: int}>
     */
    public static function lineCountProvider(): array
    {
        return [
            'empty file has zero lines' => ['', 0],
            'single line without trailing newline' => ['<?php', 1],
            'single line with LF' => ["<?php\n", 1],
            'single line with CRLF' => ["<?php\r\n", 1],
            'single bare LF' => ["\n", 1],
            'single bare CRLF' => ["\r\n", 1],
            'two bare LFs' => ["\n\n", 2],
            'two lines LF without trailing newline' => ["a\nb", 2],
            'two lines LF with trailing newline' => ["a\nb\n", 2],
            'two lines CRLF with trailing newline' => ["a\r\nb\r\n", 2],
            'three lines mixed LF and CRLF' => ["a\nb\r\nc\n", 3],
        ];
    }

    public function test_raw_byte_hashing_distinguishes_lf_crlf_and_trailing_newline(): void
    {
        $snapshot = self::snapshot();
        $noEol = ManifestFileEntry::fromRawContent($snapshot, 'src/A.php', '<?php');
        $lf = ManifestFileEntry::fromRawContent($snapshot, 'src/A.php', "<?php\n");
        $crlf = ManifestFileEntry::fromRawContent($snapshot, 'src/A.php', "<?php\r\n");

        self::assertNotSame($noEol->contentSha256, $lf->contentSha256);
        self::assertNotSame($lf->contentSha256, $crlf->contentSha256);
        self::assertNotSame($noEol->contentSha256, $crlf->contentSha256);
    }

    public function test_empty_in_scope_file_allows_null_file_range_and_empty_graph_but_rejects_line_1(): void
    {
        $snapshot = self::snapshot();
        $emptyEntry = ManifestFileEntry::fromRawContent($snapshot, 'src/Empty.php', '');
        self::assertSame(0, $emptyEntry->lineCount);

        $manifest = new AnalysisTargetManifest(
            $snapshot,
            [$emptyEntry],
            [StructureType::File],
            [RelationType::Contains],
        );

        $coverage = new CoverageReport(
            $snapshot,
            CoverageClaim::CompleteForDeclaredScope,
            [new FileCoverageRecord($snapshot, 'src/Empty.php', $emptyEntry->contentSha256, FileAnalysisStatus::Parsed)],
            [new RelationCoverageRecord($snapshot, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope)],
        );

        // Legitimately empty graph (0 nodes, 0 edges) on a parsed empty file.
        $emptyGraph = new GraphResult($snapshot, [], []);
        $emptyReport = (new GraphScopeValidator)->validate($emptyGraph, $manifest, $coverage);
        self::assertTrue($emptyReport->isVerifiedForDeclaredScope());
        self::assertSame(CoverageVerdict::DeclaredScopeCovered, $emptyReport->coverageVerdict);
        self::assertFalse($emptyReport->realCodeExtractionCompletenessProven);

        // File node with null SourceRange is valid for a 0-line file.
        $fileNodeGraph = new GraphResult(
            $snapshot,
            [new StructureNode(new StructureRef($snapshot, 'file:empty'), StructureType::File, null)],
            [],
        );
        $fileNodeReport = (new GraphScopeValidator)->validate($fileNodeGraph, $manifest, $coverage);
        self::assertTrue($fileNodeReport->isVerifiedForDeclaredScope());

        // Claiming line 1..1 on a 0-line empty file must fail with line_range_exceeds_file.
        $badRangeGraph = new GraphResult(
            $snapshot,
            [new StructureNode(new StructureRef($snapshot, 'file:empty'), StructureType::File, new SourceRange($snapshot, 'src/Empty.php', 1, 1))],
            [],
        );
        $badRangeReport = (new GraphScopeValidator)->validate($badRangeGraph, $manifest, $coverage);
        self::assertTrue($badRangeReport->referenceIntegrityPassed);
        self::assertFalse($badRangeReport->declaredScopeCoveragePassed);
        self::assertContains('line_range_exceeds_file', $badRangeReport->violationCodes());
        self::assertContains('unfounded_completeness_claim', $badRangeReport->violationCodes());
    }

    public function test_non_complete_coverage_claims_are_never_upgraded_to_declared_scope_covered(): void
    {
        $snapshot = self::snapshot();
        $entry = ManifestFileEntry::fromRawContent($snapshot, 'src/App.php', "<?php\n");
        $manifest = new AnalysisTargetManifest($snapshot, [$entry], [StructureType::File], [RelationType::Contains]);
        $graph = new GraphResult($snapshot, [], []);
        $validator = new GraphScopeValidator;

        $partialCoverage = new CoverageReport(
            $snapshot,
            CoverageClaim::Partial,
            [new FileCoverageRecord($snapshot, 'src/App.php', $entry->contentSha256, FileAnalysisStatus::Unanalyzed, 'skipped by budget')],
            [new RelationCoverageRecord($snapshot, RelationType::Contains, RelationCoverageStatus::Partial)],
            unresolvedReferenceCount: 2,
            truncated: true,
        );
        $partialReport = $validator->validate($graph, $manifest, $partialCoverage);
        self::assertSame([], $partialReport->allViolations);
        self::assertFalse($partialReport->declaredScopeCoveragePassed);
        self::assertSame(CoverageVerdict::Partial, $partialReport->coverageVerdict);

        $unestablishedCoverage = new CoverageReport(
            $snapshot,
            CoverageClaim::Unestablished,
            [new FileCoverageRecord($snapshot, 'src/App.php', $entry->contentSha256, FileAnalysisStatus::Parsed)],
            [new RelationCoverageRecord($snapshot, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope)],
        );
        $unestablishedReport = $validator->validate($graph, $manifest, $unestablishedCoverage);
        self::assertSame([], $unestablishedReport->allViolations);
        self::assertFalse($unestablishedReport->declaredScopeCoveragePassed);
        self::assertSame(CoverageVerdict::Unestablished, $unestablishedReport->coverageVerdict);

        // Even if a report claims Unestablished, a Failed file forces verdict Failed.
        $failedMaskedAsUnestablished = new CoverageReport(
            $snapshot,
            CoverageClaim::Unestablished,
            [new FileCoverageRecord($snapshot, 'src/App.php', $entry->contentSha256, FileAnalysisStatus::Failed, 'syntax error')],
            [new RelationCoverageRecord($snapshot, RelationType::Contains, RelationCoverageStatus::Unanalyzed)],
        );
        $failedReport = $validator->validate($graph, $manifest, $failedMaskedAsUnestablished);
        self::assertSame([], $failedReport->allViolations);
        self::assertFalse($failedReport->declaredScopeCoveragePassed);
        self::assertSame(CoverageVerdict::Failed, $failedReport->coverageVerdict);
    }

    public function test_external_authenticity_claim_is_distinct_from_manifest_internal_consistency(): void
    {
        $snapshot = self::snapshot();
        $entry = ManifestFileEntry::fromRawContent($snapshot, 'src/App.php', "<?php\n");

        // Internally inconsistent manifest claiming external authentication still fails.
        $badManifest = new AnalysisTargetManifest(
            $snapshot,
            [$entry, $entry],
            [StructureType::File],
            [RelationType::Contains],
            externallyAuthenticated: true,
        );
        $coverage = new CoverageReport(
            $snapshot,
            CoverageClaim::CompleteForDeclaredScope,
            [new FileCoverageRecord($snapshot, 'src/App.php', $entry->contentSha256, FileAnalysisStatus::Parsed)],
            [new RelationCoverageRecord($snapshot, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope)],
        );

        $report = (new GraphScopeValidator)->validate(new GraphResult($snapshot, [], []), $badManifest, $coverage);
        self::assertTrue($report->manifestExternallyAuthenticatedClaim);
        self::assertFalse($report->manifestAuthenticityVerified);
        self::assertFalse($report->manifestInternallyConsistent);
        self::assertContains('duplicate_manifest_path', $report->violationCodes());
        self::assertSame(CoverageVerdict::Failed, $report->coverageVerdict);
    }

    public function test_source_range_validation_rejects_unknown_case_mismatched_trailing_dot_out_of_scope_overflow_and_hash_mismatch(): void
    {
        $snapshot = self::snapshot();
        $inScope = ManifestFileEntry::fromRawContent($snapshot, 'src/Demo.php', "<?php\nfunction f(): void {}\n");
        $excluded = ManifestFileEntry::fromRawContent(
            $snapshot,
            'vendor/Lib.php',
            "<?php\nfunction g(): void {}\n",
            TargetScopeStatus::ExcludedOutOfScope,
            'third-party dependency',
        );

        $manifest = new AnalysisTargetManifest(
            $snapshot,
            [$inScope, $excluded],
            [StructureType::FunctionDefinition],
            [RelationType::Calls],
        );

        $coverage = new CoverageReport(
            $snapshot,
            CoverageClaim::CompleteForDeclaredScope,
            [
                new FileCoverageRecord($snapshot, 'src/Demo.php', $inScope->contentSha256, FileAnalysisStatus::Parsed),
                new FileCoverageRecord($snapshot, 'vendor/Lib.php', $excluded->contentSha256, FileAnalysisStatus::Excluded, 'third-party dependency'),
            ],
            [new RelationCoverageRecord($snapshot, RelationType::Calls, RelationCoverageStatus::CoveredForDeclaredScope)],
        );

        $wrongHash = str_repeat('a', 64);
        $n1 = new StructureRef($snapshot, 'fn-unknown');
        $n2 = new StructureRef($snapshot, 'fn-case');
        $n3 = new StructureRef($snapshot, 'fn-dot');
        $n4 = new StructureRef($snapshot, 'fn-excluded');
        $n5 = new StructureRef($snapshot, 'fn-overflow');
        $n6 = new StructureRef($snapshot, 'fn-badhash');
        $n7 = new StructureRef($snapshot, 'fn-missing-range');

        $graph = new GraphResult(
            $snapshot,
            [
                new StructureNode($n1, StructureType::FunctionDefinition, new SourceRange($snapshot, 'src/NoSuch.php', 1, 1)),
                new StructureNode($n2, StructureType::FunctionDefinition, new SourceRange($snapshot, 'src/demo.php', 1, 1)),
                new StructureNode($n3, StructureType::FunctionDefinition, new SourceRange($snapshot, 'src/Demo.php.', 1, 1)),
                new StructureNode($n4, StructureType::FunctionDefinition, new SourceRange($snapshot, 'vendor/Lib.php', 1, 2)),
                new StructureNode($n5, StructureType::FunctionDefinition, new SourceRange($snapshot, 'src/Demo.php', 1, 3)),
                new StructureNode($n6, StructureType::FunctionDefinition, new SourceRange($snapshot, 'src/Demo.php', 1, 2, $wrongHash)),
                new StructureNode($n7, StructureType::FunctionDefinition, null),
            ],
            [
                new TypedEdge('call-missing-site', $n5, $n6, RelationType::Calls, null),
            ],
        );

        $report = (new GraphScopeValidator)->validate($graph, $manifest, $coverage);
        $codes = $report->violationCodes();

        // Level A passes (internal refs are valid), proving A does not imply B!
        self::assertTrue($report->referenceIntegrityPassed);
        self::assertFalse($report->declaredScopeCoveragePassed);
        self::assertSame(CoverageVerdict::Failed, $report->coverageVerdict);

        // Exact-byte matching rejects case-mismatched and trailing-dot paths as unknown_source_file.
        self::assertSame(3, count(array_keys($codes, 'unknown_source_file', true)));
        self::assertContains('out_of_scope_source_file', $codes);
        self::assertContains('line_range_exceeds_file', $codes);
        self::assertContains('content_hash_mismatch', $codes);
        self::assertContains('missing_required_source_range', $codes);
        self::assertContains('missing_required_edge_site', $codes);
        self::assertContains('unfounded_completeness_claim', $codes);
    }

    public function test_potential_os_path_alias_collisions_and_indeterminate_identity_block_coverage(): void
    {
        $snapshot = self::snapshot();
        $e1 = ManifestFileEntry::fromRawContent($snapshot, 'src/Demo.php', "<?php\n");
        $e2 = ManifestFileEntry::fromRawContent($snapshot, 'src/demo.php', "<?php\n");
        $e3 = ManifestFileEntry::fromRawContent($snapshot, 'src/Demo.php.', "<?php\n");
        $e4 = ManifestFileEntry::fromRawContent($snapshot, 'src/Demo.php ', "<?php\n", TargetScopeStatus::ExcludedOutOfScope, 'alias sample');
        $e5 = ManifestFileEntry::fromRawContent(
            $snapshot,
            'src/Ambiguous.php',
            "<?php\n",
            TargetScopeStatus::InScope,
            null,
            PathIdentityStatus::Indeterminate,
        );

        $manifest = new AnalysisTargetManifest(
            $snapshot,
            [$e1, $e2, $e3, $e4, $e5],
            [StructureType::File],
            [RelationType::Contains],
        );

        $coverage = new CoverageReport(
            $snapshot,
            CoverageClaim::CompleteForDeclaredScope,
            [
                new FileCoverageRecord($snapshot, 'src/Demo.php', $e1->contentSha256, FileAnalysisStatus::Parsed),
                new FileCoverageRecord($snapshot, 'src/demo.php', $e2->contentSha256, FileAnalysisStatus::Parsed),
                new FileCoverageRecord($snapshot, 'src/Demo.php.', $e3->contentSha256, FileAnalysisStatus::Parsed),
                new FileCoverageRecord($snapshot, 'src/Demo.php ', $e4->contentSha256, FileAnalysisStatus::Excluded, 'alias sample'),
                new FileCoverageRecord($snapshot, 'src/Ambiguous.php', $e5->contentSha256, FileAnalysisStatus::Parsed),
            ],
            [new RelationCoverageRecord($snapshot, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope)],
        );

        $report = (new GraphScopeValidator)->validate(new GraphResult($snapshot, [], []), $manifest, $coverage);
        $codes = $report->violationCodes();

        self::assertFalse($report->manifestInternallyConsistent);
        self::assertFalse($report->declaredScopeCoveragePassed);
        self::assertSame(3, count(array_keys($codes, 'potential_os_path_alias_collision', true)));
        self::assertContains('indeterminate_path_identity', $codes);
        self::assertContains('unfounded_completeness_claim', $codes);
    }

    public function test_coverage_contradictions_missing_records_hash_mismatch_and_unparsed_graph_refs_are_rejected(): void
    {
        $snapshot = self::snapshot();
        $f1 = ManifestFileEntry::fromRawContent($snapshot, 'src/One.php', "<?php\nclass One {}\n");
        $f2 = ManifestFileEntry::fromRawContent($snapshot, 'src/Two.php', "<?php\nclass Two {}\n");
        $f3 = ManifestFileEntry::fromRawContent($snapshot, 'src/Three.php', "<?php\nclass Three {}\n");
        $f4 = ManifestFileEntry::fromRawContent($snapshot, 'vendor/Skip.php', "<?php\n", TargetScopeStatus::ExcludedOutOfScope, 'vendor');

        $manifest = new AnalysisTargetManifest(
            $snapshot,
            [$f1, $f2, $f3, $f4],
            [StructureType::ClassDefinition],
            [RelationType::Contains, RelationType::Calls],
        );

        // Node references src/Two.php which failed analysis; graph also uses undeclared File type.
        $c2 = new StructureRef($snapshot, 'class:two');
        $fileNode = new StructureRef($snapshot, 'file:one');
        $graph = new GraphResult(
            $snapshot,
            [
                new StructureNode($c2, StructureType::ClassDefinition, new SourceRange($snapshot, 'src/Two.php', 2, 2)),
                new StructureNode($fileNode, StructureType::File, null),
            ],
            [],
        );

        $wrongHash = str_repeat('b', 64);
        $coverage = new CoverageReport(
            $snapshot,
            CoverageClaim::CompleteForDeclaredScope,
            [
                // f1 improperly excluded
                new FileCoverageRecord($snapshot, 'src/One.php', $f1->contentSha256, FileAnalysisStatus::Excluded, 'wrongly skipped'),
                // f2 failed + wrong content hash
                new FileCoverageRecord($snapshot, 'src/Two.php', $wrongHash, FileAnalysisStatus::Failed, 'parse error'),
                // f3 missing completely!
                // f4 excluded file wrongly marked Parsed
                new FileCoverageRecord($snapshot, 'vendor/Skip.php', $f4->contentSha256, FileAnalysisStatus::Parsed),
                // unknown file in coverage
                new FileCoverageRecord($snapshot, 'src/Ghost.php', $wrongHash, FileAnalysisStatus::Parsed),
            ],
            [
                // Contains claims CoveredForDeclaredScope despite unresolvedReferenceCount > 0
                new RelationCoverageRecord($snapshot, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope, 1, false),
                // Calls is missing!
            ],
            unresolvedReferenceCount: 1,
            truncated: true,
        );

        $report = (new GraphScopeValidator)->validate($graph, $manifest, $coverage);
        $codes = $report->violationCodes();

        self::assertTrue($report->referenceIntegrityPassed);
        self::assertFalse($report->declaredScopeCoveragePassed);
        self::assertSame(CoverageVerdict::Failed, $report->coverageVerdict);
        self::assertContains('undeclared_structure_type', $codes);
        self::assertContains('improper_in_scope_exclusion', $codes);
        self::assertContains('coverage_content_hash_mismatch', $codes);
        self::assertContains('incomplete_file_coverage_for_complete_claim', $codes);
        self::assertContains('missing_file_coverage', $codes);
        self::assertContains('excluded_file_status_mismatch', $codes);
        self::assertContains('unknown_coverage_file', $codes);
        self::assertContains('graph_references_unparsed_file', $codes);
        self::assertContains('contradictory_relation_coverage_claim', $codes);
        self::assertContains('missing_relation_coverage', $codes);
        self::assertContains('unresolved_or_truncated_complete_claim', $codes);
        self::assertContains('unfounded_completeness_claim', $codes);
    }

    public function test_empty_in_scope_manifest_cannot_certify_complete_for_declared_scope(): void
    {
        $snapshot = self::snapshot();
        $excluded = ManifestFileEntry::fromRawContent($snapshot, 'vendor/Lib.php', "<?php\n", TargetScopeStatus::ExcludedOutOfScope, 'vendor');
        $manifest = new AnalysisTargetManifest($snapshot, [$excluded], [StructureType::File], [RelationType::Contains]);
        $coverage = new CoverageReport(
            $snapshot,
            CoverageClaim::CompleteForDeclaredScope,
            [new FileCoverageRecord($snapshot, 'vendor/Lib.php', $excluded->contentSha256, FileAnalysisStatus::Excluded, 'vendor')],
            [new RelationCoverageRecord($snapshot, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope)],
        );

        $report = (new GraphScopeValidator)->validate(new GraphResult($snapshot, [], []), $manifest, $coverage);
        self::assertFalse($report->declaredScopeCoveragePassed);
        self::assertContains('empty_scope_completeness_claim', $report->violationCodes());
        self::assertContains('unfounded_completeness_claim', $report->violationCodes());
    }

    public function test_foreign_snapshots_and_manifest_declaration_errors_are_rejected(): void
    {
        $snapA = self::snapshot(self::REVISION);
        $snapB = self::snapshot(self::OTHER_REVISION);
        $entryB = ManifestFileEntry::fromRawContent($snapB, 'src/App.php', "<?php\n");

        $manifest = new AnalysisTargetManifest(
            $snapB,
            [$entryB],
            [],
            [RelationType::Calls, RelationType::Calls],
        );

        $coverage = new CoverageReport(
            $snapB,
            CoverageClaim::CompleteForDeclaredScope,
            [new FileCoverageRecord($snapA, 'src/App.php', $entryB->contentSha256, FileAnalysisStatus::Parsed)],
            [new RelationCoverageRecord($snapA, RelationType::Calls, RelationCoverageStatus::CoveredForDeclaredScope)],
        );

        $fixture = new ExpectedGraphFixture($snapB, [], [], ['src/App.php']);

        $report = (new GraphScopeValidator)->validate(new GraphResult($snapA, [], []), $manifest, $coverage, $fixture);
        $codes = $report->violationCodes();

        self::assertContains('manifest_snapshot_mismatch', $codes);
        self::assertContains('empty_declared_structure_types', $codes);
        self::assertContains('duplicate_declared_relation_type', $codes);
        self::assertContains('coverage_snapshot_mismatch', $codes);
        self::assertContains('coverage_file_snapshot_mismatch', $codes);
        self::assertContains('coverage_relation_snapshot_mismatch', $codes);
        self::assertContains('fixture_snapshot_mismatch', $codes);
    }

    public function test_level_a_failure_blocks_declared_scope_completeness_claim(): void
    {
        $snapshot = self::snapshot();
        $entry = ManifestFileEntry::fromRawContent($snapshot, 'src/App.php', "<?php\nclass A {}\n");
        $a = new StructureRef($snapshot, 'class:a');
        $missing = new StructureRef($snapshot, 'class:missing');

        $graph = new GraphResult(
            $snapshot,
            [new StructureNode($a, StructureType::ClassDefinition, new SourceRange($snapshot, 'src/App.php', 2, 2))],
            [new TypedEdge('dangling-call', $a, $missing, RelationType::Calls, new SourceRange($snapshot, 'src/App.php', 2, 2))],
        );

        $manifest = new AnalysisTargetManifest($snapshot, [$entry], [StructureType::ClassDefinition], [RelationType::Calls]);
        $coverage = new CoverageReport(
            $snapshot,
            CoverageClaim::CompleteForDeclaredScope,
            [new FileCoverageRecord($snapshot, 'src/App.php', $entry->contentSha256, FileAnalysisStatus::Parsed)],
            [new RelationCoverageRecord($snapshot, RelationType::Calls, RelationCoverageStatus::CoveredForDeclaredScope)],
        );

        $report = (new GraphScopeValidator)->validate($graph, $manifest, $coverage);
        self::assertFalse($report->referenceIntegrityPassed);
        self::assertFalse($report->declaredScopeCoveragePassed);
        self::assertContains('missing_endpoint', $report->violationCodes());
        self::assertContains('unfounded_completeness_claim', $report->violationCodes());
    }

    public function test_verified_report_and_fixture_comparison_constructors_are_private(): void
    {
        $reportCtor = (new ReflectionClass(GraphVerificationReport::class))->getConstructor();
        $fixtureCtor = (new ReflectionClass(FixtureComparisonResult::class))->getConstructor();

        self::assertNotNull($reportCtor);
        self::assertTrue($reportCtor->isPrivate());
        self::assertNotNull($fixtureCtor);
        self::assertTrue($fixtureCtor->isPrivate());
    }

    public function test_mutation_deleting_referenced_structure_is_detected_with_and_without_fixture(): void
    {
        [$graph, $manifest, $coverage, $fixture] = self::buildSyntheticMultiFileScenario();

        // Remove method:svc:run (referenced by Contains and Calls edges).
        $mutatedNodes = array_values(array_filter(
            $graph->nodes,
            static fn (StructureNode $n): bool => $n->reference->nodeId !== 'method:svc:run',
        ));
        self::assertCount(count($graph->nodes) - 1, $mutatedNodes);
        $mutatedGraph = new GraphResult($graph->snapshot, $mutatedNodes, $graph->edges);

        $validator = new GraphScopeValidator;

        $withoutFixture = $validator->validate($mutatedGraph, $manifest, $coverage);
        self::assertFalse($withoutFixture->referenceIntegrityPassed);
        self::assertFalse($withoutFixture->declaredScopeCoveragePassed);
        self::assertContains('missing_endpoint', $withoutFixture->violationCodes());

        $withFixture = $validator->validate($mutatedGraph, $manifest, $coverage, $fixture);
        self::assertFalse($withFixture->declaredScopeCoveragePassed);
        self::assertContains('missing_endpoint', $withFixture->violationCodes());
        self::assertContains('missing_expected_structure', $withFixture->violationCodes());
        self::assertNotNull($withFixture->fixtureComparison);
        self::assertFalse($withFixture->fixtureComparison->matched);
    }

    public function test_mutation_deleting_isolated_structure_is_only_detected_by_independent_fixture(): void
    {
        [$graph, $manifest, $coverage, $fixture] = self::buildSyntheticMultiFileScenario();

        // Remove fn:helper:isolated (no incident edges!).
        $mutatedNodes = array_values(array_filter(
            $graph->nodes,
            static fn (StructureNode $n): bool => $n->reference->nodeId !== 'fn:helper:isolated',
        ));
        self::assertCount(count($graph->nodes) - 1, $mutatedNodes);
        $mutatedGraph = new GraphResult($graph->snapshot, $mutatedNodes, $graph->edges);

        $validator = new GraphScopeValidator;

        // Honest boundary proof: Level A + B alone CANNOT detect silent omission of an isolated symbol.
        $withoutFixture = $validator->validate($mutatedGraph, $manifest, $coverage);
        self::assertTrue($withoutFixture->referenceIntegrityPassed);
        self::assertTrue($withoutFixture->declaredScopeCoveragePassed);
        self::assertSame(CoverageVerdict::DeclaredScopeCovered, $withoutFixture->coverageVerdict);
        self::assertFalse($withoutFixture->realCodeExtractionCompletenessProven);

        // Comparing against independent ExpectedGraphFixture immediately detects the omission.
        $withFixture = $validator->validate($mutatedGraph, $manifest, $coverage, $fixture);
        self::assertFalse($withFixture->declaredScopeCoveragePassed);
        self::assertSame(CoverageVerdict::Failed, $withFixture->coverageVerdict);
        self::assertContains('missing_expected_structure', $withFixture->violationCodes());
        self::assertNotNull($withFixture->fixtureComparison);
        self::assertCount(1, $withFixture->fixtureComparison->missingStructures);
    }

    public function test_mutation_deleting_one_parallel_call_edge_is_only_detected_by_independent_fixture(): void
    {
        [$graph, $manifest, $coverage, $fixture] = self::buildSyntheticMultiFileScenario();

        // Remove the second parallel Calls edge call-2 (line 6).
        $mutatedEdges = array_values(array_filter(
            $graph->edges,
            static fn (TypedEdge $e): bool => $e->id !== 'call-2',
        ));
        self::assertCount(count($graph->edges) - 1, $mutatedEdges);
        $mutatedGraph = new GraphResult($graph->snapshot, $graph->nodes, $mutatedEdges);

        $validator = new GraphScopeValidator;

        // Level A + B alone cannot detect silent omission of a call edge.
        $withoutFixture = $validator->validate($mutatedGraph, $manifest, $coverage);
        self::assertTrue($withoutFixture->referenceIntegrityPassed);
        self::assertTrue($withoutFixture->declaredScopeCoveragePassed);
        self::assertFalse($withoutFixture->realCodeExtractionCompletenessProven);

        // Independent fixture comparison catches the missing relation edge.
        $withFixture = $validator->validate($mutatedGraph, $manifest, $coverage, $fixture);
        self::assertFalse($withFixture->declaredScopeCoveragePassed);
        self::assertContains('missing_expected_relation', $withFixture->violationCodes());
        self::assertNotNull($withFixture->fixtureComparison);
        self::assertCount(1, $withFixture->fixtureComparison->missingRelations);
    }

    public function test_mutation_deleting_file_coverage_record_is_detected_even_without_fixture(): void
    {
        [$graph, $manifest, $coverage, $fixture] = self::buildSyntheticMultiFileScenario();

        $mutatedFileRecords = array_values(array_filter(
            $coverage->fileRecords,
            static fn (FileCoverageRecord $r): bool => $r->logicalPath !== 'src/Helper.php',
        ));
        self::assertCount(count($coverage->fileRecords) - 1, $mutatedFileRecords);
        $mutatedCoverage = new CoverageReport(
            $coverage->snapshot,
            $coverage->claimedStatus,
            $mutatedFileRecords,
            $coverage->relationRecords,
        );

        $validator = new GraphScopeValidator;

        $withoutFixture = $validator->validate($graph, $manifest, $mutatedCoverage);
        self::assertTrue($withoutFixture->referenceIntegrityPassed);
        self::assertFalse($withoutFixture->declaredScopeCoveragePassed);
        self::assertContains('missing_file_coverage', $withoutFixture->violationCodes());
        self::assertContains('unfounded_completeness_claim', $withoutFixture->violationCodes());

        $withFixture = $validator->validate($graph, $manifest, $mutatedCoverage, $fixture);
        self::assertContains('missing_file_coverage', $withFixture->violationCodes());
        self::assertContains('missing_expected_parsed_file', $withFixture->violationCodes());
    }

    public function test_fixture_comparison_detects_unexpected_extra_structure_and_relation(): void
    {
        [$graph, $manifest, $coverage, $fixture] = self::buildSyntheticMultiFileScenario();

        $extraRef = new StructureRef($graph->snapshot, 'fn:extra');
        $extraNode = new StructureNode($extraRef, StructureType::FunctionDefinition, new SourceRange($graph->snapshot, 'src/Helper.php', 2, 2));
        $extraEdge = new TypedEdge('extra-call', $extraRef, $extraRef, RelationType::Calls, new SourceRange($graph->snapshot, 'src/Helper.php', 2, 2));

        $mutatedGraph = new GraphResult(
            $graph->snapshot,
            [...$graph->nodes, $extraNode],
            [...$graph->edges, $extraEdge],
        );

        $report = (new GraphScopeValidator)->validate($mutatedGraph, $manifest, $coverage, $fixture);
        self::assertFalse($report->declaredScopeCoveragePassed);
        self::assertContains('unexpected_structure', $report->violationCodes());
        self::assertContains('unexpected_relation', $report->violationCodes());
    }

    /**
     * @return array{0: GraphResult, 1: AnalysisTargetManifest, 2: CoverageReport, 3: ExpectedGraphFixture}
     */
    private static function buildSyntheticMultiFileScenario(): array
    {
        $snapshot = self::snapshot();

        $serviceCode = "<?php\nclass Service {\n    public function run(): void {\n        helper();\n        \$this->run();\n        helper();\n    }\n}\n";
        $helperCode = "<?php\nfunction helper(): void {\n    (new Service())->run();\n}\nfunction isolated(): void {}\n";
        $vendorCode = "<?php\n// vendor\n";

        $serviceEntry = ManifestFileEntry::fromRawContent($snapshot, 'src/Service.php', $serviceCode);
        $helperEntry = ManifestFileEntry::fromRawContent($snapshot, 'src/Helper.php', $helperCode);
        $vendorEntry = ManifestFileEntry::fromRawContent(
            $snapshot,
            'vendor/Dep.php',
            $vendorCode,
            TargetScopeStatus::ExcludedOutOfScope,
            'third-party package',
        );

        $manifest = new AnalysisTargetManifest(
            $snapshot,
            [$serviceEntry, $helperEntry, $vendorEntry],
            [StructureType::File, StructureType::ClassDefinition, StructureType::Method, StructureType::FunctionDefinition],
            [RelationType::Contains, RelationType::Calls],
        );

        $fileSvc = new StructureRef($snapshot, 'file:svc');
        $clsSvc = new StructureRef($snapshot, 'class:svc');
        $mRun = new StructureRef($snapshot, 'method:svc:run');
        $fnHelper = new StructureRef($snapshot, 'fn:helper');
        $fnIsolated = new StructureRef($snapshot, 'fn:helper:isolated');

        $graph = new GraphResult(
            $snapshot,
            [
                new StructureNode($fileSvc, StructureType::File, new SourceRange($snapshot, 'src/Service.php', 1, 8, $serviceEntry->contentSha256)),
                new StructureNode($clsSvc, StructureType::ClassDefinition, new SourceRange($snapshot, 'src/Service.php', 2, 8, $serviceEntry->contentSha256)),
                new StructureNode($mRun, StructureType::Method, new SourceRange($snapshot, 'src/Service.php', 3, 7, $serviceEntry->contentSha256)),
                new StructureNode($fnHelper, StructureType::FunctionDefinition, new SourceRange($snapshot, 'src/Helper.php', 2, 4, $helperEntry->contentSha256)),
                new StructureNode($fnIsolated, StructureType::FunctionDefinition, new SourceRange($snapshot, 'src/Helper.php', 5, 5, $helperEntry->contentSha256)),
            ],
            [
                new TypedEdge('contains-1', $fileSvc, $clsSvc, RelationType::Contains, null),
                new TypedEdge('contains-2', $clsSvc, $mRun, RelationType::Contains, null),
                new TypedEdge('call-1', $mRun, $fnHelper, RelationType::Calls, new SourceRange($snapshot, 'src/Service.php', 4, 4, $serviceEntry->contentSha256)),
                new TypedEdge('call-self', $mRun, $mRun, RelationType::Calls, new SourceRange($snapshot, 'src/Service.php', 5, 5, $serviceEntry->contentSha256)),
                new TypedEdge('call-2', $mRun, $fnHelper, RelationType::Calls, new SourceRange($snapshot, 'src/Service.php', 6, 6, $serviceEntry->contentSha256)),
                new TypedEdge('call-cycle', $fnHelper, $mRun, RelationType::Calls, new SourceRange($snapshot, 'src/Helper.php', 3, 3, $helperEntry->contentSha256)),
            ],
        );

        $coverage = new CoverageReport(
            $snapshot,
            CoverageClaim::CompleteForDeclaredScope,
            [
                new FileCoverageRecord($snapshot, 'src/Service.php', $serviceEntry->contentSha256, FileAnalysisStatus::Parsed),
                new FileCoverageRecord($snapshot, 'src/Helper.php', $helperEntry->contentSha256, FileAnalysisStatus::Parsed),
                new FileCoverageRecord($snapshot, 'vendor/Dep.php', $vendorEntry->contentSha256, FileAnalysisStatus::Excluded, 'third-party package'),
            ],
            [
                new RelationCoverageRecord($snapshot, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope),
                new RelationCoverageRecord($snapshot, RelationType::Calls, RelationCoverageStatus::CoveredForDeclaredScope),
            ],
        );

        $fixture = new ExpectedGraphFixture(
            $snapshot,
            [
                new ExpectedStructure('file:svc', StructureType::File, 'src/Service.php', 1, 8),
                new ExpectedStructure('class:svc', StructureType::ClassDefinition, 'src/Service.php', 2, 8),
                new ExpectedStructure('method:svc:run', StructureType::Method, 'src/Service.php', 3, 7),
                new ExpectedStructure('fn:helper', StructureType::FunctionDefinition, 'src/Helper.php', 2, 4),
                new ExpectedStructure('fn:helper:isolated', StructureType::FunctionDefinition, 'src/Helper.php', 5, 5),
            ],
            [
                new ExpectedRelation('file:svc', 'class:svc', RelationType::Contains),
                new ExpectedRelation('class:svc', 'method:svc:run', RelationType::Contains),
                new ExpectedRelation('method:svc:run', 'fn:helper', RelationType::Calls, 'src/Service.php', 4, 4),
                new ExpectedRelation('method:svc:run', 'method:svc:run', RelationType::Calls, 'src/Service.php', 5, 5),
                new ExpectedRelation('method:svc:run', 'fn:helper', RelationType::Calls, 'src/Service.php', 6, 6),
                new ExpectedRelation('fn:helper', 'method:svc:run', RelationType::Calls, 'src/Helper.php', 3, 3),
            ],
            ['src/Service.php', 'src/Helper.php'],
        );

        return [$graph, $manifest, $coverage, $fixture];
    }

    private static function snapshot(string $revision = self::REVISION): SnapshotId
    {
        return new SnapshotId('emisys-demo', 'import-1', 'run-1', $revision, '.');
    }
}
