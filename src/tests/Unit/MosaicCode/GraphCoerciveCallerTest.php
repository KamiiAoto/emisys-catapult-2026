<?php

// Deliberately omit declare(strict_types=1) to verify that coercive PHP callers
// cannot bypass G1-P02-B input validation boundaries.

namespace Tests\Unit\MosaicCode;

use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\CoverageClaim;
use App\MosaicCode\Graph\CoverageReport;
use App\MosaicCode\Graph\ExpectedGraphFixture;
use App\MosaicCode\Graph\ExpectedRelation;
use App\MosaicCode\Graph\ExpectedStructure;
use App\MosaicCode\Graph\FileAnalysisStatus;
use App\MosaicCode\Graph\FileCoverageRecord;
use App\MosaicCode\Graph\FixtureComparisonResult;
use App\MosaicCode\Graph\GraphDiagnostic;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\GraphScopeValidator;
use App\MosaicCode\Graph\ManifestFileEntry;
use App\MosaicCode\Graph\RelationCoverageRecord;
use App\MosaicCode\Graph\RelationCoverageStatus;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\SourceRange;
use App\MosaicCode\Graph\StructureType;
use App\MosaicCode\Graph\TargetScopeStatus;
use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GraphCoerciveCallerTest extends TestCase
{
    private const REVISION = '0123456789abcdef0123456789abcdef01234567';

    private const VALID_SHA = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';

    #[DataProvider('invalidCoerciveInputsProvider')]
    public function test_coercive_caller_cannot_bypass_g1_p02_b_type_boundaries(Closure $factory): void
    {
        $this->expectException(InvalidArgumentException::class);

        $factory();
    }

    /**
     * @return array<string, array{0: Closure}>
     */
    public static function invalidCoerciveInputsProvider(): array
    {
        $snapshot = new SnapshotId('emisys-demo', 'import-1', 'run-1', self::REVISION, '.');
        $validEntry = new ManifestFileEntry($snapshot, 'src/App.php', self::VALID_SHA, 10);
        $validFileRec = new FileCoverageRecord($snapshot, 'src/App.php', self::VALID_SHA, FileAnalysisStatus::Parsed);
        $validRelRec = new RelationCoverageRecord($snapshot, RelationType::Calls, RelationCoverageStatus::CoveredForDeclaredScope);
        $validManifest = new AnalysisTargetManifest($snapshot, [$validEntry], [StructureType::File], [RelationType::Calls]);
        $validCoverage = new CoverageReport($snapshot, CoverageClaim::CompleteForDeclaredScope, [$validFileRec], [$validRelRec]);
        $validGraph = new GraphResult($snapshot, [], []);

        return [
            'SourceRange uppercase sha256 rejected' => [
                static fn () => new SourceRange($snapshot, 'src/App.php', 1, 2, strtoupper(self::VALID_SHA)),
            ],
            'SourceRange short sha256 rejected' => [
                static fn () => new SourceRange($snapshot, 'src/App.php', 1, 2, 'abcd'),
            ],
            'SourceRange numeric sha256 rejected' => [
                static fn () => new SourceRange($snapshot, 'src/App.php', 1, 2, 12345),
            ],
            'ManifestFileEntry string lineCount rejected' => [
                static fn () => new ManifestFileEntry($snapshot, 'src/App.php', self::VALID_SHA, '10'),
            ],
            'ManifestFileEntry float lineCount rejected' => [
                static fn () => new ManifestFileEntry($snapshot, 'src/App.php', self::VALID_SHA, 10.0),
            ],
            'ManifestFileEntry negative lineCount rejected' => [
                static fn () => new ManifestFileEntry($snapshot, 'src/App.php', self::VALID_SHA, -1),
            ],
            'ManifestFileEntry excluded without reason rejected' => [
                static fn () => new ManifestFileEntry($snapshot, 'vendor/A.php', self::VALID_SHA, 1, TargetScopeStatus::ExcludedOutOfScope, null),
            ],
            'ManifestFileEntry in-scope with exclusionReason rejected' => [
                static fn () => new ManifestFileEntry($snapshot, 'src/A.php', self::VALID_SHA, 1, TargetScopeStatus::InScope, 'should not exist'),
            ],
            'ManifestFileEntry invalid scopeStatus rejected' => [
                static fn () => new ManifestFileEntry($snapshot, 'src/A.php', self::VALID_SHA, 1, 'in_scope'),
            ],
            'ManifestFileEntry invalid pathIdentityStatus rejected' => [
                static fn () => new ManifestFileEntry($snapshot, 'src/A.php', self::VALID_SHA, 1, TargetScopeStatus::InScope, null, 'logical_fixture_only'),
            ],
            'ManifestFileEntry::fromRawContent non-string rawBytes rejected' => [
                static fn () => ManifestFileEntry::fromRawContent($snapshot, 'src/A.php', 12345),
            ],
            'AnalysisTargetManifest non-bool externallyAuthenticated int rejected' => [
                static fn () => new AnalysisTargetManifest($snapshot, [$validEntry], [StructureType::File], [RelationType::Calls], 1),
            ],
            'AnalysisTargetManifest non-bool externallyAuthenticated string rejected' => [
                static fn () => new AnalysisTargetManifest($snapshot, [$validEntry], [StructureType::File], [RelationType::Calls], 'false'),
            ],
            'AnalysisTargetManifest associative files map rejected' => [
                // @phpstan-ignore argument.type (intentional associative array input for coercive caller test)
                static fn () => new AnalysisTargetManifest($snapshot, ['a' => $validEntry], [StructureType::File], [RelationType::Calls]),
            ],
            'AnalysisTargetManifest non-enum structureType rejected' => [
                // @phpstan-ignore argument.type (intentional non-enum list element for coercive caller test)
                static fn () => new AnalysisTargetManifest($snapshot, [$validEntry], ['File'], [RelationType::Calls]),
            ],
            'FileCoverageRecord failed without diagnosticReason rejected' => [
                static fn () => new FileCoverageRecord($snapshot, 'src/App.php', self::VALID_SHA, FileAnalysisStatus::Failed, null),
            ],
            'FileCoverageRecord unanalyzed with blank diagnosticReason rejected' => [
                static fn () => new FileCoverageRecord($snapshot, 'src/App.php', self::VALID_SHA, FileAnalysisStatus::Unanalyzed, '   '),
            ],
            'FileCoverageRecord invalid sha256 rejected' => [
                static fn () => new FileCoverageRecord($snapshot, 'src/App.php', 'not-a-hash', FileAnalysisStatus::Parsed),
            ],
            'RelationCoverageRecord numeric string unresolvedReferenceCount rejected' => [
                static fn () => new RelationCoverageRecord($snapshot, RelationType::Calls, RelationCoverageStatus::Partial, '0', false),
            ],
            'RelationCoverageRecord int truncated rejected' => [
                static fn () => new RelationCoverageRecord($snapshot, RelationType::Calls, RelationCoverageStatus::Partial, 0, 1),
            ],
            'CoverageReport string unresolvedReferenceCount rejected' => [
                static fn () => new CoverageReport($snapshot, CoverageClaim::Partial, [$validFileRec], [$validRelRec], '2', false),
            ],
            'CoverageReport int truncated rejected' => [
                static fn () => new CoverageReport($snapshot, CoverageClaim::Partial, [$validFileRec], [$validRelRec], 0, 0),
            ],
            'CoverageReport non-string diagnostic entry rejected' => [
                // @phpstan-ignore argument.type (intentional non-string list element for coercive caller test)
                static fn () => new CoverageReport($snapshot, CoverageClaim::Partial, [$validFileRec], [$validRelRec], 0, false, [123]),
            ],
            'ExpectedStructure string startLine rejected' => [
                static fn () => new ExpectedStructure('n1', StructureType::ClassDefinition, 'src/App.php', '1', 2),
            ],
            'ExpectedStructure path without lines rejected' => [
                static fn () => new ExpectedStructure('n1', StructureType::ClassDefinition, 'src/App.php', null, null),
            ],
            'ExpectedRelation descending lines rejected' => [
                static fn () => new ExpectedRelation('n1', 'n2', RelationType::Calls, 'src/App.php', 5, 3),
            ],
            'ExpectedGraphFixture non-list expectedParsedPaths rejected' => [
                // @phpstan-ignore argument.type (intentional associative array input for coercive caller test)
                static fn () => new ExpectedGraphFixture($snapshot, [], [], ['k' => 'src/App.php']),
            ],
            'ExpectedGraphFixture string matchMode rejected' => [
                static fn () => new ExpectedGraphFixture($snapshot, [], [], [], 'full'),
            ],
            'ExpectedGraphFixture int matchMode rejected' => [
                static fn () => new ExpectedGraphFixture($snapshot, [], [], [], 1),
            ],
            'GraphDiagnostic numeric code rejected' => [
                static fn () => new GraphDiagnostic(123, 'path', 'message'),
            ],
            'GraphScopeValidator non-GraphResult rejected' => [
                static fn () => (new GraphScopeValidator)->validate('not-a-graph', $validManifest, $validCoverage),
            ],
            'GraphScopeValidator non-Manifest rejected' => [
                static fn () => (new GraphScopeValidator)->validate($validGraph, 'not-a-manifest', $validCoverage),
            ],
            'GraphScopeValidator non-CoverageReport rejected' => [
                static fn () => (new GraphScopeValidator)->validate($validGraph, $validManifest, 'not-a-coverage'),
            ],
            'GraphScopeValidator non-ExpectedGraphFixture rejected' => [
                static fn () => (new GraphScopeValidator)->validate($validGraph, $validManifest, $validCoverage, 'not-a-fixture'),
            ],
            'FixtureComparisonResult non-Fixture rejected' => [
                static fn () => FixtureComparisonResult::compare($validGraph, $validCoverage, 'bad'),
            ],
            'FixtureComparisonResult non-Manifest rejected' => [
                static fn () => FixtureComparisonResult::compare($validGraph, $validCoverage, new ExpectedGraphFixture($snapshot, [], [], []), 'not-a-manifest'),
            ],
        ];
    }
}
