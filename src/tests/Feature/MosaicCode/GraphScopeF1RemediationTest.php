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
use App\MosaicCode\Graph\VerificationSubjectBinding;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class GraphScopeF1RemediationTest extends TestCase
{
    private const REV_A = '1111111111111111111111111111111111111111';

    private const REV_B = '2222222222222222222222222222222222222222';

    // =========================================================================
    // CE-01a / CE-01b: Fixture comparison prerequisites & public factory safety
    // =========================================================================

    public function test_ce01a_foreign_node_range_and_edge_snapshots_never_produce_matched_true(): void
    {
        $snapA = self::snapA();
        $snapB = self::snapB();
        $entryA = ManifestFileEntry::fromRawContent($snapA, 'src/A.php', "<?php\nclass A {}\n");

        $foreignNodeGraph = new GraphResult(
            $snapA,
            [
                new StructureNode(
                    new StructureRef($snapB, 'cls:a'),
                    StructureType::ClassDefinition,
                    new SourceRange($snapB, 'src/A.php', 2, 2, $entryA->contentSha256),
                ),
            ],
            [],
        );

        $manifest = new AnalysisTargetManifest($snapA, [$entryA], [StructureType::ClassDefinition], [RelationType::Calls]);
        $coverage = new CoverageReport(
            $snapA,
            CoverageClaim::CompleteForDeclaredScope,
            [new FileCoverageRecord($snapA, 'src/A.php', $entryA->contentSha256, FileAnalysisStatus::Parsed)],
            [new RelationCoverageRecord($snapA, RelationType::Calls, RelationCoverageStatus::CoveredForDeclaredScope)],
        );
        $fixture = new ExpectedGraphFixture(
            $snapA,
            [new ExpectedStructure('cls:a', StructureType::ClassDefinition, 'src/A.php', 2, 2)],
            [],
            ['src/A.php'],
            FixtureMatchMode::Full,
        );

        // Direct compare() (both with and without manifest) must reject foreign node/range snapshots.
        $directNoManifest = FixtureComparisonResult::compare($foreignNodeGraph, $coverage, $fixture);
        self::assertFalse($directNoManifest->matched);
        self::assertFalse($directNoManifest->fullMatchEstablished);
        self::assertNotEmpty($directNoManifest->violations);
        self::assertContains('snapshot_mismatch', array_map(static fn ($d): string => $d->code, $directNoManifest->violations));

        $directWithManifest = FixtureComparisonResult::compare($foreignNodeGraph, $coverage, $fixture, $manifest);
        self::assertFalse($directWithManifest->matched);
        self::assertFalse($directWithManifest->fullMatchEstablished);

        // Via GraphScopeValidator::validate(), fixtureComparison->matched must also be false!
        $report = (new GraphScopeValidator)->validate($foreignNodeGraph, $manifest, $coverage, $fixture);
        self::assertFalse($report->referenceIntegrityPassed);
        self::assertFalse($report->declaredScopeCoveragePassed);
        self::assertNotNull($report->fixtureComparison);
        self::assertFalse($report->fixtureComparison->matched);
        self::assertFalse($report->fixtureComparison->fullMatchEstablished);
        self::assertNotEmpty($report->fixtureComparison->violations);

        // Foreign edge endpoint and edge call-site snapshots must also fail compare().
        $localCls = new StructureRef($snapA, 'cls:a');
        $foreignEdgeGraph = new GraphResult(
            $snapA,
            [new StructureNode($localCls, StructureType::ClassDefinition, new SourceRange($snapA, 'src/A.php', 2, 2, $entryA->contentSha256))],
            [new TypedEdge('call-foreign', $localCls, new StructureRef($snapB, 'cls:a'), RelationType::Calls, new SourceRange($snapB, 'src/A.php', 2, 2))],
        );
        $edgeFixture = new ExpectedGraphFixture(
            $snapA,
            [new ExpectedStructure('cls:a', StructureType::ClassDefinition, 'src/A.php', 2, 2)],
            [new ExpectedRelation('cls:a', 'cls:a', RelationType::Calls, 'src/A.php', 2, 2)],
            ['src/A.php'],
            FixtureMatchMode::Partial,
        );
        $edgeCmp = FixtureComparisonResult::compare($foreignEdgeGraph, $coverage, $edgeFixture, $manifest);
        self::assertFalse($edgeCmp->matched);
        self::assertFalse($edgeCmp->fullMatchEstablished);
        self::assertContains('snapshot_mismatch', array_map(static fn ($d): string => $d->code, $edgeCmp->violations));
    }

    public function test_ce01b_public_compare_rejects_foreign_failed_truncated_unresolved_and_duplicate_coverage(): void
    {
        $snapA = self::snapA();
        $snapB = self::snapB();
        $sha = hash('sha256', "<?php\n");
        $graph = new GraphResult($snapA, [], []);

        $foreignFailedCoverage = new CoverageReport(
            $snapB,
            CoverageClaim::Failed,
            [
                new FileCoverageRecord($snapA, 'src/A.php', $sha, FileAnalysisStatus::Parsed),
                new FileCoverageRecord($snapA, 'src/A.php', $sha, FileAnalysisStatus::Failed, 'fatal parse error'),
            ],
            [],
            unresolvedReferenceCount: 99,
            truncated: true,
        );

        foreach ([FixtureMatchMode::Full, FixtureMatchMode::Partial] as $mode) {
            $fixture = new ExpectedGraphFixture($snapA, [], [], ['src/A.php'], $mode);
            $cmp = FixtureComparisonResult::compare($graph, $foreignFailedCoverage, $fixture);
            $codes = array_map(static fn ($d): string => $d->code, $cmp->violations);

            self::assertTrue($cmp->snapshot->equals($snapA));
            self::assertFalse($cmp->matched);
            self::assertFalse($cmp->fullMatchEstablished);
            self::assertContains('coverage_snapshot_mismatch', $codes);
            self::assertContains('fixture_prerequisite_failed_coverage', $codes);
            self::assertContains('fixture_prerequisite_truncated_or_unresolved_coverage', $codes);
            self::assertContains('duplicate_file_coverage_record', $codes);
            self::assertContains('fixture_prerequisite_failed_file_coverage', $codes);
        }
    }

    // =========================================================================
    // Section 3: Subject binding prevents cross-graph/manifest/fixture reuse
    // =========================================================================

    public function test_subject_binding_prevents_reusing_verified_result_on_different_graph_manifest_coverage_or_fixture_with_same_snapshot(): void
    {
        [$graph, $manifest, $coverage, $fixture] = self::buildScenario();
        $validator = new GraphScopeValidator;

        $report = $validator->validate($graph, $manifest, $coverage, $fixture);
        self::assertTrue($report->isVerifiedFor($graph, $manifest, $coverage, $fixture));
        self::assertNotNull($report->fixtureComparison);
        self::assertTrue($report->fixtureComparison->isFullMatchFor($graph, $manifest, $coverage, $fixture));
        self::assertTrue($report->fixtureComparison->isMatchedFor($graph, $coverage, $fixture, $manifest));

        // Same SnapshotId, different GraphResult (missing isolated leaf node).
        $otherGraph = new GraphResult(
            $graph->snapshot,
            array_values(array_filter($graph->nodes, static fn (StructureNode $n): bool => $n->reference->nodeId !== 'fn:leaf')),
            $graph->edges,
        );
        self::assertFalse($report->appliesTo($otherGraph, $manifest, $coverage, $fixture));
        self::assertFalse($report->isVerifiedFor($otherGraph, $manifest, $coverage, $fixture));
        self::assertFalse($report->fixtureComparison->appliesTo($otherGraph, $coverage, $fixture, $manifest));
        self::assertFalse($report->fixtureComparison->isFullMatchFor($otherGraph, $manifest, $coverage, $fixture));

        // Same SnapshotId, different AnalysisTargetManifest (extra excluded file).
        $extraExcluded = ManifestFileEntry::fromRawContent($graph->snapshot, 'vendor/Extra.php', "<?php\n", TargetScopeStatus::ExcludedOutOfScope, 'vendor');
        $otherManifest = new AnalysisTargetManifest(
            $manifest->snapshot,
            [...$manifest->files, $extraExcluded],
            $manifest->declaredStructureTypes,
            $manifest->declaredRelationTypes,
        );
        self::assertFalse($report->appliesTo($graph, $otherManifest, $coverage, $fixture));
        self::assertFalse($report->isVerifiedFor($graph, $otherManifest, $coverage, $fixture));
        self::assertFalse($report->fixtureComparison->isFullMatchFor($graph, $otherManifest, $coverage, $fixture));

        // Same SnapshotId, different CoverageReport (diagnostic added).
        $otherCoverage = new CoverageReport(
            $coverage->snapshot,
            $coverage->claimedStatus,
            $coverage->fileRecords,
            $coverage->relationRecords,
            $coverage->unresolvedReferenceCount,
            $coverage->truncated,
            ['additional note'],
        );
        self::assertFalse($report->appliesTo($graph, $manifest, $otherCoverage, $fixture));

        // Same SnapshotId, different FixtureMatchMode (Partial instead of Full).
        $partialSameItems = new ExpectedGraphFixture(
            $fixture->snapshot,
            $fixture->structures,
            $fixture->relations,
            $fixture->expectedParsedPaths,
            FixtureMatchMode::Partial,
        );
        self::assertFalse($report->appliesTo($graph, $manifest, $coverage, $partialSameItems));
        self::assertFalse($report->appliesTo($graph, $manifest, $coverage, null));
        self::assertFalse($report->fixtureComparison->appliesTo($graph, $coverage, $partialSameItems, $manifest));

        // VerificationSubjectBinding constructor is private and handles non-UTF-8 bytes injectively.
        $bindingCtor = (new ReflectionClass(VerificationSubjectBinding::class))->getConstructor();
        self::assertNotNull($bindingCtor);
        self::assertTrue($bindingCtor->isPrivate());

        $snap = self::snapA();
        $g1 = new GraphResult($snap, [new StructureNode(new StructureRef($snap, 'n'), StructureType::File, new SourceRange($snap, "src/\xFF.php", 1, 1))], []);
        $g2 = new GraphResult($snap, [new StructureNode(new StructureRef($snap, 'n'), StructureType::File, new SourceRange($snap, "src/\xFE.php", 1, 1))], []);
        $b1 = VerificationSubjectBinding::forValidation($g1, null, $coverage, null);
        $b2 = VerificationSubjectBinding::forValidation($g2, null, $coverage, null);
        self::assertNotSame($b1->graphDigest, $b2->graphDigest);
        self::assertFalse($b1->equals($b2));
    }

    // =========================================================================
    // CE-02: Partial vs Full fixture reconciliation & missing expectation checks
    // =========================================================================

    public function test_ce02_full_fixture_detects_single_deleted_or_emptied_expected_parsed_paths(): void
    {
        [$graph, $manifest, $coverage, $fixture] = self::buildScenario();
        $validator = new GraphScopeValidator;

        // 1. Delete 1 expected parsed path ('src/B.php').
        $oneMissing = new ExpectedGraphFixture(
            $fixture->snapshot,
            $fixture->structures,
            $fixture->relations,
            ['src/A.php'],
            FixtureMatchMode::Full,
        );
        $r1 = $validator->validate($graph, $manifest, $coverage, $oneMissing);
        self::assertFalse($r1->declaredScopeCoveragePassed);
        self::assertSame(CoverageVerdict::Failed, $r1->coverageVerdict);
        self::assertNotNull($r1->fixtureComparison);
        self::assertFalse($r1->fixtureComparison->matched);
        self::assertFalse($r1->fixtureComparison->fullMatchEstablished);
        self::assertSame(['src/B.php'], $r1->fixtureComparison->unexpectedParsedPaths);
        self::assertContains('unexpected_parsed_file', $r1->violationCodes());
        self::assertContains('missing_expected_scope_file', $r1->violationCodes());

        // 2. Empty expectedParsedPaths=[].
        $emptied = new ExpectedGraphFixture(
            $fixture->snapshot,
            $fixture->structures,
            $fixture->relations,
            [],
            FixtureMatchMode::Full,
        );
        $r2 = $validator->validate($graph, $manifest, $coverage, $emptied);
        self::assertFalse($r2->declaredScopeCoveragePassed);
        self::assertNotNull($r2->fixtureComparison);
        self::assertFalse($r2->fixtureComparison->matched);
        self::assertFalse($r2->fixtureComparison->fullMatchEstablished);
        self::assertCount(2, $r2->fixtureComparison->unexpectedParsedPaths);
        self::assertContains('unexpected_parsed_file', $r2->violationCodes());
        self::assertContains('missing_expected_scope_file', $r2->violationCodes());

        // 3. Duplicate expectedParsedPaths entry.
        $duplicated = new ExpectedGraphFixture(
            $fixture->snapshot,
            $fixture->structures,
            $fixture->relations,
            ['src/A.php', 'src/A.php', 'src/B.php'],
            FixtureMatchMode::Full,
        );
        $r3 = $validator->validate($graph, $manifest, $coverage, $duplicated);
        self::assertFalse($r3->declaredScopeCoveragePassed);
        self::assertContains('duplicate_expected_parsed_file', $r3->violationCodes());
    }

    public function test_ce02_distinguishes_partial_fixture_empty_partial_legitimately_empty_full_and_missing_independent_scope(): void
    {
        [$graph, $manifest, $coverage, $fixture] = self::buildScenario();
        $validator = new GraphScopeValidator;

        // 1. Intentionally limited Partial fixture: subset holds -> matched=true, fullMatchEstablished=false!
        $partialSubset = new ExpectedGraphFixture(
            $fixture->snapshot,
            [$fixture->structures[0]],
            [$fixture->relations[0]],
            ['src/A.php'],
            FixtureMatchMode::Partial,
        );
        $rPartial = $validator->validate($graph, $manifest, $coverage, $partialSubset);
        self::assertTrue($rPartial->isVerifiedForDeclaredScope());
        self::assertNotNull($rPartial->fixtureComparison);
        self::assertSame(FixtureMatchMode::Partial, $rPartial->fixtureComparison->appliedMatchMode);
        self::assertTrue($rPartial->fixtureComparison->matched);
        self::assertFalse($rPartial->fixtureComparison->fullMatchEstablished);
        self::assertFalse($rPartial->realCodeExtractionCompletenessProven);

        // 2. Empty expectation set in Partial mode -> NEVER treated as full match!
        $emptyPartial = new ExpectedGraphFixture($fixture->snapshot, [], [], [], FixtureMatchMode::Partial);
        $rEmptyPartial = $validator->validate($graph, $manifest, $coverage, $emptyPartial);
        self::assertNotNull($rEmptyPartial->fixtureComparison);
        self::assertSame(FixtureMatchMode::Partial, $rEmptyPartial->fixtureComparison->appliedMatchMode);
        self::assertTrue($rEmptyPartial->fixtureComparison->matched);
        self::assertFalse($rEmptyPartial->fixtureComparison->fullMatchEstablished);

        // 3. Partial fixture with a missing expected structure must fail.
        $partialMissing = new ExpectedGraphFixture(
            $fixture->snapshot,
            [new ExpectedStructure('cls:nonexistent', StructureType::ClassDefinition, 'src/A.php', 1, 1)],
            [],
            ['src/A.php'],
            FixtureMatchMode::Partial,
        );
        $rPartialMissing = $validator->validate($graph, $manifest, $coverage, $partialMissing);
        self::assertFalse($rPartialMissing->declaredScopeCoveragePassed);
        self::assertNotNull($rPartialMissing->fixtureComparison);
        self::assertFalse($rPartialMissing->fixtureComparison->matched);
        self::assertContains('missing_expected_structure', $rPartialMissing->violationCodes());

        // 4a. Legitimately empty Full fixture (1 InScope empty file, 0 nodes/edges).
        $snap = self::snapA();
        $emptyFile = ManifestFileEntry::fromRawContent($snap, 'src/Empty.php', '');
        $emptyManifest = new AnalysisTargetManifest($snap, [$emptyFile], [StructureType::File], []);
        $emptyCov = new CoverageReport(
            $snap,
            CoverageClaim::CompleteForDeclaredScope,
            [new FileCoverageRecord($snap, 'src/Empty.php', $emptyFile->contentSha256, FileAnalysisStatus::Parsed)],
            [],
        );
        $emptyFullFixture = new ExpectedGraphFixture($snap, [], [], ['src/Empty.php'], FixtureMatchMode::Full);
        $rLegitEmpty = $validator->validate(new GraphResult($snap, [], []), $emptyManifest, $emptyCov, $emptyFullFixture);
        self::assertTrue($rLegitEmpty->isVerifiedForDeclaredScope());
        self::assertNotNull($rLegitEmpty->fixtureComparison);
        self::assertTrue($rLegitEmpty->fixtureComparison->matched);
        self::assertTrue($rLegitEmpty->fixtureComparison->fullMatchEstablished);
        self::assertFalse($rLegitEmpty->realCodeExtractionCompletenessProven);

        // 4b. Legitimately empty Full fixture over 0-InScope manifest (only ExcludedOutOfScope + Partial claim).
        $exclOnly = ManifestFileEntry::fromRawContent($snap, 'vendor/V.php', "<?php\n", TargetScopeStatus::ExcludedOutOfScope, 'vendor', PathIdentityStatus::ResolvedUnique);
        $zeroScopeManifest = new AnalysisTargetManifest($snap, [$exclOnly], [StructureType::File], []);
        $zeroScopeCov = new CoverageReport(
            $snap,
            CoverageClaim::Partial,
            [new FileCoverageRecord($snap, 'vendor/V.php', $exclOnly->contentSha256, FileAnalysisStatus::Excluded, 'vendor')],
            [],
        );
        $zeroScopeFullFixture = new ExpectedGraphFixture($snap, [], [], [], FixtureMatchMode::Full);
        $rZeroScope = $validator->validate(new GraphResult($snap, [], []), $zeroScopeManifest, $zeroScopeCov, $zeroScopeFullFixture);
        self::assertSame(CoverageVerdict::Partial, $rZeroScope->coverageVerdict);
        self::assertFalse($rZeroScope->declaredScopeCoveragePassed);
        self::assertNotNull($rZeroScope->fixtureComparison);
        self::assertTrue($rZeroScope->fixtureComparison->matched);
        self::assertTrue($rZeroScope->fixtureComparison->fullMatchEstablished);

        // 5. No independent expected scope (manifest === null): Full mode MUST fail; Partial mode has fullMatchEstablished=false.
        $noScopeFull = FixtureComparisonResult::compare($graph, $coverage, $fixture, null);
        self::assertFalse($noScopeFull->hasIndependentExpectedScope);
        self::assertFalse($noScopeFull->matched);
        self::assertFalse($noScopeFull->fullMatchEstablished);
        self::assertContains('missing_independent_expected_scope', array_map(static fn ($d): string => $d->code, $noScopeFull->violations));

        $noScopePartial = FixtureComparisonResult::compare($graph, $coverage, $partialSubset, null);
        self::assertFalse($noScopePartial->hasIndependentExpectedScope);
        self::assertTrue($noScopePartial->matched);
        self::assertFalse($noScopePartial->fullMatchEstablished);
    }

    // =========================================================================
    // CE-03: ExcludedOutOfScope cannot hide PathIdentityStatus::Indeterminate
    // =========================================================================

    public function test_ce03_indeterminate_path_identity_on_excluded_entry_blocks_coverage_while_resolved_excluded_passes(): void
    {
        $snap = self::snapA();
        $inScope = ManifestFileEntry::fromRawContent(
            $snap,
            'src/App.php',
            "<?php\n",
            TargetScopeStatus::InScope,
            null,
            PathIdentityStatus::ResolvedUnique,
        );
        $excludedIndeterminate = ManifestFileEntry::fromRawContent(
            $snap,
            'vendor/UnresolvedLink.php',
            "<?php\n",
            TargetScopeStatus::ExcludedOutOfScope,
            'unresolved symlink',
            PathIdentityStatus::Indeterminate,
        );
        $excludedResolved = ManifestFileEntry::fromRawContent(
            $snap,
            'vendor/Lib.php',
            "<?php\n",
            TargetScopeStatus::ExcludedOutOfScope,
            'third-party package',
            PathIdentityStatus::ResolvedUnique,
        );

        $validator = new GraphScopeValidator;
        $graph = new GraphResult($snap, [], []);

        // ExcludedOutOfScope + Indeterminate MUST fail and block DeclaredScopeCovered.
        $badManifest = new AnalysisTargetManifest($snap, [$inScope, $excludedIndeterminate], [StructureType::File], []);
        $badCov = new CoverageReport(
            $snap,
            CoverageClaim::CompleteForDeclaredScope,
            [
                new FileCoverageRecord($snap, 'src/App.php', $inScope->contentSha256, FileAnalysisStatus::Parsed),
                new FileCoverageRecord($snap, 'vendor/UnresolvedLink.php', $excludedIndeterminate->contentSha256, FileAnalysisStatus::Excluded, 'unresolved symlink'),
            ],
            [],
        );
        $badReport = $validator->validate($graph, $badManifest, $badCov);
        self::assertFalse($badReport->manifestInternallyConsistent);
        self::assertFalse($badReport->declaredScopeCoveragePassed);
        self::assertSame(CoverageVerdict::Failed, $badReport->coverageVerdict);
        self::assertContains('indeterminate_path_identity', $badReport->violationCodes());
        self::assertContains('unfounded_completeness_claim', $badReport->violationCodes());

        // Legitimate ExcludedOutOfScope + ResolvedUnique MUST pass!
        $goodManifest = new AnalysisTargetManifest($snap, [$inScope, $excludedResolved], [StructureType::File], []);
        $goodCov = new CoverageReport(
            $snap,
            CoverageClaim::CompleteForDeclaredScope,
            [
                new FileCoverageRecord($snap, 'src/App.php', $inScope->contentSha256, FileAnalysisStatus::Parsed),
                new FileCoverageRecord($snap, 'vendor/Lib.php', $excludedResolved->contentSha256, FileAnalysisStatus::Excluded, 'third-party package'),
            ],
            [],
        );
        $goodReport = $validator->validate($graph, $goodManifest, $goodCov);
        self::assertTrue($goodReport->isVerifiedForDeclaredScope());
        self::assertSame(CoverageVerdict::DeclaredScopeCovered, $goodReport->coverageVerdict);
    }

    /**
     * @return array{0: GraphResult, 1: AnalysisTargetManifest, 2: CoverageReport, 3: ExpectedGraphFixture}
     */
    private static function buildScenario(): array
    {
        $snap = self::snapA();
        $codeA = "<?php\nclass Main {\n    public function go(): void {\n        work();\n        work();\n    }\n}\n";
        $codeB = "<?php\nfunction work(): void {}\n// comment\nfunction leaf(): void {}\n";

        $entryA = ManifestFileEntry::fromRawContent($snap, 'src/A.php', $codeA);
        $entryB = ManifestFileEntry::fromRawContent($snap, 'src/B.php', $codeB);

        $manifest = new AnalysisTargetManifest(
            $snap,
            [$entryA, $entryB],
            [StructureType::ClassDefinition, StructureType::Method, StructureType::FunctionDefinition],
            [RelationType::Contains, RelationType::Calls],
        );

        $cls = new StructureRef($snap, 'cls:main');
        $mGo = new StructureRef($snap, 'm:main:go');
        $fnWork = new StructureRef($snap, 'fn:work');
        $fnLeaf = new StructureRef($snap, 'fn:leaf');

        $graph = new GraphResult(
            $snap,
            [
                new StructureNode($cls, StructureType::ClassDefinition, new SourceRange($snap, 'src/A.php', 2, 7, $entryA->contentSha256)),
                new StructureNode($mGo, StructureType::Method, new SourceRange($snap, 'src/A.php', 3, 6, $entryA->contentSha256)),
                new StructureNode($fnWork, StructureType::FunctionDefinition, new SourceRange($snap, 'src/B.php', 2, 2, $entryB->contentSha256)),
                new StructureNode($fnLeaf, StructureType::FunctionDefinition, new SourceRange($snap, 'src/B.php', 4, 4, $entryB->contentSha256)),
            ],
            [
                new TypedEdge('contains-go', $cls, $mGo, RelationType::Contains, null),
                new TypedEdge('call-a', $mGo, $fnWork, RelationType::Calls, new SourceRange($snap, 'src/A.php', 4, 4, $entryA->contentSha256)),
                new TypedEdge('call-b', $mGo, $fnWork, RelationType::Calls, new SourceRange($snap, 'src/A.php', 5, 5, $entryA->contentSha256)),
            ],
        );

        $coverage = new CoverageReport(
            $snap,
            CoverageClaim::CompleteForDeclaredScope,
            [
                new FileCoverageRecord($snap, 'src/A.php', $entryA->contentSha256, FileAnalysisStatus::Parsed),
                new FileCoverageRecord($snap, 'src/B.php', $entryB->contentSha256, FileAnalysisStatus::Parsed),
            ],
            [
                new RelationCoverageRecord($snap, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope),
                new RelationCoverageRecord($snap, RelationType::Calls, RelationCoverageStatus::CoveredForDeclaredScope),
            ],
        );

        $fixture = new ExpectedGraphFixture(
            $snap,
            [
                new ExpectedStructure('cls:main', StructureType::ClassDefinition, 'src/A.php', 2, 7),
                new ExpectedStructure('m:main:go', StructureType::Method, 'src/A.php', 3, 6),
                new ExpectedStructure('fn:work', StructureType::FunctionDefinition, 'src/B.php', 2, 2),
                new ExpectedStructure('fn:leaf', StructureType::FunctionDefinition, 'src/B.php', 4, 4),
            ],
            [
                new ExpectedRelation('cls:main', 'm:main:go', RelationType::Contains),
                new ExpectedRelation('m:main:go', 'fn:work', RelationType::Calls, 'src/A.php', 4, 4),
                new ExpectedRelation('m:main:go', 'fn:work', RelationType::Calls, 'src/A.php', 5, 5),
            ],
            ['src/A.php', 'src/B.php'],
            FixtureMatchMode::Full,
        );

        return [$graph, $manifest, $coverage, $fixture];
    }

    private static function snapA(): SnapshotId
    {
        return new SnapshotId('f1-proj', 'imp-1', 'run-1', self::REV_A, '.');
    }

    private static function snapB(): SnapshotId
    {
        return new SnapshotId('f1-proj', 'imp-1', 'run-1', self::REV_B, '.');
    }
}
