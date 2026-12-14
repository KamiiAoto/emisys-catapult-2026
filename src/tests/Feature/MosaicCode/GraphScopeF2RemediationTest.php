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
use App\MosaicCode\Graph\FixtureMatchMode;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\GraphScopeValidator;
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
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class GraphScopeF2RemediationTest extends TestCase
{
    private const REV_A = '1111111111111111111111111111111111111111';

    // =========================================================================
    // CE-R2-01: Per-relation truncation/unresolved & 0-InScope Unestablished
    // =========================================================================

    public function test_ce_r2_01_relation_truncation_and_unresolved_are_independently_rejected_even_when_top_level_is_clean(): void
    {
        [$graph, $manifest, $coverage, $fixture] = self::buildScenario();
        $snap = self::snapA();
        $validator = new GraphScopeValidator;

        $partialFixture = new ExpectedGraphFixture(
            $snap,
            [$fixture->structures[0]],
            [$fixture->relations[0]],
            ['src/Alpha.php'],
            FixtureMatchMode::Partial,
        );

        // Case 1: Top-level clean, relation ONLY truncated=true (unresolvedReferenceCount=0).
        $onlyTruncatedRel = new CoverageReport(
            $snap,
            CoverageClaim::Partial,
            $coverage->fileRecords,
            [
                new RelationCoverageRecord($snap, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope),
                new RelationCoverageRecord($snap, RelationType::Calls, RelationCoverageStatus::Partial, unresolvedReferenceCount: 0, truncated: true),
            ],
            unresolvedReferenceCount: 0,
            truncated: false,
        );

        foreach ([
            FixtureComparisonResult::compare($graph, $onlyTruncatedRel, $partialFixture, null),
            FixtureComparisonResult::compare($graph, $onlyTruncatedRel, $partialFixture, $manifest),
            $validator->validate($graph, $manifest, $onlyTruncatedRel, $partialFixture)->fixtureComparison,
        ] as $cmp) {
            self::assertNotNull($cmp);
            self::assertFalse($cmp->matched);
            self::assertFalse($cmp->fullMatchEstablished);
            $codes = array_map(static fn ($d): string => $d->code, $cmp->violations);
            self::assertContains('fixture_prerequisite_truncated_relation_coverage', $codes);
            self::assertNotContains('fixture_prerequisite_unresolved_relation_coverage', $codes);
        }

        // Case 2: Top-level clean, relation ONLY unresolvedReferenceCount=3 (truncated=false).
        $onlyUnresolvedRel = new CoverageReport(
            $snap,
            CoverageClaim::Partial,
            $coverage->fileRecords,
            [
                new RelationCoverageRecord($snap, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope),
                new RelationCoverageRecord($snap, RelationType::Calls, RelationCoverageStatus::Partial, unresolvedReferenceCount: 3, truncated: false),
            ],
            unresolvedReferenceCount: 0,
            truncated: false,
        );

        foreach ([
            FixtureComparisonResult::compare($graph, $onlyUnresolvedRel, $partialFixture, null),
            FixtureComparisonResult::compare($graph, $onlyUnresolvedRel, $partialFixture, $manifest),
            $validator->validate($graph, $manifest, $onlyUnresolvedRel, $partialFixture)->fixtureComparison,
        ] as $cmp) {
            self::assertNotNull($cmp);
            self::assertFalse($cmp->matched);
            self::assertFalse($cmp->fullMatchEstablished);
            $codes = array_map(static fn ($d): string => $d->code, $cmp->violations);
            self::assertContains('fixture_prerequisite_unresolved_relation_coverage', $codes);
            self::assertNotContains('fixture_prerequisite_truncated_relation_coverage', $codes);
        }

        // Case 3: Both truncated=true and unresolvedReferenceCount=7 emit both independent diagnostics.
        $bothRel = new CoverageReport(
            $snap,
            CoverageClaim::Partial,
            $coverage->fileRecords,
            [
                new RelationCoverageRecord($snap, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope),
                new RelationCoverageRecord($snap, RelationType::Calls, RelationCoverageStatus::Partial, unresolvedReferenceCount: 7, truncated: true),
            ],
            unresolvedReferenceCount: 0,
            truncated: false,
        );
        $cmpBoth = FixtureComparisonResult::compare($graph, $bothRel, $partialFixture, $manifest);
        $bothCodes = array_map(static fn ($d): string => $d->code, $cmpBoth->violations);
        self::assertFalse($cmpBoth->matched);
        self::assertContains('fixture_prerequisite_truncated_relation_coverage', $bothCodes);
        self::assertContains('fixture_prerequisite_unresolved_relation_coverage', $bothCodes);

        // Control: Legitimate Partial coverage (clean Partial relation: unresolved=0, truncated=false) MUST STILL SUCCEED in Partial mode!
        $cleanPartialCov = new CoverageReport(
            $snap,
            CoverageClaim::Partial,
            $coverage->fileRecords,
            [
                new RelationCoverageRecord($snap, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope),
                new RelationCoverageRecord($snap, RelationType::Calls, RelationCoverageStatus::Partial, unresolvedReferenceCount: 0, truncated: false),
            ],
            unresolvedReferenceCount: 0,
            truncated: false,
        );
        $directCleanPartialNoManifest = FixtureComparisonResult::compare($graph, $cleanPartialCov, $partialFixture, null);
        self::assertTrue($directCleanPartialNoManifest->matched);
        self::assertFalse($directCleanPartialNoManifest->fullMatchEstablished);

        $directCleanPartialWithManifest = FixtureComparisonResult::compare($graph, $cleanPartialCov, $partialFixture, $manifest);
        self::assertTrue($directCleanPartialWithManifest->matched);
        self::assertFalse($directCleanPartialWithManifest->fullMatchEstablished);

        $reportCleanPartial = $validator->validate($graph, $manifest, $cleanPartialCov, $partialFixture);
        self::assertSame(CoverageVerdict::Partial, $reportCleanPartial->coverageVerdict);
        self::assertFalse($reportCleanPartial->declaredScopeCoveragePassed);
        self::assertNotNull($reportCleanPartial->fixtureComparison);
        self::assertTrue($reportCleanPartial->fixtureComparison->matched);
        self::assertFalse($reportCleanPartial->fixtureComparison->fullMatchEstablished);
    }

    public function test_ce_r2_01_zero_in_scope_full_match_rejects_unestablished_and_truncated_while_preserving_legitimate_empty_full(): void
    {
        $snap = self::snapA();
        $validator = new GraphScopeValidator;
        $emptyGraph = new GraphResult($snap, [], []);
        $excl = ManifestFileEntry::fromRawContent($snap, 'vendor/V.php', "<?php\n", TargetScopeStatus::ExcludedOutOfScope, 'vendor', PathIdentityStatus::ResolvedUnique);
        $zeroFullFixture = new ExpectedGraphFixture($snap, [], [], [], FixtureMatchMode::Full);

        // 1. 0-InScope + Unestablished claim -> MUST FAIL in Full mode (even with 0 declared relations).
        $zeroManifestNoRels = new AnalysisTargetManifest($snap, [$excl], [StructureType::File], []);
        $unestablishedCov = new CoverageReport(
            $snap,
            CoverageClaim::Unestablished,
            [new FileCoverageRecord($snap, 'vendor/V.php', $excl->contentSha256, FileAnalysisStatus::Excluded, 'vendor')],
            [],
        );
        foreach ([
            FixtureComparisonResult::compare($emptyGraph, $unestablishedCov, $zeroFullFixture, $zeroManifestNoRels),
            $validator->validate($emptyGraph, $zeroManifestNoRels, $unestablishedCov, $zeroFullFixture)->fixtureComparison,
        ] as $cmp) {
            self::assertNotNull($cmp);
            self::assertFalse($cmp->matched);
            self::assertFalse($cmp->fullMatchEstablished);
            self::assertContains('fixture_prerequisite_unestablished_coverage_claim', array_map(static fn ($d): string => $d->code, $cmp->violations));
        }

        // 2. 0-InScope + Unestablished + truncated/unresolved relation -> MUST FAIL with all diagnostics.
        $zeroManifestWithRel = new AnalysisTargetManifest($snap, [$excl], [StructureType::File], [RelationType::Calls]);
        $badZeroCov = new CoverageReport(
            $snap,
            CoverageClaim::Unestablished,
            [new FileCoverageRecord($snap, 'vendor/V.php', $excl->contentSha256, FileAnalysisStatus::Excluded, 'vendor')],
            [new RelationCoverageRecord($snap, RelationType::Calls, RelationCoverageStatus::Partial, unresolvedReferenceCount: 7, truncated: true)],
        );
        $badZeroReport = $validator->validate($emptyGraph, $zeroManifestWithRel, $badZeroCov, $zeroFullFixture);
        self::assertSame(CoverageVerdict::Failed, $badZeroReport->coverageVerdict);
        self::assertNotNull($badZeroReport->fixtureComparison);
        self::assertFalse($badZeroReport->fixtureComparison->matched);
        self::assertFalse($badZeroReport->fixtureComparison->fullMatchEstablished);
        self::assertContains('fixture_prerequisite_unestablished_coverage_claim', $badZeroReport->violationCodes());
        self::assertContains('fixture_prerequisite_truncated_relation_coverage', $badZeroReport->violationCodes());
        self::assertContains('fixture_prerequisite_unresolved_relation_coverage', $badZeroReport->violationCodes());

        // 3a. Control: Legitimately empty Full fixture (0-InScope + explicit Partial claim + clean relations) STILL PASSES Full match.
        $legitZeroCov = new CoverageReport(
            $snap,
            CoverageClaim::Partial,
            [new FileCoverageRecord($snap, 'vendor/V.php', $excl->contentSha256, FileAnalysisStatus::Excluded, 'vendor')],
            [],
        );
        $legitZeroReport = $validator->validate($emptyGraph, $zeroManifestNoRels, $legitZeroCov, $zeroFullFixture);
        self::assertSame(CoverageVerdict::Partial, $legitZeroReport->coverageVerdict);
        self::assertFalse($legitZeroReport->declaredScopeCoveragePassed);
        self::assertNotNull($legitZeroReport->fixtureComparison);
        self::assertTrue($legitZeroReport->fixtureComparison->matched);
        self::assertTrue($legitZeroReport->fixtureComparison->fullMatchEstablished);
        self::assertFalse($legitZeroReport->fixtureComparison->provesRealCodeCompleteness);

        // 3b. Control: Legitimately empty Full fixture (1 empty InScope file, Parsed, CompleteForDeclaredScope) STILL PASSES.
        $emptyFile = ManifestFileEntry::fromRawContent($snap, 'src/Empty.php', '');
        $emptyInScopeManifest = new AnalysisTargetManifest($snap, [$emptyFile], [StructureType::File], []);
        $emptyInScopeCov = new CoverageReport(
            $snap,
            CoverageClaim::CompleteForDeclaredScope,
            [new FileCoverageRecord($snap, 'src/Empty.php', $emptyFile->contentSha256, FileAnalysisStatus::Parsed)],
            [],
        );
        $emptyInScopeFix = new ExpectedGraphFixture($snap, [], [], ['src/Empty.php'], FixtureMatchMode::Full);
        $legitEmptyReport = $validator->validate($emptyGraph, $emptyInScopeManifest, $emptyInScopeCov, $emptyInScopeFix);
        self::assertTrue($legitEmptyReport->isVerifiedForDeclaredScope());
        self::assertNotNull($legitEmptyReport->fixtureComparison);
        self::assertTrue($legitEmptyReport->fixtureComparison->matched);
        self::assertTrue($legitEmptyReport->fixtureComparison->fullMatchEstablished);
    }

    // =========================================================================
    // CE-R2-02: Shared manifest-independent consistency checks
    // =========================================================================

    public function test_ce_r2_02_direct_compare_without_manifest_rejects_contradictory_coverage_consistent_with_validator(): void
    {
        [$graph, $manifest, $coverage, $fixture] = self::buildScenario();
        $snap = self::snapA();
        $validator = new GraphScopeValidator;

        $partialFixture = new ExpectedGraphFixture(
            $snap,
            [$fixture->structures[0]],
            [],
            ['src/Alpha.php'],
            FixtureMatchMode::Partial,
        );

        // Contradiction A: CompleteForDeclaredScope + Unanalyzed file
        $covUnanalyzedFile = new CoverageReport(
            $snap,
            CoverageClaim::CompleteForDeclaredScope,
            [
                $coverage->fileRecords[0],
                new FileCoverageRecord($snap, 'src/Beta.php', $coverage->fileRecords[1]->contentSha256, FileAnalysisStatus::Unanalyzed, 'skipped'),
            ],
            $coverage->relationRecords,
        );
        $directA = FixtureComparisonResult::compare($graph, $covUnanalyzedFile, $partialFixture, null);
        $validatedA = $validator->validate($graph, $manifest, $covUnanalyzedFile, $partialFixture);
        self::assertFalse($directA->matched);
        self::assertFalse($validatedA->fixtureComparison?->matched);
        self::assertContains('incomplete_file_coverage_for_complete_claim', array_map(static fn ($d): string => $d->code, $directA->violations));
        self::assertContains('incomplete_file_coverage_for_complete_claim', $validatedA->violationCodes());

        // Contradiction B: CompleteForDeclaredScope + Partial relation
        $covPartialRel = new CoverageReport(
            $snap,
            CoverageClaim::CompleteForDeclaredScope,
            $coverage->fileRecords,
            [
                $coverage->relationRecords[0],
                new RelationCoverageRecord($snap, RelationType::Calls, RelationCoverageStatus::Partial),
            ],
        );
        $directB = FixtureComparisonResult::compare($graph, $covPartialRel, $partialFixture, null);
        $validatedB = $validator->validate($graph, $manifest, $covPartialRel, $partialFixture);
        self::assertFalse($directB->matched);
        self::assertFalse($validatedB->fixtureComparison?->matched);
        self::assertContains('incomplete_relation_coverage_for_complete_claim', array_map(static fn ($d): string => $d->code, $directB->violations));
        self::assertContains('incomplete_relation_coverage_for_complete_claim', $validatedB->violationCodes());

        // Contradiction C: Graph node SourceRange references a file marked Unanalyzed
        $singleNodeGraph = new GraphResult($snap, [$graph->nodes[0]], []);
        $covUnanalyzedRef = new CoverageReport(
            $snap,
            CoverageClaim::Partial,
            [
                new FileCoverageRecord($snap, 'src/Alpha.php', $coverage->fileRecords[0]->contentSha256, FileAnalysisStatus::Unanalyzed, 'not parsed'),
                $coverage->fileRecords[1],
            ],
            $coverage->relationRecords,
        );
        $partialNoPaths = new ExpectedGraphFixture($snap, [$fixture->structures[0]], [], [], FixtureMatchMode::Partial);
        $directC = FixtureComparisonResult::compare($singleNodeGraph, $covUnanalyzedRef, $partialNoPaths, null);
        $validatedC = $validator->validate($singleNodeGraph, $manifest, $covUnanalyzedRef, $partialNoPaths);
        self::assertFalse($directC->matched);
        self::assertFalse($validatedC->fixtureComparison?->matched);
        self::assertContains('graph_references_unparsed_file', array_map(static fn ($d): string => $d->code, $directC->violations));
        self::assertContains('graph_references_unparsed_file', $validatedC->violationCodes());

        // Contradiction D: Graph edge site SourceRange references an Excluded file (manifest omitted)
        $edgeOnlyGraph = new GraphResult($snap, [$graph->nodes[0], $graph->nodes[1], $graph->nodes[2]], [$graph->edges[1]]);
        $covExcludedEdgeFile = new CoverageReport(
            $snap,
            CoverageClaim::Partial,
            [
                new FileCoverageRecord($snap, 'src/Alpha.php', $coverage->fileRecords[0]->contentSha256, FileAnalysisStatus::Excluded, 'excluded'),
                $coverage->fileRecords[1],
            ],
            $coverage->relationRecords,
        );
        $directD = FixtureComparisonResult::compare($edgeOnlyGraph, $covExcludedEdgeFile, new ExpectedGraphFixture($snap, [], [], [], FixtureMatchMode::Partial), null);
        self::assertFalse($directD->matched);
        self::assertContains('graph_references_unparsed_file', array_map(static fn ($d): string => $d->code, $directD->violations));

        // Control: Valid Partial comparison WITHOUT manifest still succeeds!
        $validPartialNoManifest = FixtureComparisonResult::compare($graph, $coverage, $partialFixture, null);
        self::assertTrue($validPartialNoManifest->matched);
        self::assertFalse($validPartialNoManifest->fullMatchEstablished);
        self::assertFalse($validPartialNoManifest->hasIndependentExpectedScope);
    }

    // =========================================================================
    // CE-R2-03: Injective structured comparison keys & deterministic generative tests
    // =========================================================================

    public function test_ce_r2_03_relation_and_structure_delimiter_collisions_are_rejected(): void
    {
        $snap = self::snapA();
        $validator = new GraphScopeValidator;
        $code = "<?php\nclass A {}\n";
        $entryA = ManifestFileEntry::fromRawContent($snap, 'src/A.php', $code);
        $manifestA = new AnalysisTargetManifest($snap, [$entryA], [StructureType::ClassDefinition], [RelationType::Calls]);
        $covA = new CoverageReport(
            $snap,
            CoverageClaim::CompleteForDeclaredScope,
            [new FileCoverageRecord($snap, 'src/A.php', $entryA->contentSha256, FileAnalysisStatus::Parsed)],
            [new RelationCoverageRecord($snap, RelationType::Calls, RelationCoverageStatus::CoveredForDeclaredScope)],
        );

        // 1. R2 Relation collision: ("a->b") -> ("c") MUST NOT match ("a") -> ("b->c").
        $rA = new StructureRef($snap, 'a');
        $rAB = new StructureRef($snap, 'a->b');
        $rBC = new StructureRef($snap, 'b->c');
        $rC = new StructureRef($snap, 'c');
        $src = new SourceRange($snap, 'src/A.php', 2, 2, $entryA->contentSha256);

        $relGraph = new GraphResult(
            $snap,
            [
                new StructureNode($rA, StructureType::ClassDefinition, $src),
                new StructureNode($rAB, StructureType::ClassDefinition, $src),
                new StructureNode($rBC, StructureType::ClassDefinition, $src),
                new StructureNode($rC, StructureType::ClassDefinition, $src),
            ],
            [
                new TypedEdge('e1', $rAB, $rC, RelationType::Calls, $src),
            ],
        );
        $wrongRelFixture = new ExpectedGraphFixture(
            $snap,
            [
                new ExpectedStructure('a', StructureType::ClassDefinition, 'src/A.php', 2, 2),
                new ExpectedStructure('a->b', StructureType::ClassDefinition, 'src/A.php', 2, 2),
                new ExpectedStructure('b->c', StructureType::ClassDefinition, 'src/A.php', 2, 2),
                new ExpectedStructure('c', StructureType::ClassDefinition, 'src/A.php', 2, 2),
            ],
            [
                new ExpectedRelation('a', 'b->c', RelationType::Calls, 'src/A.php', 2, 2),
            ],
            ['src/A.php'],
            FixtureMatchMode::Full,
        );
        $relReport = $validator->validate($relGraph, $manifestA, $covA, $wrongRelFixture);
        self::assertFalse($relReport->declaredScopeCoveragePassed);
        self::assertNotNull($relReport->fixtureComparison);
        self::assertFalse($relReport->fixtureComparison->matched);
        self::assertFalse($relReport->fixtureComparison->fullMatchEstablished);
        self::assertContains('missing_expected_relation', $relReport->violationCodes());
        self::assertContains('unexpected_relation', $relReport->violationCodes());

        // Control: Matching the exact ("a->b") -> ("c") edge MUST still succeed (IDs with '->' remain allowed!).
        $rightRelFixture = new ExpectedGraphFixture(
            $snap,
            $wrongRelFixture->structures,
            [new ExpectedRelation('a->b', 'c', RelationType::Calls, 'src/A.php', 2, 2)],
            ['src/A.php'],
            FixtureMatchMode::Full,
        );
        $rightRelReport = $validator->validate($relGraph, $manifestA, $covA, $rightRelFixture);
        self::assertTrue($rightRelReport->isVerifiedForDeclaredScope());
        self::assertTrue($rightRelReport->fixtureComparison?->fullMatchEstablished);

        // 2. R2 Structure collision: (nodeId="x|File", path="src/A.php") MUST NOT match (nodeId="x", path="File|src/A.php").
        $entryPipe = ManifestFileEntry::fromRawContent($snap, 'File|src/A.php', $code);
        $pipeManifest = new AnalysisTargetManifest($snap, [$entryA, $entryPipe], [StructureType::File], []);
        $pipeCov = new CoverageReport(
            $snap,
            CoverageClaim::CompleteForDeclaredScope,
            [
                new FileCoverageRecord($snap, 'src/A.php', $entryA->contentSha256, FileAnalysisStatus::Parsed),
                new FileCoverageRecord($snap, 'File|src/A.php', $entryPipe->contentSha256, FileAnalysisStatus::Parsed),
            ],
            [],
        );
        $pipeGraph = new GraphResult(
            $snap,
            [new StructureNode(new StructureRef($snap, 'x|File'), StructureType::File, new SourceRange($snap, 'src/A.php', 1, 1, $entryA->contentSha256))],
            [],
        );
        $wrongStructFixture = new ExpectedGraphFixture(
            $snap,
            [new ExpectedStructure('x', StructureType::File, 'File|src/A.php', 1, 1)],
            [],
            ['src/A.php', 'File|src/A.php'],
            FixtureMatchMode::Full,
        );
        $structReport = $validator->validate($pipeGraph, $pipeManifest, $pipeCov, $wrongStructFixture);
        self::assertFalse($structReport->declaredScopeCoveragePassed);
        self::assertNotNull($structReport->fixtureComparison);
        self::assertFalse($structReport->fixtureComparison->matched);
        self::assertFalse($structReport->fixtureComparison->fullMatchEstablished);
        self::assertContains('missing_expected_structure', $structReport->violationCodes());
        self::assertContains('unexpected_structure', $structReport->violationCodes());

        // Control: Matching exact (nodeId="x|File", path="src/A.php") succeeds (IDs/paths with '|' remain allowed!).
        $rightStructFixture = new ExpectedGraphFixture(
            $snap,
            [new ExpectedStructure('x|File', StructureType::File, 'src/A.php', 1, 1)],
            [],
            ['src/A.php', 'File|src/A.php'],
            FixtureMatchMode::Full,
        );
        $rightStructReport = $validator->validate($pipeGraph, $pipeManifest, $pipeCov, $rightStructFixture);
        self::assertTrue($rightStructReport->isVerifiedForDeclaredScope());
        self::assertTrue($rightStructReport->fixtureComparison?->fullMatchEstablished);
    }

    public function test_ce_r2_03_special_chars_numeric_strings_null_invalid_utf8_cycles_and_parallel_edge_counts(): void
    {
        $snap = self::snapA();
        $validator = new GraphScopeValidator;

        // Special paths including quotes, numeric strings, pipes, arrows, <none>, invalid UTF-8 bytes
        $paths = [
            'src/0',
            'src/01',
            'src/1',
            'src/a"b|c->d.php',
            '<none>',
            "src/\xFF\xFE.php",
        ];
        $entries = array_map(
            static fn (string $p): ManifestFileEntry => ManifestFileEntry::fromRawContent($snap, $p, "<?php\n// line 2\n"),
            $paths,
        );
        $manifest = new AnalysisTargetManifest(
            $snap,
            $entries,
            [StructureType::File, StructureType::FunctionDefinition],
            [RelationType::Calls],
        );
        $coverage = new CoverageReport(
            $snap,
            CoverageClaim::CompleteForDeclaredScope,
            array_map(
                static fn (ManifestFileEntry $e): FileCoverageRecord => new FileCoverageRecord($snap, $e->logicalPath, $e->contentSha256, FileAnalysisStatus::Parsed),
                $entries,
            ),
            [new RelationCoverageRecord($snap, RelationType::Calls, RelationCoverageStatus::CoveredForDeclaredScope)],
        );

        // Node IDs containing backslashes, quotes, pipes, arrows, numeric strings, invalid UTF-8
        $rBackslash = new StructureRef($snap, 'App\\Svc\\"Quoted"|->01');
        $rNone = new StructureRef($snap, '<none>');
        $rUtf8 = new StructureRef($snap, "fn:\xFF->\xFE|0");

        $graph = new GraphResult(
            $snap,
            [
                new StructureNode($rBackslash, StructureType::File, null),
                new StructureNode($rNone, StructureType::File, new SourceRange($snap, '<none>', 1, 1, $entries[4]->contentSha256)),
                new StructureNode($rUtf8, StructureType::FunctionDefinition, new SourceRange($snap, "src/\xFF\xFE.php", 2, 2, $entries[5]->contentSha256)),
            ],
            [
                // Self-edge + 2-cycle + parallel multiedges (count=2)
                new TypedEdge('self-1', $rUtf8, $rUtf8, RelationType::Calls, new SourceRange($snap, "src/\xFF\xFE.php", 2, 2, $entries[5]->contentSha256)),
                new TypedEdge('par-1', $rBackslash, $rUtf8, RelationType::Calls, new SourceRange($snap, 'src/a"b|c->d.php', 1, 1, $entries[3]->contentSha256)),
                new TypedEdge('par-2', $rBackslash, $rUtf8, RelationType::Calls, new SourceRange($snap, 'src/a"b|c->d.php', 1, 1, $entries[3]->contentSha256)),
                new TypedEdge('back-1', $rUtf8, $rBackslash, RelationType::Calls, new SourceRange($snap, 'src/01', 1, 1, $entries[1]->contentSha256)),
            ],
        );

        $exactFixture = new ExpectedGraphFixture(
            $snap,
            [
                new ExpectedStructure('App\\Svc\\"Quoted"|->01', StructureType::File, null, null, null),
                new ExpectedStructure('<none>', StructureType::File, '<none>', 1, 1),
                new ExpectedStructure("fn:\xFF->\xFE|0", StructureType::FunctionDefinition, "src/\xFF\xFE.php", 2, 2),
            ],
            [
                new ExpectedRelation("fn:\xFF->\xFE|0", "fn:\xFF->\xFE|0", RelationType::Calls, "src/\xFF\xFE.php", 2, 2),
                new ExpectedRelation('App\\Svc\\"Quoted"|->01', "fn:\xFF->\xFE|0", RelationType::Calls, 'src/a"b|c->d.php', 1, 1),
                new ExpectedRelation('App\\Svc\\"Quoted"|->01', "fn:\xFF->\xFE|0", RelationType::Calls, 'src/a"b|c->d.php', 1, 1),
                new ExpectedRelation("fn:\xFF->\xFE|0", 'App\\Svc\\"Quoted"|->01', RelationType::Calls, 'src/01', 1, 1),
            ],
            $paths,
            FixtureMatchMode::Full,
        );

        // Full match passes
        $rFull = $validator->validate($graph, $manifest, $coverage, $exactFixture);
        self::assertTrue($rFull->isVerifiedForDeclaredScope());
        self::assertTrue($rFull->fixtureComparison?->fullMatchEstablished);

        // Partial match passes with fullMatchEstablished=false
        $partialFixture = new ExpectedGraphFixture(
            $snap,
            [$exactFixture->structures[0]],
            [$exactFixture->relations[0]],
            ["src/\xFF\xFE.php"],
            FixtureMatchMode::Partial,
        );
        $rPartial = $validator->validate($graph, $manifest, $coverage, $partialFixture);
        self::assertTrue($rPartial->isVerifiedForDeclaredScope());
        self::assertTrue($rPartial->fixtureComparison?->matched);
        self::assertFalse($rPartial->fixtureComparison->fullMatchEstablished);

        // Numeric string distinction: 'src/01' != 'src/1'
        $wrongNumericFixture = new ExpectedGraphFixture(
            $snap,
            $exactFixture->structures,
            [
                $exactFixture->relations[0],
                $exactFixture->relations[1],
                $exactFixture->relations[2],
                new ExpectedRelation("fn:\xFF->\xFE|0", 'App\\Svc\\"Quoted"|->01', RelationType::Calls, 'src/1', 1, 1),
            ],
            $paths,
            FixtureMatchMode::Full,
        );
        $rWrongNumeric = $validator->validate($graph, $manifest, $coverage, $wrongNumericFixture);
        self::assertFalse($rWrongNumeric->fixtureComparison?->matched);

        // Parallel edge multiplicity difference (expecting 1 instead of 2)
        $wrongMultiplicityFixture = new ExpectedGraphFixture(
            $snap,
            $exactFixture->structures,
            [
                $exactFixture->relations[0],
                $exactFixture->relations[1],
                $exactFixture->relations[3],
            ],
            $paths,
            FixtureMatchMode::Full,
        );
        $rWrongMult = $validator->validate($graph, $manifest, $coverage, $wrongMultiplicityFixture);
        self::assertFalse($rWrongMult->fixtureComparison?->matched);
        self::assertContains('unexpected_relation', $rWrongMult->violationCodes());

        // Null SourceRange vs '<none>' SourceRange distinction
        $nullVsNoneFixture = new ExpectedGraphFixture(
            $snap,
            [
                new ExpectedStructure('App\\Svc\\"Quoted"|->01', StructureType::File, '<none>', 1, 1),
                $exactFixture->structures[1],
                $exactFixture->structures[2],
            ],
            $exactFixture->relations,
            $paths,
            FixtureMatchMode::Full,
        );
        $rNullVsNone = $validator->validate($graph, $manifest, $coverage, $nullVsNoneFixture);
        self::assertFalse($rNullVsNone->fixtureComparison?->matched);
    }

    /**
     * Deterministic generative injectivity & equivalence test:
     * Independently compares structured field tuples (WITHOUT calling signature() to compute
     * expected answers) against encoded keys across an adversarial Cartesian grid.
     */
    public function test_ce_r2_03_deterministic_generative_comparison_key_matches_independent_tuple_equality(): void
    {
        $snap = self::snapA();

        // 1. Structure comparison key injectivity and ExpectedStructure <-> StructureNode agreement
        $nodeIds = ['a', 'a|b', 'x|File', 'x', '"q"', 'a\\b', '0', '01', '1', '<none>', 'null', "id\xFF", "id\xFE"];
        $types = [StructureType::File, StructureType::ClassDefinition];
        $ranges = [
            [null, null, null],
            ['src/A.php', 1, 1],
            ['File|src/A.php', 1, 1],
            ['<none>', 1, 1],
            ['src/0', 1, 2],
            ['src/01', 1, 2],
            ["src/\xFF.php", 1, 1],
            ["src/\xFE.php", 1, 1],
        ];

        /** @var list<array{tuple: array{0: string, 1: string, 2: ?string, 3: ?int, 4: ?int}, expectedKey: string, nodeKey: string}> $structSamples */
        $structSamples = [];
        foreach ($nodeIds as $nid) {
            foreach ($types as $type) {
                foreach ($ranges as [$path, $start, $end]) {
                    $exp = new ExpectedStructure($nid, $type, $path, $start, $end);
                    $node = new StructureNode(
                        new StructureRef($snap, $nid),
                        $type,
                        $path !== null ? new SourceRange($snap, $path, $start, $end) : null,
                    );
                    $structSamples[] = [
                        'tuple' => [$nid, $type->name, $path, $start, $end],
                        'expectedKey' => $exp->signature(),
                        'nodeKey' => ExpectedStructure::signatureForNode($node),
                    ];
                }
            }
        }

        $seenStructKeys = [];
        foreach ($structSamples as $sample) {
            // ExpectedStructure::signature() must equal StructureNode key for identical tuple.
            self::assertSame($sample['expectedKey'], $sample['nodeKey']);

            // Every distinct tuple in the grid must produce a unique encoded key (strict injectivity).
            $k = $sample['expectedKey'];
            if (isset($seenStructKeys[$k])) {
                self::assertSame($seenStructKeys[$k], $sample['tuple'], 'Hash/key collision detected between distinct structure tuples!');
            }
            $seenStructKeys[$k] = $sample['tuple'];
        }
        self::assertCount(count($structSamples), $seenStructKeys);

        // 2. Relation comparison key injectivity and ExpectedRelation <-> TypedEdge agreement
        $endpoints = ['a', 'a->b', 'b->c', 'c', 'a|b', '0', '01', 'a\\b', '"x"', "n\xFF", "n\xFE"];
        $relTypes = [RelationType::Contains, RelationType::Calls];
        $sites = [
            [null, null, null],
            ['src/A.php', 1, 1],
            ['src/A.php', 1, 2],
            ['Calls|src/A.php', 1, 1],
            ['<none>', 1, 1],
            ["src/\xFF.php", 1, 1],
        ];

        /** @var array<string, array{0: string, 1: string, 2: string, 3: ?string, 4: ?int, 5: ?int}> $seenRelKeys */
        $seenRelKeys = [];
        $relCount = 0;
        foreach ($endpoints as $srcId) {
            foreach ($endpoints as $dstId) {
                foreach ($relTypes as $relType) {
                    foreach ($sites as [$sitePath, $siteStart, $siteEnd]) {
                        $tuple = [$srcId, $dstId, $relType->name, $sitePath, $siteStart, $siteEnd];
                        $expRel = new ExpectedRelation($srcId, $dstId, $relType, $sitePath, $siteStart, $siteEnd);
                        $edge = new TypedEdge(
                            'e-'.$relCount,
                            new StructureRef($snap, $srcId),
                            new StructureRef($snap, $dstId),
                            $relType,
                            $sitePath !== null ? new SourceRange($snap, $sitePath, $siteStart, $siteEnd) : null,
                        );

                        $expKey = $expRel->signature();
                        $edgeKey = ExpectedRelation::signatureForEdge($edge);
                        self::assertSame($expKey, $edgeKey);

                        if (isset($seenRelKeys[$expKey])) {
                            self::assertSame($seenRelKeys[$expKey], $tuple, 'Hash/key collision detected between distinct relation tuples!');
                        }
                        $seenRelKeys[$expKey] = $tuple;
                        $relCount++;
                    }
                }
            }
        }
        self::assertSame($relCount, count($seenRelKeys));

        // 3. Explicit null vs empty string ("") distinction at both DTO boundary and comparison key encoding layer.
        $nullPathStruct = new ExpectedStructure('n1', StructureType::File, null, null, null);
        $decoded = json_decode($nullPathStruct->signature(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertNull($decoded['logicalPath']);
        self::assertNull($decoded['startLine']);
        self::assertNull($decoded['endLine']);
        self::assertNotSame('', $decoded['logicalPath']);

        $encodeStruct = new ReflectionMethod(ExpectedStructure::class, 'encodeKey');
        $nullKey = $encodeStruct->invoke(null, 'n1', StructureType::File, null, null, null);
        $emptyKey = $encodeStruct->invoke(null, 'n1', StructureType::File, '', null, null);
        self::assertNotSame($nullKey, $emptyKey);

        $encodeRel = new ReflectionMethod(ExpectedRelation::class, 'encodeKey');
        $nullRelKey = $encodeRel->invoke(null, 'a', 'b', RelationType::Contains, null, null, null);
        $emptyRelKey = $encodeRel->invoke(null, 'a', 'b', RelationType::Contains, '', null, null);
        self::assertNotSame($nullRelKey, $emptyRelKey);

        // Blank path "" is still strictly rejected at the DTO constructor boundary.
        $this->expectException(InvalidArgumentException::class);
        new ExpectedStructure('n1', StructureType::File, '', 1, 1);
    }

    /**
     * @return array{0: GraphResult, 1: AnalysisTargetManifest, 2: CoverageReport, 3: ExpectedGraphFixture}
     */
    private static function buildScenario(): array
    {
        $snap = self::snapA();
        $codeA = "<?php\nclass Alpha {\n    public function run(): void {\n        helper();\n    }\n}\n";
        $codeB = "<?php\nfunction helper(): void {}\n";

        $entryA = ManifestFileEntry::fromRawContent($snap, 'src/Alpha.php', $codeA);
        $entryB = ManifestFileEntry::fromRawContent($snap, 'src/Beta.php', $codeB);

        $manifest = new AnalysisTargetManifest(
            $snap,
            [$entryA, $entryB],
            [StructureType::ClassDefinition, StructureType::Method, StructureType::FunctionDefinition],
            [RelationType::Contains, RelationType::Calls],
        );

        $cls = new StructureRef($snap, 'cls:alpha');
        $mRun = new StructureRef($snap, 'm:alpha:run');
        $fnHelper = new StructureRef($snap, 'fn:helper');

        $graph = new GraphResult(
            $snap,
            [
                new StructureNode($cls, StructureType::ClassDefinition, new SourceRange($snap, 'src/Alpha.php', 2, 6, $entryA->contentSha256)),
                new StructureNode($mRun, StructureType::Method, new SourceRange($snap, 'src/Alpha.php', 3, 5, $entryA->contentSha256)),
                new StructureNode($fnHelper, StructureType::FunctionDefinition, new SourceRange($snap, 'src/Beta.php', 2, 2, $entryB->contentSha256)),
            ],
            [
                new TypedEdge('contains-run', $cls, $mRun, RelationType::Contains, null),
                new TypedEdge('call-helper', $mRun, $fnHelper, RelationType::Calls, new SourceRange($snap, 'src/Alpha.php', 4, 4, $entryA->contentSha256)),
            ],
        );

        $coverage = new CoverageReport(
            $snap,
            CoverageClaim::CompleteForDeclaredScope,
            [
                new FileCoverageRecord($snap, 'src/Alpha.php', $entryA->contentSha256, FileAnalysisStatus::Parsed),
                new FileCoverageRecord($snap, 'src/Beta.php', $entryB->contentSha256, FileAnalysisStatus::Parsed),
            ],
            [
                new RelationCoverageRecord($snap, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope),
                new RelationCoverageRecord($snap, RelationType::Calls, RelationCoverageStatus::CoveredForDeclaredScope),
            ],
        );

        $fixture = new ExpectedGraphFixture(
            $snap,
            [
                new ExpectedStructure('cls:alpha', StructureType::ClassDefinition, 'src/Alpha.php', 2, 6),
                new ExpectedStructure('m:alpha:run', StructureType::Method, 'src/Alpha.php', 3, 5),
                new ExpectedStructure('fn:helper', StructureType::FunctionDefinition, 'src/Beta.php', 2, 2),
            ],
            [
                new ExpectedRelation('cls:alpha', 'm:alpha:run', RelationType::Contains),
                new ExpectedRelation('m:alpha:run', 'fn:helper', RelationType::Calls, 'src/Alpha.php', 4, 4),
            ],
            ['src/Alpha.php', 'src/Beta.php'],
            FixtureMatchMode::Full,
        );

        return [$graph, $manifest, $coverage, $fixture];
    }

    private static function snapA(): SnapshotId
    {
        return new SnapshotId('f2-proj', 'imp-1', 'run-1', self::REV_A, '.');
    }
}
