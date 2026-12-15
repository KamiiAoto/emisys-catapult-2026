<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Graph\CoverageVerdict;
use App\MosaicCode\Graph\ExpectedGraphFixture;
use App\MosaicCode\Graph\ExpectedRelation;
use App\MosaicCode\Graph\ExpectedStructure;
use App\MosaicCode\Graph\Extractor\PhpProjectGraphExtractor;
use App\MosaicCode\Graph\FileAnalysisStatus;
use App\MosaicCode\Graph\FixtureMatchMode;
use App\MosaicCode\Graph\GraphScopeValidator;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\StructureType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Independent real-code verification over all 4 C4 reservation-app versions
 * (marked, unmarked, fixed, refactored).
 *
 * Expected structures, relations, and 1-based line ranges are authored independently
 * from the fixed C4 PHP files at develop commit 53eb9cc83a57a3f02e2576c1f8accf26cf192f2b.
 */
final class C4RealCodeExtractionTest extends TestCase
{
    private const BASE_REVISION = '53eb9cc83a57a3f02e2576c1f8accf26cf192f2b';

    /**
     * @param  list<ExpectedStructure>  $expectedStructures
     * @param  list<ExpectedRelation>  $expectedRelations
     */
    #[DataProvider('c4VariantsProvider')]
    public function test_c4_variant_matches_independently_authored_structures_relations_and_exclusions(
        string $variant,
        array $expectedStructures,
        array $expectedRelations,
        int $expectedUnresolvedCount,
    ): void {
        $extractor = new PhpProjectGraphExtractor;
        $baseRoot = dirname(__DIR__, 3);
        $relDir = "samples/reservation-app/{$variant}";
        $snapshot = new SnapshotId(
            'sample-reservation-app',
            "imp-{$variant}",
            "run-{$variant}",
            self::BASE_REVISION.":{$variant}",
            $relDir,
        );

        $result = $extractor->extractFromDirectory($baseRoot, $relDir, $snapshot);

        // Level A passes; Level B is honestly Partial due to external PHP builtins / DateTimeImmutable.
        self::assertTrue($result->verificationReport->referenceIntegrityPassed);
        self::assertSame([], $result->verificationReport->allViolations);
        self::assertSame(CoverageVerdict::Partial, $result->verificationReport->coverageVerdict);
        self::assertFalse($result->verificationReport->declaredScopeCoveragePassed);
        self::assertFalse($result->verificationReport->realCodeExtractionCompletenessProven);
        self::assertFalse($result->verificationReport->manifestAuthenticityVerified);
        self::assertFalse($result->truncated);

        // Exactly 4 PHP files parsed, 0 failed, and 3 non-PHP files (SQL/JS/Blade) explicitly excluded.
        self::assertSame(4, $result->parsedFileCount());
        self::assertSame(0, $result->failedFileCount());
        self::assertSame(3, $result->excludedFileCount());

        $excludedByPath = [];
        foreach ($result->coverageReport->fileRecords as $record) {
            if ($record->status === FileAnalysisStatus::Excluded) {
                $excludedByPath[$record->logicalPath] = $record->diagnosticReason;
            }
        }
        self::assertSame('non_php_sql_out_of_scope', $excludedByPath['database/schema.sql'] ?? null);
        self::assertSame('non_php_frontend_out_of_scope', $excludedByPath['public/reserve.js'] ?? null);
        self::assertSame('non_php_blade_out_of_scope', $excludedByPath['resources/views/complete.blade.php'] ?? null);

        // Independent exact structure & relation tuple check (all 4 files, classes, methods, CONTAINS, CALLS).
        $actualStructures = [];
        foreach ($result->graph->nodes as $node) {
            $actualStructures[] = sprintf(
                '%s|%s|%s|%s|%s',
                $node->reference->nodeId,
                $node->type->name,
                $node->source !== null ? $node->source->path : '<none>',
                $node->source !== null ? (string) $node->source->startLine : '<none>',
                $node->source !== null ? (string) $node->source->endLine : '<none>',
            );
        }
        $expectedStructureTuples = array_map(
            static fn (ExpectedStructure $s): string => sprintf(
                '%s|%s|%s|%s|%s',
                $s->nodeId,
                $s->type->name,
                $s->logicalPath ?? '<none>',
                $s->startLine !== null ? (string) $s->startLine : '<none>',
                $s->endLine !== null ? (string) $s->endLine : '<none>',
            ),
            $expectedStructures,
        );
        sort($actualStructures);
        sort($expectedStructureTuples);
        self::assertSame($expectedStructureTuples, $actualStructures);

        $actualRelations = [];
        foreach ($result->graph->edges as $edge) {
            $actualRelations[] = sprintf(
                '%s->%s|%s|%s|%s|%s',
                $edge->source->nodeId,
                $edge->target->nodeId,
                $edge->type->name,
                $edge->site !== null ? $edge->site->path : '<none>',
                $edge->site !== null ? (string) $edge->site->startLine : '<none>',
                $edge->site !== null ? (string) $edge->site->endLine : '<none>',
            );
        }
        $expectedRelationTuples = array_map(
            static fn (ExpectedRelation $r): string => sprintf(
                '%s->%s|%s|%s|%s|%s',
                $r->sourceNodeId,
                $r->targetNodeId,
                $r->type->name,
                $r->sitePath ?? '<none>',
                $r->siteStartLine !== null ? (string) $r->siteStartLine : '<none>',
                $r->siteEndLine !== null ? (string) $r->siteEndLine : '<none>',
            ),
            $expectedRelations,
        );
        sort($actualRelations);
        sort($expectedRelationTuples);
        self::assertSame($expectedRelationTuples, $actualRelations);

        // Unresolved external PHP builtin / DateTimeImmutable calls are recorded, never guessed.
        self::assertCount($expectedUnresolvedCount, $result->unresolvedReferences);

        // Deterministic reproducibility: second run yields identical JSON and identical VerificationSubjectBinding.
        $second = $extractor->extractFromDirectory($baseRoot, $relDir, $snapshot);
        self::assertSame($result->manifestSha256, $second->manifestSha256);
        self::assertSame($result->toArray(), $second->toArray());
        self::assertTrue($result->verificationReport->subject->equals($second->verificationReport->subject));

        // Partial ExpectedGraphFixture verification through GraphScopeValidator fails when unresolved > 0
        // (audited G1-P02-B-F2 contract: unresolved references always prevent FixtureComparisonResult::matched=true).
        $partialFixture = new ExpectedGraphFixture(
            $snapshot,
            $expectedStructures,
            $expectedRelations,
            ['app/CancellationPolicy.php', 'app/PriceCalculator.php', 'app/Reservation.php', 'app/ReservationRules.php'],
            FixtureMatchMode::Partial,
        );
        $reconciled = (new GraphScopeValidator)->validate(
            $result->graph,
            $result->manifest,
            $result->coverageReport,
            $partialFixture,
        );
        self::assertNotNull($reconciled->fixtureComparison);
        self::assertSame([], $reconciled->fixtureComparison->missingStructures);
        self::assertSame([], $reconciled->fixtureComparison->unexpectedStructures);
        self::assertSame([], $reconciled->fixtureComparison->missingRelations);
        self::assertSame([], $reconciled->fixtureComparison->unexpectedRelations);
        self::assertSame([], $reconciled->fixtureComparison->missingParsedPaths);
        self::assertFalse($reconciled->fixtureComparison->matched);
        self::assertFalse($reconciled->realCodeExtractionCompletenessProven);
    }

    public function test_q001_differences_across_four_c4_versions_preserve_separate_snapshots_ranges_and_hashes(): void
    {
        $extractor = new PhpProjectGraphExtractor;
        $baseRoot = dirname(__DIR__, 3);
        $results = [];

        foreach (['marked', 'unmarked', 'fixed', 'refactored'] as $variant) {
            $relDir = "samples/reservation-app/{$variant}";
            $snap = new SnapshotId('sample-reservation-app', "imp-{$variant}", 'run-1', self::BASE_REVISION.":{$variant}", $relDir);
            $results[$variant] = $extractor->extractFromDirectory($baseRoot, $relDir, $snap);
        }

        // All 4 versions have distinct manifest SHA-256 and distinct ReservationRules.php raw hashes.
        $manifestHashes = array_map(static fn ($r): string => $r->manifestSha256, $results);
        self::assertCount(4, array_unique($manifestHashes));

        $rulesHashes = [];
        $errorsStartLines = [];
        foreach ($results as $variant => $r) {
            foreach ($r->graph->nodes as $node) {
                if ($node->reference->nodeId === 'method:Sample\\ReservationApp\\ReservationRules::errors') {
                    self::assertNotNull($node->source);
                    $errorsStartLines[$variant] = $node->source->startLine;
                    $rulesHashes[$variant] = $node->source->contentSha256;
                }
            }
        }

        // marked: 31, unmarked: 27, fixed: 27 (same line, different hash due to SLOT_MINUTES=15), refactored: 34.
        self::assertSame(['marked' => 31, 'unmarked' => 27, 'fixed' => 27, 'refactored' => 34], $errorsStartLines);
        self::assertCount(4, array_unique($rulesHashes));

        // Refactored introduces CancellationPolicy::deadline and canCancel -> deadline edge.
        self::assertArrayNotHasKey('method:Sample\\ReservationApp\\CancellationPolicy::deadline', $results['marked']->nodeMetadataById);
        self::assertArrayHasKey('method:Sample\\ReservationApp\\CancellationPolicy::deadline', $results['refactored']->nodeMetadataById);
    }

    /**
     * @return array<string, array{0: string, 1: list<ExpectedStructure>, 2: list<ExpectedRelation>, 3: int}>
     */
    public static function c4VariantsProvider(): array
    {
        $ns = 'Sample\\ReservationApp';

        $commonReservationNodes = [
            new ExpectedStructure('file:app/Reservation.php', StructureType::File, 'app/Reservation.php', 1, 27),
            new ExpectedStructure("class:{$ns}\\Reservation", StructureType::ClassDefinition, 'app/Reservation.php', 11, 27),
            new ExpectedStructure("method:{$ns}\\Reservation::__construct", StructureType::Method, 'app/Reservation.php', 13, 20),
            new ExpectedStructure("method:{$ns}\\Reservation::minutes", StructureType::Method, 'app/Reservation.php', 23, 26),
        ];

        $commonContains = [
            new ExpectedRelation('file:app/CancellationPolicy.php', "class:{$ns}\\CancellationPolicy", RelationType::Contains),
            new ExpectedRelation("class:{$ns}\\CancellationPolicy", "method:{$ns}\\CancellationPolicy::canCancel", RelationType::Contains),
            new ExpectedRelation("class:{$ns}\\CancellationPolicy", "method:{$ns}\\CancellationPolicy::fee", RelationType::Contains),
            new ExpectedRelation('file:app/PriceCalculator.php', "class:{$ns}\\PriceCalculator", RelationType::Contains),
            new ExpectedRelation("class:{$ns}\\PriceCalculator", "method:{$ns}\\PriceCalculator::price", RelationType::Contains),
            new ExpectedRelation('file:app/Reservation.php', "class:{$ns}\\Reservation", RelationType::Contains),
            new ExpectedRelation("class:{$ns}\\Reservation", "method:{$ns}\\Reservation::__construct", RelationType::Contains),
            new ExpectedRelation("class:{$ns}\\Reservation", "method:{$ns}\\Reservation::minutes", RelationType::Contains),
            new ExpectedRelation('file:app/ReservationRules.php', "class:{$ns}\\ReservationRules", RelationType::Contains),
            new ExpectedRelation("class:{$ns}\\ReservationRules", "method:{$ns}\\ReservationRules::errors", RelationType::Contains),
        ];

        return [
            'marked' => [
                'marked',
                [
                    new ExpectedStructure('file:app/CancellationPolicy.php', StructureType::File, 'app/CancellationPolicy.php', 1, 29),
                    new ExpectedStructure("class:{$ns}\\CancellationPolicy", StructureType::ClassDefinition, 'app/CancellationPolicy.php', 10, 29),
                    new ExpectedStructure("method:{$ns}\\CancellationPolicy::canCancel", StructureType::Method, 'app/CancellationPolicy.php', 12, 18),
                    new ExpectedStructure("method:{$ns}\\CancellationPolicy::fee", StructureType::Method, 'app/CancellationPolicy.php', 20, 28),
                    new ExpectedStructure('file:app/PriceCalculator.php', StructureType::File, 'app/PriceCalculator.php', 1, 17),
                    new ExpectedStructure("class:{$ns}\\PriceCalculator", StructureType::ClassDefinition, 'app/PriceCalculator.php', 8, 17),
                    new ExpectedStructure("method:{$ns}\\PriceCalculator::price", StructureType::Method, 'app/PriceCalculator.php', 10, 16),
                    ...$commonReservationNodes,
                    new ExpectedStructure('file:app/ReservationRules.php', StructureType::File, 'app/ReservationRules.php', 1, 56),
                    new ExpectedStructure("class:{$ns}\\ReservationRules", StructureType::ClassDefinition, 'app/ReservationRules.php', 10, 56),
                    new ExpectedStructure("method:{$ns}\\ReservationRules::errors", StructureType::Method, 'app/ReservationRules.php', 31, 55),
                ],
                [
                    ...$commonContains,
                    new ExpectedRelation("method:{$ns}\\CancellationPolicy::fee", "method:{$ns}\\CancellationPolicy::canCancel", RelationType::Calls, 'app/CancellationPolicy.php', 22, 22),
                    new ExpectedRelation("method:{$ns}\\PriceCalculator::price", "method:{$ns}\\Reservation::minutes", RelationType::Calls, 'app/PriceCalculator.php', 15, 15),
                    new ExpectedRelation("method:{$ns}\\ReservationRules::errors", "method:{$ns}\\Reservation::minutes", RelationType::Calls, 'app/ReservationRules.php', 35, 35),
                ],
                // Unresolved: CancellationPolicy (modify, setTime, floor = 3), PriceCalculator (ceil = 1),
                // Reservation (intdiv, getTimestamp x2 = 3), ReservationRules (format x3, modify = 4) => 11.
                11,
            ],
            'unmarked' => [
                'unmarked',
                [
                    new ExpectedStructure('file:app/CancellationPolicy.php', StructureType::File, 'app/CancellationPolicy.php', 1, 27),
                    new ExpectedStructure("class:{$ns}\\CancellationPolicy", StructureType::ClassDefinition, 'app/CancellationPolicy.php', 10, 27),
                    new ExpectedStructure("method:{$ns}\\CancellationPolicy::canCancel", StructureType::Method, 'app/CancellationPolicy.php', 12, 17),
                    new ExpectedStructure("method:{$ns}\\CancellationPolicy::fee", StructureType::Method, 'app/CancellationPolicy.php', 19, 26),
                    new ExpectedStructure('file:app/PriceCalculator.php', StructureType::File, 'app/PriceCalculator.php', 1, 16),
                    new ExpectedStructure("class:{$ns}\\PriceCalculator", StructureType::ClassDefinition, 'app/PriceCalculator.php', 8, 16),
                    new ExpectedStructure("method:{$ns}\\PriceCalculator::price", StructureType::Method, 'app/PriceCalculator.php', 10, 15),
                    ...$commonReservationNodes,
                    new ExpectedStructure('file:app/ReservationRules.php', StructureType::File, 'app/ReservationRules.php', 1, 52),
                    new ExpectedStructure("class:{$ns}\\ReservationRules", StructureType::ClassDefinition, 'app/ReservationRules.php', 10, 52),
                    new ExpectedStructure("method:{$ns}\\ReservationRules::errors", StructureType::Method, 'app/ReservationRules.php', 27, 51),
                ],
                [
                    ...$commonContains,
                    new ExpectedRelation("method:{$ns}\\CancellationPolicy::fee", "method:{$ns}\\CancellationPolicy::canCancel", RelationType::Calls, 'app/CancellationPolicy.php', 21, 21),
                    new ExpectedRelation("method:{$ns}\\PriceCalculator::price", "method:{$ns}\\Reservation::minutes", RelationType::Calls, 'app/PriceCalculator.php', 14, 14),
                    new ExpectedRelation("method:{$ns}\\ReservationRules::errors", "method:{$ns}\\Reservation::minutes", RelationType::Calls, 'app/ReservationRules.php', 31, 31),
                ],
                11,
            ],
            'fixed' => [
                'fixed',
                [
                    new ExpectedStructure('file:app/CancellationPolicy.php', StructureType::File, 'app/CancellationPolicy.php', 1, 27),
                    new ExpectedStructure("class:{$ns}\\CancellationPolicy", StructureType::ClassDefinition, 'app/CancellationPolicy.php', 10, 27),
                    new ExpectedStructure("method:{$ns}\\CancellationPolicy::canCancel", StructureType::Method, 'app/CancellationPolicy.php', 12, 17),
                    new ExpectedStructure("method:{$ns}\\CancellationPolicy::fee", StructureType::Method, 'app/CancellationPolicy.php', 19, 26),
                    new ExpectedStructure('file:app/PriceCalculator.php', StructureType::File, 'app/PriceCalculator.php', 1, 16),
                    new ExpectedStructure("class:{$ns}\\PriceCalculator", StructureType::ClassDefinition, 'app/PriceCalculator.php', 8, 16),
                    new ExpectedStructure("method:{$ns}\\PriceCalculator::price", StructureType::Method, 'app/PriceCalculator.php', 10, 15),
                    ...$commonReservationNodes,
                    new ExpectedStructure('file:app/ReservationRules.php', StructureType::File, 'app/ReservationRules.php', 1, 52),
                    new ExpectedStructure("class:{$ns}\\ReservationRules", StructureType::ClassDefinition, 'app/ReservationRules.php', 10, 52),
                    new ExpectedStructure("method:{$ns}\\ReservationRules::errors", StructureType::Method, 'app/ReservationRules.php', 27, 51),
                ],
                [
                    ...$commonContains,
                    new ExpectedRelation("method:{$ns}\\CancellationPolicy::fee", "method:{$ns}\\CancellationPolicy::canCancel", RelationType::Calls, 'app/CancellationPolicy.php', 21, 21),
                    new ExpectedRelation("method:{$ns}\\PriceCalculator::price", "method:{$ns}\\Reservation::minutes", RelationType::Calls, 'app/PriceCalculator.php', 14, 14),
                    new ExpectedRelation("method:{$ns}\\ReservationRules::errors", "method:{$ns}\\Reservation::minutes", RelationType::Calls, 'app/ReservationRules.php', 31, 31),
                ],
                // fixed removes ->setTime() and floor() in CancellationPolicy => 9 unresolved references.
                9,
            ],
            'refactored' => [
                'refactored',
                [
                    new ExpectedStructure('file:app/CancellationPolicy.php', StructureType::File, 'app/CancellationPolicy.php', 1, 32),
                    new ExpectedStructure("class:{$ns}\\CancellationPolicy", StructureType::ClassDefinition, 'app/CancellationPolicy.php', 10, 32),
                    new ExpectedStructure("method:{$ns}\\CancellationPolicy::canCancel", StructureType::Method, 'app/CancellationPolicy.php', 12, 15),
                    new ExpectedStructure("method:{$ns}\\CancellationPolicy::fee", StructureType::Method, 'app/CancellationPolicy.php', 17, 25),
                    new ExpectedStructure("method:{$ns}\\CancellationPolicy::deadline", StructureType::Method, 'app/CancellationPolicy.php', 28, 31),
                    new ExpectedStructure('file:app/PriceCalculator.php', StructureType::File, 'app/PriceCalculator.php', 1, 19),
                    new ExpectedStructure("class:{$ns}\\PriceCalculator", StructureType::ClassDefinition, 'app/PriceCalculator.php', 8, 19),
                    new ExpectedStructure("method:{$ns}\\PriceCalculator::price", StructureType::Method, 'app/PriceCalculator.php', 12, 18),
                    ...$commonReservationNodes,
                    new ExpectedStructure('file:app/ReservationRules.php', StructureType::File, 'app/ReservationRules.php', 1, 59),
                    new ExpectedStructure("class:{$ns}\\ReservationRules", StructureType::ClassDefinition, 'app/ReservationRules.php', 10, 59),
                    new ExpectedStructure("method:{$ns}\\ReservationRules::errors", StructureType::Method, 'app/ReservationRules.php', 34, 58),
                ],
                [
                    ...$commonContains,
                    new ExpectedRelation("class:{$ns}\\CancellationPolicy", "method:{$ns}\\CancellationPolicy::deadline", RelationType::Contains),
                    new ExpectedRelation("method:{$ns}\\CancellationPolicy::canCancel", "method:{$ns}\\CancellationPolicy::deadline", RelationType::Calls, 'app/CancellationPolicy.php', 14, 14),
                    new ExpectedRelation("method:{$ns}\\CancellationPolicy::fee", "method:{$ns}\\CancellationPolicy::canCancel", RelationType::Calls, 'app/CancellationPolicy.php', 19, 19),
                    new ExpectedRelation("method:{$ns}\\PriceCalculator::price", "method:{$ns}\\Reservation::minutes", RelationType::Calls, 'app/PriceCalculator.php', 17, 17),
                    new ExpectedRelation("method:{$ns}\\ReservationRules::errors", "method:{$ns}\\Reservation::minutes", RelationType::Calls, 'app/ReservationRules.php', 38, 38),
                ],
                11,
            ],
        ];
    }
}
