<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Diagnosis\ConditionFact;
use App\MosaicCode\Diagnosis\DeficiencyCategory;
use App\MosaicCode\Diagnosis\DiagnosisEvidence;
use App\MosaicCode\Diagnosis\DiagnosisInput;
use App\MosaicCode\Diagnosis\DiagnosisLifecycleState;
use App\MosaicCode\Diagnosis\DiagnosisStatus;
use App\MosaicCode\Diagnosis\DiagnosisTarget;
use App\MosaicCode\Diagnosis\StructuralDeficiencyDiagnoser;
use App\MosaicCode\Graph\Extractor\PhpGraphExtractionResult;
use App\MosaicCode\Graph\Extractor\PhpProjectGraphExtractor;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\SourceRange;
use App\MosaicCode\Graph\StructureRef;
use App\MosaicCode\Graph\Traversal\GraphExplorer;
use App\MosaicCode\Graph\Traversal\TraversalDirection;
use App\MosaicCode\Graph\Traversal\TraversalOutcome;
use App\MosaicCode\Graph\Traversal\TraversalQuery;
use PHPUnit\Framework\TestCase;

/**
 * Real C4 (samples/reservation-app) 4-version SDA diagnosis verification (G3-P01 / Section 11).
 *
 * Independently authored from actual C4 source files at develop commit 53eb9cc83a57a3f02e2576c1f8accf26cf192f2b:
 * - Q-001: ReservationRules slot minutes (marked L13=30, unmarked L12=30, fixed L12=15, refactored L14 SLOT_LENGTH_MINUTES=30)
 * - Q-004: CancellationPolicy deadline extraction (marked canCancel L15 -> refactored deadline() L28-31)
 * - Q-006: PriceCalculator hourly rate constantization (marked $yenPerHour=1000 L13 -> refactored YEN_PER_HOUR L10 + marker L14)
 * - Q-008: database/schema.sql phone NULL (excluded non-PHP SQL file -> HoldCoverage, never TargetNotFound, never fabricated node)
 */
final class SdaDiagnosisC4Test extends TestCase
{
    private const BASE_REV = '53eb9cc83a57a3f02e2576c1f8accf26cf192f2b';

    private const NS = 'Sample\\ReservationApp';

    private function extractC4(string $variant): PhpGraphExtractionResult
    {
        $extractor = new PhpProjectGraphExtractor;
        $baseRoot = dirname(__DIR__, 3);
        $relDir = "samples/reservation-app/{$variant}";
        $snap = new SnapshotId('sample-reservation-app', "sda-{$variant}", "run-{$variant}", self::BASE_REV.":{$variant}", $relDir);

        return $extractor->extractFromDirectory($baseRoot, $relDir, $snap);
    }

    private function fileHash(PhpGraphExtractionResult $ext, string $path): ?string
    {
        foreach ($ext->manifest->files as $mf) {
            if ($mf->logicalPath === $path) {
                return $mf->contentSha256;
            }
        }

        return null;
    }

    public function test_q001_across_all_four_c4_versions_never_equates_marker_removal_value_change_or_rename_with_resolution(): void
    {
        $diagnoser = new StructuralDeficiencyDiagnoser;
        $explorer = new GraphExplorer;

        // 1. marked: marker present (L12) + SLOT_MINUTES = 30 (L13) -> enclosing class node (constant not modeled in G1)
        $marked = $this->extractC4('marked');
        $mSnap = $marked->graph->snapshot;
        $mHash = $this->fileHash($marked, 'app/ReservationRules.php');
        $mTarget = new DiagnosisTarget(
            snapshot: $mSnap,
            structureRef: new StructureRef($mSnap, 'class:'.self::NS.'\\ReservationRules'),
            focusLocation: new SourceRange($mSnap, 'app/ReservationRules.php', 13, 13, $mHash),
            targetGranularity: DiagnosisTarget::GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED,
            scopeDescription: 'C4 marked ReservationRules::SLOT_MINUTES',
            kariCode: 'Q-001',
            kariBindingEstablished: false,
        );
        $mRes = $diagnoser->diagnose(DiagnosisInput::fromExtractionResult(
            target: $mTarget,
            extractionResult: $marked,
            evidences: [
                new DiagnosisEvidence('ev.m.marker', DiagnosisEvidence::KIND_MARKER_OBSERVATION, 'KARI(Q-001) comment at L12', $mSnap, new SourceRange($mSnap, 'app/ReservationRules.php', 12, 12, $mHash)),
            ],
            lifecycle: new DiagnosisLifecycleState(placeholderCandidatePresent: true, markerPresent: true),
        ));
        self::assertSame(DiagnosisStatus::DeficiencySuspectedUnconfirmed, $mRes->status);
        self::assertFalse($mRes->assurance->directNodeRepresentationAvailable);
        self::assertFalse($mRes->assurance->realCodeIntentProven);
        self::assertFalse($mRes->assurance->openWorldHypothesesExhaustive);
        self::assertContains('kari_to_node_formal_binding_not_established_g2_pending', $mRes->evidenceGaps);

        // 2. unmarked: marker deleted ONLY (L12 SLOT_MINUTES = 30) -> NOT Resolved!
        $unmarked = $this->extractC4('unmarked');
        $uSnap = $unmarked->graph->snapshot;
        $uHash = $this->fileHash($unmarked, 'app/ReservationRules.php');
        $uTarget = new DiagnosisTarget(
            snapshot: $uSnap,
            structureRef: new StructureRef($uSnap, 'class:'.self::NS.'\\ReservationRules'),
            focusLocation: new SourceRange($uSnap, 'app/ReservationRules.php', 12, 12, $uHash),
            targetGranularity: DiagnosisTarget::GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED,
            scopeDescription: 'C4 unmarked ReservationRules::SLOT_MINUTES (marker removed only)',
            kariCode: 'Q-001',
            kariBindingEstablished: false,
        );
        $uRes = $diagnoser->diagnose(DiagnosisInput::fromExtractionResult(
            target: $uTarget,
            extractionResult: $unmarked,
            lifecycle: new DiagnosisLifecycleState(placeholderCandidatePresent: true, markerPresent: false, markerRemovedSincePriorSnapshot: true),
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $uRes->status);
        self::assertSame(DiagnosisStatus::DeficiencySuspectedUnconfirmed, $uRes->status);

        // 3. fixed WITHOUT formal spec evidence: 30 -> 15 change alone does NOT prove formal decision or resolution!
        $fixed = $this->extractC4('fixed');
        $fSnap = $fixed->graph->snapshot;
        $fHash = $this->fileHash($fixed, 'app/ReservationRules.php');
        $fTarget = new DiagnosisTarget(
            snapshot: $fSnap,
            structureRef: new StructureRef($fSnap, 'class:'.self::NS.'\\ReservationRules'),
            focusLocation: new SourceRange($fSnap, 'app/ReservationRules.php', 12, 12, $fHash),
            targetGranularity: DiagnosisTarget::GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED,
            scopeDescription: 'C4 fixed ReservationRules::SLOT_MINUTES=15 (no spec evidence)',
            kariCode: 'Q-001',
        );
        $fNoSpec = $diagnoser->diagnose(DiagnosisInput::fromExtractionResult(
            target: $fTarget,
            extractionResult: $fixed,
            lifecycle: new DiagnosisLifecycleState(codeChanged: true),
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $fNoSpec->status);
        self::assertSame(DiagnosisStatus::MultipleHypothesesOpen, $fNoSpec->status);

        // 4. fixed WITH explicit client answer, verified spec condition, and verified fix -> Resolved!
        $fResolved = $diagnoser->diagnose(DiagnosisInput::fromExtractionResult(
            target: $fTarget,
            extractionResult: $fixed,
            conditions: [
                new ConditionFact('cond.slot_15_confirmed', 'Client formally confirmed 15-minute slot granularity.', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.client.ans', 'ev.fix.ver']),
            ],
            evidences: [
                new DiagnosisEvidence('ev.client.ans', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Client confirmed 15-minute slots.', $fSnap),
                new DiagnosisEvidence('ev.fix.ver', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Verified SLOT_MINUTES=15 at L12.', $fSnap, new SourceRange($fSnap, 'app/ReservationRules.php', 12, 12, $fHash), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED),
            ],
            lifecycle: new DiagnosisLifecycleState(
                placeholderCandidatePresent: true,
                markerPresent: false,
                markerRemovedSincePriorSnapshot: true,
                questionCreated: true,
                answerReceived: true,
                codeChanged: true,
                fixVerified: true,
                explicitResolutionCriteriaMet: true,
            ),
            requiredResolutionConditionIds: ['cond.slot_15_confirmed'],
            requireCoverageForResolution: false,
        ));
        self::assertSame(DiagnosisStatus::Resolved, $fResolved->status);
        self::assertSame([], $fResolved->confirmedDeficiencies);
        self::assertSame([], $fResolved->suspectedDeficiencies);

        // 5. refactored: renamed to SLOT_LENGTH_MINUTES = 30 (L14), marker deleted -> NOT Resolved!
        $refactored = $this->extractC4('refactored');
        $rSnap = $refactored->graph->snapshot;
        $rHash = $this->fileHash($refactored, 'app/ReservationRules.php');
        $rTrav = $explorer->exploreExtractionResult(
            $refactored,
            TraversalQuery::shortestPath(
                new StructureRef($rSnap, 'method:'.self::NS.'\\ReservationRules::errors'),
                new StructureRef($rSnap, 'method:'.self::NS.'\\Reservation::minutes'),
                TraversalDirection::Forward,
                [RelationType::Calls],
            ),
        );
        self::assertSame(TraversalOutcome::Found, $rTrav->outcome);

        $rRes = $diagnoser->diagnose(DiagnosisInput::fromExtractionResult(
            target: new DiagnosisTarget(
                snapshot: $rSnap,
                structureRef: new StructureRef($rSnap, 'class:'.self::NS.'\\ReservationRules'),
                focusLocation: new SourceRange($rSnap, 'app/ReservationRules.php', 14, 14, $rHash),
                targetGranularity: DiagnosisTarget::GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED,
                scopeDescription: 'C4 refactored ReservationRules::SLOT_LENGTH_MINUTES=30',
                kariCode: 'Q-001',
            ),
            extractionResult: $refactored,
            traversalResults: [$rTrav],
            lifecycle: new DiagnosisLifecycleState(placeholderCandidatePresent: true, markerRemovedSincePriorSnapshot: true, codeChanged: true),
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $rRes->status);
        self::assertSame(DiagnosisStatus::DeficiencySuspectedUnconfirmed, $rRes->status);

        // Distinct snapshots produce distinct subject bindings
        self::assertFalse($mRes->binding->equals($uRes->binding));
        self::assertFalse($fNoSpec->binding->equals($fResolved->binding));
    }

    public function test_q004_method_extraction_and_q006_constant_extraction_do_not_imply_resolution(): void
    {
        $diagnoser = new StructuralDeficiencyDiagnoser;
        $explorer = new GraphExplorer;
        $refactored = $this->extractC4('refactored');
        $rSnap = $refactored->graph->snapshot;

        // Q-004 refactored: deadline logic extracted into CancellationPolicy::deadline() (L28-31),
        // Wayfarer verifies fee -> canCancel -> deadline 2-hop chain, yet extraction alone is NOT resolution!
        $cancelHash = $this->fileHash($refactored, 'app/CancellationPolicy.php');
        $q004Trav = $explorer->exploreExtractionResult(
            $refactored,
            TraversalQuery::shortestPath(
                new StructureRef($rSnap, 'method:'.self::NS.'\\CancellationPolicy::fee'),
                new StructureRef($rSnap, 'method:'.self::NS.'\\CancellationPolicy::deadline'),
                TraversalDirection::Forward,
                [RelationType::Calls],
            ),
        );
        self::assertSame(TraversalOutcome::Found, $q004Trav->outcome);
        self::assertSame(2, $q004Trav->observedShortestDistance);

        $q004Res = $diagnoser->diagnose(DiagnosisInput::fromExtractionResult(
            target: new DiagnosisTarget(
                snapshot: $rSnap,
                structureRef: new StructureRef($rSnap, 'method:'.self::NS.'\\CancellationPolicy::deadline'),
                focusLocation: new SourceRange($rSnap, 'app/CancellationPolicy.php', 28, 31, $cancelHash),
                targetGranularity: DiagnosisTarget::GRANULARITY_EXACT_NODE,
                scopeDescription: 'C4 refactored Q-004 CancellationPolicy::deadline extraction',
                kariCode: 'Q-004',
            ),
            extractionResult: $refactored,
            traversalResults: [$q004Trav],
            lifecycle: new DiagnosisLifecycleState(placeholderCandidatePresent: true, markerRemovedSincePriorSnapshot: true, codeChanged: true),
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $q004Res->status);
        self::assertSame(DiagnosisStatus::DeficiencySuspectedUnconfirmed, $q004Res->status);
        self::assertTrue($q004Res->assurance->directNodeRepresentationAvailable);

        // Q-006 refactored: extracted to private const YEN_PER_HOUR = 1000 (L10), marker still at L14 -> NOT Resolved!
        $priceHash = $this->fileHash($refactored, 'app/PriceCalculator.php');
        $q006Res = $diagnoser->diagnose(DiagnosisInput::fromExtractionResult(
            target: new DiagnosisTarget(
                snapshot: $rSnap,
                structureRef: new StructureRef($rSnap, 'class:'.self::NS.'\\PriceCalculator'),
                focusLocation: new SourceRange($rSnap, 'app/PriceCalculator.php', 10, 10, $priceHash),
                targetGranularity: DiagnosisTarget::GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED,
                scopeDescription: 'C4 refactored Q-006 PriceCalculator::YEN_PER_HOUR constant extraction',
                kariCode: 'Q-006',
            ),
            extractionResult: $refactored,
            evidences: [
                new DiagnosisEvidence('ev.q006.marker', DiagnosisEvidence::KIND_MARKER_OBSERVATION, 'KARI(Q-006) remains at L14', $rSnap, new SourceRange($rSnap, 'app/PriceCalculator.php', 14, 14, $priceHash)),
            ],
            lifecycle: new DiagnosisLifecycleState(placeholderCandidatePresent: true, markerPresent: true, codeChanged: true),
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $q006Res->status);
        self::assertSame(DiagnosisStatus::DeficiencySuspectedUnconfirmed, $q006Res->status);
        self::assertFalse($q006Res->assurance->directNodeRepresentationAvailable);
    }

    public function test_q008_sql_placeholder_is_held_by_coverage_and_never_fabricates_graph_node(): void
    {
        $diagnoser = new StructuralDeficiencyDiagnoser;
        $marked = $this->extractC4('marked');
        $mSnap = $marked->graph->snapshot;
        $sqlHash = $this->fileHash($marked, 'database/schema.sql');

        // Confirm G1 graph does NOT contain any SQL node (never fabricated).
        foreach ($marked->graph->nodes as $n) {
            self::assertNotSame('database/schema.sql', $n->source?->path);
        }

        // Q-008: database/schema.sql is explicitly Excluded (non_php_sql_out_of_scope) -> HoldCoverage (NOT TargetNotFound!).
        $q008Res = $diagnoser->diagnose(DiagnosisInput::fromExtractionResult(
            target: new DiagnosisTarget(
                snapshot: $mSnap,
                structureRef: null,
                focusLocation: new SourceRange($mSnap, 'database/schema.sql', 12, 13, $sqlHash),
                targetGranularity: DiagnosisTarget::GRANULARITY_OUT_OF_SCOPE_FILE,
                scopeDescription: 'C4 marked Q-008 database/schema.sql phone NULL (excluded non-PHP SQL)',
                kariCode: 'Q-008',
            ),
            extractionResult: $marked,
            evidences: [
                new DiagnosisEvidence('ev.q008.sql', DiagnosisEvidence::KIND_MARKER_OBSERVATION, 'SQL KARI(Q-008) comment at L12', $mSnap, new SourceRange($mSnap, 'database/schema.sql', 12, 13, $sqlHash)),
            ],
            lifecycle: new DiagnosisLifecycleState(placeholderCandidatePresent: true, markerPresent: true),
        ));

        self::assertSame(DiagnosisStatus::HoldCoverage, $q008Res->status);
        self::assertFalse($q008Res->assurance->directNodeRepresentationAvailable);
        self::assertContains('target_file_excluded_or_unanalyzed_in_php_scope', $q008Res->analysisCoverageGaps);
    }
}
