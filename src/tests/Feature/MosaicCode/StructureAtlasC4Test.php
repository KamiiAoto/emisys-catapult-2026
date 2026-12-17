<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Atlas\AtlasAdoptionRecord;
use App\MosaicCode\Atlas\AtlasApplicabilityStatus;
use App\MosaicCode\Atlas\AtlasDiagnosisAssembler;
use App\MosaicCode\Atlas\AtlasDiagnosisBundle;
use App\MosaicCode\Atlas\AtlasDiagnosisRequest;
use App\MosaicCode\Atlas\AtlasEvaluationState;
use App\MosaicCode\Atlas\AtlasFactRecord;
use App\MosaicCode\Atlas\AtlasFeatureObservation;
use App\MosaicCode\Atlas\AtlasPatternRegistry;
use App\MosaicCode\Atlas\FeatureOrigin;
use App\MosaicCode\Atlas\ResolutionConditionBasis;
use App\MosaicCode\Diagnosis\ConditionFact;
use App\MosaicCode\Diagnosis\DeficiencyCategory;
use App\MosaicCode\Diagnosis\DiagnosisEvidence;
use App\MosaicCode\Diagnosis\DiagnosisLifecycleState;
use App\MosaicCode\Diagnosis\DiagnosisStatus;
use App\MosaicCode\Diagnosis\DiagnosisTarget;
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
 * Real C4 (`samples/reservation-app`: marked, unmarked, fixed, refactored) Structure Atlas + SDA verification (G3-P02 / Section 12).
 *
 * Explicitly separates:
 * - Automatically extracted Mosaic/Wayfarer observations (FILE/CLASS/FUNCTION/METHOD, CONTAINS/CALLS)
 * - Auxiliary fixed-source observations supplied externally (PHP class constants/literals not modeled as G1 nodes)
 * - External requirements/specifications (same code produces different outcomes under different requirements)
 *
 * Does NOT claim autonomous placeholder discovery or PHP constant extractor expansion.
 */
final class StructureAtlasC4Test extends TestCase
{
    private const BASE_REV = '53eb9cc83a57a3f02e2576c1f8accf26cf192f2b';

    private const NS = 'Sample\\ReservationApp';

    private function extractC4(string $variant): PhpGraphExtractionResult
    {
        $extractor = new PhpProjectGraphExtractor;
        $baseRoot = dirname(__DIR__, 3);
        $relDir = "samples/reservation-app/{$variant}";
        $snap = new SnapshotId('sample-reservation-app', "atlas-{$variant}", "run-{$variant}", self::BASE_REV.":{$variant}", $relDir);

        return $extractor->extractFromDirectory($baseRoot, $relDir, $snap);
    }

    private function fileHash(PhpGraphExtractionResult $ext, string $path): string
    {
        foreach ($ext->manifest->files as $mf) {
            if ($mf->logicalPath === $path) {
                return $mf->contentSha256;
            }
        }
        self::fail("Missing manifest file hash for {$path}");
    }

    public function test_q001_across_all_four_c4_versions_and_same_code_different_requirements(): void
    {
        $assembler = new AtlasDiagnosisAssembler;
        $catalog = AtlasPatternRegistry::emisysC4Catalog();

        // 1. marked: SLOT_MINUTES = 30 (L13) with KARI(Q-001) at L12
        $marked = $this->extractC4('marked');
        $mSnap = $marked->graph->snapshot;
        $mHash = $this->fileHash($marked, 'app/ReservationRules.php');
        $mTarget = new DiagnosisTarget(
            snapshot: $mSnap,
            structureRef: new StructureRef($mSnap, 'class:'.self::NS.'\\ReservationRules'),
            focusLocation: new SourceRange($mSnap, 'app/ReservationRules.php', 13, 13, $mHash),
            targetGranularity: DiagnosisTarget::GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED,
            scopeDescription: 'C4 marked Q-001 ReservationRules::SLOT_MINUTES=30',
            kariCode: 'Q-001',
        );

        $mBundle = $assembler->assembleAndDiagnose(AtlasDiagnosisRequest::fromExtractionResult(
            target: $mTarget,
            extractionResult: $marked,
            registry: $catalog,
            scope: 'emisys_php_app_scope',
            targetId: 'ReservationRules::SLOT_MINUTES',
            features: [
                new AtlasFeatureObservation(
                    featureKey: 'hardcoded_business_constant',
                    origin: FeatureOrigin::FixedSourceLocalObservation,
                    snapshot: $mSnap,
                    summary: 'Auxiliary source observation: public const SLOT_MINUTES = 30 at L13',
                    targetNodeId: 'class:'.self::NS.'\\ReservationRules',
                    focusLocation: new SourceRange($mSnap, 'app/ReservationRules.php', 13, 13, $mHash),
                ),
            ],
            facts: [
                new AtlasFactRecord('f.m.unconf', 'business_rule_unconfirmed', true, 'emisys_php_app_scope', $mSnap, 'ReservationRules::SLOT_MINUTES', true),
                new AtlasFactRecord('f.m.fixed', 'formally_fixed_or_delegated', false, 'emisys_php_app_scope', $mSnap, 'ReservationRules::SLOT_MINUTES', true),
            ],
            evidences: [
                new DiagnosisEvidence('ev.m.marker', DiagnosisEvidence::KIND_MARKER_OBSERVATION, 'KARI(Q-001) at L12', $mSnap, new SourceRange($mSnap, 'app/ReservationRules.php', 12, 12, $mHash)),
            ],
            lifecycle: new DiagnosisLifecycleState(placeholderCandidatePresent: true, markerPresent: true),
            questionSourceContents: (string) file_get_contents(dirname(__DIR__, 3).'/samples/reservation-app/marked/app/ReservationRules.php'),
            c5QuestionContext: [
                'code' => 'Q-001',
                'description' => '予約時間の単位が未決定',
                'reason' => '利用者に必要な刻み幅を確認したい',
                'alternatives' => ['15分刻み', '30分刻み'],
                'file' => 'app/ReservationRules.php',
                'snippet' => 'public const SLOT_MINUTES = 30;',
            ],
        ));

        self::assertContains('EM-C4-CONST', $mBundle->matchedRuleIds);
        self::assertNotSame(DiagnosisStatus::Resolved, $mBundle->diagnosisResult->status);
        self::assertTrue($mBundle->questionRequired);
        self::assertContains('hyp.confirmed_fixed_value', $mBundle->diagnosisResult->survivingHypothesisIds);
        self::assertContains('hyp.placeholder_value_only', $mBundle->diagnosisResult->survivingHypothesisIds);
        self::assertContains('hyp.placeholder_logic', $mBundle->diagnosisResult->survivingHypothesisIds);
        self::assertContains('hyp.external_delegation', $mBundle->diagnosisResult->survivingHypothesisIds);
        self::assertContains('hyp.implementation_bug', $mBundle->diagnosisResult->survivingHypothesisIds);
        self::assertContains('hyp.other_unidentified', $mBundle->diagnosisResult->survivingHypothesisIds);

        // 1b. SAME CODE (marked L13), DIFFERENT external requirement (formally_fixed_or_delegated = true -> EXCLUDED!)
        $mSameCodeFormal = $assembler->assembleAndDiagnose(AtlasDiagnosisRequest::fromExtractionResult(
            target: $mTarget,
            extractionResult: $marked,
            registry: $catalog,
            scope: 'emisys_php_app_scope',
            targetId: 'ReservationRules::SLOT_MINUTES',
            features: [
                new AtlasFeatureObservation(
                    featureKey: 'hardcoded_business_constant',
                    origin: FeatureOrigin::FixedSourceLocalObservation,
                    snapshot: $mSnap,
                    summary: 'Auxiliary source observation: public const SLOT_MINUTES = 30 at L13',
                    targetNodeId: 'class:'.self::NS.'\\ReservationRules',
                    focusLocation: new SourceRange($mSnap, 'app/ReservationRules.php', 13, 13, $mHash),
                ),
            ],
            facts: [
                new AtlasFactRecord('f.m.unconf', 'business_rule_unconfirmed', false, 'emisys_php_app_scope', $mSnap, 'ReservationRules::SLOT_MINUTES', true),
                new AtlasFactRecord('f.m.fixed', 'formally_fixed_or_delegated', true, 'emisys_php_app_scope', $mSnap, 'ReservationRules::SLOT_MINUTES', true),
            ],
            lifecycle: new DiagnosisLifecycleState(placeholderCandidatePresent: false),
        ));
        $evalFormal = null;
        foreach ($mSameCodeFormal->patternEvaluations as $e) {
            if ($e->ruleId === 'EM-C4-CONST') {
                $evalFormal = $e;
            }
        }
        self::assertNotNull($evalFormal);
        self::assertSame(AtlasEvaluationState::Excluded, $evalFormal->sa01State);
        self::assertNotSame($mBundle->diagnosisResult->binding->diagnosisContextDigest, $mSameCodeFormal->diagnosisResult->binding->diagnosisContextDigest);

        // 2. unmarked: marker deleted ONLY -> NEVER Resolved!
        $unmarked = $this->extractC4('unmarked');
        $uSnap = $unmarked->graph->snapshot;
        $uHash = $this->fileHash($unmarked, 'app/ReservationRules.php');
        $uBundle = $assembler->assembleAndDiagnose(AtlasDiagnosisRequest::fromExtractionResult(
            target: new DiagnosisTarget(
                snapshot: $uSnap,
                structureRef: new StructureRef($uSnap, 'class:'.self::NS.'\\ReservationRules'),
                focusLocation: new SourceRange($uSnap, 'app/ReservationRules.php', 12, 12, $uHash),
                targetGranularity: DiagnosisTarget::GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED,
                scopeDescription: 'C4 unmarked Q-001 (marker deleted only)',
                kariCode: 'Q-001',
            ),
            extractionResult: $unmarked,
            registry: $catalog,
            scope: 'emisys_php_app_scope',
            targetId: 'ReservationRules::SLOT_MINUTES',
            features: [
                new AtlasFeatureObservation('hardcoded_business_constant', FeatureOrigin::FixedSourceLocalObservation, $uSnap, 'SLOT_MINUTES = 30 at L12', 'class:'.self::NS.'\\ReservationRules', new SourceRange($uSnap, 'app/ReservationRules.php', 12, 12, $uHash)),
            ],
            facts: [
                new AtlasFactRecord('f.u.unconf', 'business_rule_unconfirmed', true, 'emisys_php_app_scope', $uSnap, 'ReservationRules::SLOT_MINUTES', true),
                new AtlasFactRecord('f.u.fixed', 'formally_fixed_or_delegated', false, 'emisys_php_app_scope', $uSnap, 'ReservationRules::SLOT_MINUTES', true),
            ],
            lifecycle: new DiagnosisLifecycleState(placeholderCandidatePresent: true, markerPresent: false, markerRemovedSincePriorSnapshot: true),
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $uBundle->diagnosisResult->status);

        // 3a. fixed WITHOUT spec evidence (value changed 30->15 alone) -> NEVER Resolved!
        $fixed = $this->extractC4('fixed');
        $fSnap = $fixed->graph->snapshot;
        $fHash = $this->fileHash($fixed, 'app/ReservationRules.php');
        $fTarget = new DiagnosisTarget(
            snapshot: $fSnap,
            structureRef: new StructureRef($fSnap, 'class:'.self::NS.'\\ReservationRules'),
            focusLocation: new SourceRange($fSnap, 'app/ReservationRules.php', 12, 12, $fHash),
            targetGranularity: DiagnosisTarget::GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED,
            scopeDescription: 'C4 fixed Q-001 SLOT_MINUTES=15',
            kariCode: 'Q-001',
        );
        $fNoSpec = $assembler->assembleAndDiagnose(AtlasDiagnosisRequest::fromExtractionResult(
            target: $fTarget,
            extractionResult: $fixed,
            registry: $catalog,
            scope: 'emisys_php_app_scope',
            targetId: 'ReservationRules::SLOT_MINUTES',
            features: [
                new AtlasFeatureObservation('hardcoded_business_constant', FeatureOrigin::FixedSourceLocalObservation, $fSnap, 'SLOT_MINUTES = 15 at L12', 'class:'.self::NS.'\\ReservationRules', new SourceRange($fSnap, 'app/ReservationRules.php', 12, 12, $fHash)),
            ],
            lifecycle: new DiagnosisLifecycleState(placeholderCandidatePresent: true, codeChanged: true),
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $fNoSpec->diagnosisResult->status);

        // 3b. fixed WITH explicit client answer, passing verification, adopted rule, audits, and valid local waiver -> Resolved!
        $emConstRule = $catalog->get('EM-C4-CONST', 'g3-p02.v1');
        self::assertNotNull($emConstRule);
        $fResolved = $assembler->assembleAndDiagnose(AtlasDiagnosisRequest::fromExtractionResult(
            target: $fTarget,
            extractionResult: $fixed,
            registry: $catalog,
            scope: 'emisys_php_app_scope',
            targetId: 'ReservationRules::SLOT_MINUTES',
            features: [
                new AtlasFeatureObservation('hardcoded_business_constant', FeatureOrigin::FixedSourceLocalObservation, $fSnap, 'SLOT_MINUTES = 15 at L12', 'class:'.self::NS.'\\ReservationRules', new SourceRange($fSnap, 'app/ReservationRules.php', 12, 12, $fHash)),
            ],
            facts: [
                new AtlasFactRecord('f.f.unconf', 'business_rule_unconfirmed', true, 'emisys_php_app_scope', $fSnap, 'ReservationRules::SLOT_MINUTES', true),
                new AtlasFactRecord('f.f.fixed', 'formally_fixed_or_delegated', false, 'emisys_php_app_scope', $fSnap, 'ReservationRules::SLOT_MINUTES', true),
            ],
            adoptionsByRuleId: [
                'EM-C4-CONST' => AtlasAdoptionRecord::forRule($emConstRule, 'emisys_php_app_scope', $fSnap, 'ReservationRules::SLOT_MINUTES', true, 'fixture_owner', target: $fTarget),
            ],
            behavioralObservationsByRuleId: ['EM-C4-CONST' => [true]],
            additionalConditions: [
                new ConditionFact('cond.business_constant_confirmed', 'Client confirmed 15-minute slot constant.', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ans', 'ev.ver']),
            ],
            evidences: [
                new DiagnosisEvidence('ev.ans', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Client confirmed 15-minute slots.', $fSnap),
                new DiagnosisEvidence('ev.ver', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Verified SLOT_MINUTES=15 at L12.', $fSnap, new SourceRange($fSnap, 'app/ReservationRules.php', 12, 12, $fHash), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED),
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
            requiredResolutionConditionIds: ['cond.business_constant_confirmed'],
            allowCoverageWaiver: true,
            coverageWaiverReason: 'local_constant_value_only_no_cross_file_relation_claim',
            resolutionClaimScope: 'Local SLOT_MINUTES=15 confirmation only; C4 Partial CALLS gaps retained.',
        ));
        self::assertTrue($fResolved->policyDeclaration->coverageWaiverGranted);
        self::assertSame(DiagnosisStatus::Resolved, $fResolved->diagnosisResult->status);
        self::assertSame(AtlasDiagnosisBundle::RESOLUTION_CLASS_RESOLVED_PLACEHOLDER, $fResolved->resolutionClassification);

        // 4. refactored: renamed to SLOT_LENGTH_MINUTES=30 -> NOT Resolved!
        $refactored = $this->extractC4('refactored');
        $rSnap = $refactored->graph->snapshot;
        $rHash = $this->fileHash($refactored, 'app/ReservationRules.php');
        $rBundle = $assembler->assembleAndDiagnose(AtlasDiagnosisRequest::fromExtractionResult(
            target: new DiagnosisTarget(
                snapshot: $rSnap,
                structureRef: new StructureRef($rSnap, 'class:'.self::NS.'\\ReservationRules'),
                focusLocation: new SourceRange($rSnap, 'app/ReservationRules.php', 14, 14, $rHash),
                targetGranularity: DiagnosisTarget::GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED,
                scopeDescription: 'C4 refactored Q-001 SLOT_LENGTH_MINUTES=30',
                kariCode: 'Q-001',
            ),
            extractionResult: $refactored,
            registry: $catalog,
            scope: 'emisys_php_app_scope',
            targetId: 'ReservationRules::SLOT_LENGTH_MINUTES',
            features: [
                new AtlasFeatureObservation('hardcoded_business_constant', FeatureOrigin::FixedSourceLocalObservation, $rSnap, 'SLOT_LENGTH_MINUTES = 30 at L14', 'class:'.self::NS.'\\ReservationRules', new SourceRange($rSnap, 'app/ReservationRules.php', 14, 14, $rHash)),
            ],
            lifecycle: new DiagnosisLifecycleState(placeholderCandidatePresent: true, markerRemovedSincePriorSnapshot: true, codeChanged: true),
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $rBundle->diagnosisResult->status);
    }

    public function test_q004_extraction_q006_constantization_and_q008_sql_out_of_scope(): void
    {
        $assembler = new AtlasDiagnosisAssembler;
        $explorer = new GraphExplorer;
        $catalog = AtlasPatternRegistry::emisysC4Catalog();

        // Q-004 refactored: CancellationPolicy::deadline() extracted (Wayfarer confirms fee -> canCancel -> deadline),
        // yet structural extraction does NOT prove resolution and CALLS coverage is Partial -> blocked!
        $refactored = $this->extractC4('refactored');
        $rSnap = $refactored->graph->snapshot;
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

        $q004Bundle = $assembler->assembleAndDiagnose(AtlasDiagnosisRequest::fromExtractionResult(
            target: new DiagnosisTarget(
                snapshot: $rSnap,
                structureRef: new StructureRef($rSnap, 'method:'.self::NS.'\\CancellationPolicy::deadline'),
                focusLocation: new SourceRange($rSnap, 'app/CancellationPolicy.php', 28, 31, $cancelHash),
                targetGranularity: DiagnosisTarget::GRANULARITY_EXACT_NODE,
                scopeDescription: 'C4 refactored Q-004 CancellationPolicy::deadline extraction',
                kariCode: 'Q-004',
            ),
            extractionResult: $refactored,
            registry: $catalog,
            scope: 'emisys_php_app_scope',
            targetId: 'CancellationPolicy::deadline',
            features: [
                new AtlasFeatureObservation('extracted_helper_method', FeatureOrigin::WayfarerConfirmedRelation, $rSnap, 'Wayfarer 2-hop fee -> canCancel -> deadline', 'method:'.self::NS.'\\CancellationPolicy::deadline', new SourceRange($rSnap, 'app/CancellationPolicy.php', 28, 31, $cancelHash)),
            ],
            traversalResults: [$q004Trav],
            lifecycle: new DiagnosisLifecycleState(placeholderCandidatePresent: true, markerRemovedSincePriorSnapshot: true, codeChanged: true),
            requiredResolutionConditionIds: ['cond.extracted_logic_spec_verified'],
            additionalResolutionBases: [
                new ResolutionConditionBasis(
                    conditionId: 'cond.extracted_logic_spec_verified',
                    requiredTargetScope: 'extracted_method_and_callers',
                    resolutionClaimScope: 'Requires CALLS coverage and caller verification',
                    requiredStructureKinds: ['method', 'callers'],
                    requiredRelationTypes: [RelationType::Calls],
                    dependsOnAbsenceOfUnobservedCode: true,
                ),
            ],
            allowCoverageWaiver: true, // MUST BE DENIED because condition requires CALLS + absence!
            coverageWaiverReason: 'Attempted improper waiver on structural extraction',
            resolutionClaimScope: 'Attempted scope',
        ));
        self::assertFalse($q004Bundle->policyDeclaration->coverageWaiverGranted);
        self::assertTrue($q004Bundle->policyDeclaration->effectiveRequireCoverageForResolution);
        self::assertNotSame(DiagnosisStatus::Resolved, $q004Bundle->diagnosisResult->status);
        $q004Eval = null;
        foreach ($q004Bundle->patternEvaluations as $e) {
            if ($e->ruleId === 'EM-C4-REFACTOR') {
                $q004Eval = $e;
            }
        }
        self::assertNotNull($q004Eval);
        self::assertSame(AtlasApplicabilityStatus::HoldInsufficientCoverage, $q004Eval->applicabilityStatus);

        // Q-006 refactored: PriceCalculator::YEN_PER_HOUR = 1000 constantization is NOT proof of formal decision!
        $priceHash = $this->fileHash($refactored, 'app/PriceCalculator.php');
        $q006Bundle = $assembler->assembleAndDiagnose(AtlasDiagnosisRequest::fromExtractionResult(
            target: new DiagnosisTarget(
                snapshot: $rSnap,
                structureRef: new StructureRef($rSnap, 'class:'.self::NS.'\\PriceCalculator'),
                focusLocation: new SourceRange($rSnap, 'app/PriceCalculator.php', 10, 10, $priceHash),
                targetGranularity: DiagnosisTarget::GRANULARITY_ENCLOSING_CLASS_CONSTANT_NOT_DIRECTLY_MODELED,
                scopeDescription: 'C4 refactored Q-006 PriceCalculator::YEN_PER_HOUR constantization',
                kariCode: 'Q-006',
            ),
            extractionResult: $refactored,
            registry: $catalog,
            scope: 'emisys_php_app_scope',
            targetId: 'PriceCalculator::YEN_PER_HOUR',
            features: [
                new AtlasFeatureObservation('hardcoded_business_constant', FeatureOrigin::FixedSourceLocalObservation, $rSnap, 'Refactored literal 1000 into private const YEN_PER_HOUR at L10', 'class:'.self::NS.'\\PriceCalculator', new SourceRange($rSnap, 'app/PriceCalculator.php', 10, 10, $priceHash)),
            ],
            facts: [
                new AtlasFactRecord('f.q006.unconf', 'business_rule_unconfirmed', true, 'emisys_php_app_scope', $rSnap, 'PriceCalculator::YEN_PER_HOUR', true),
                new AtlasFactRecord('f.q006.fixed', 'formally_fixed_or_delegated', false, 'emisys_php_app_scope', $rSnap, 'PriceCalculator::YEN_PER_HOUR', true),
            ],
            evidences: [
                new DiagnosisEvidence('ev.q006.marker', DiagnosisEvidence::KIND_MARKER_OBSERVATION, 'KARI(Q-006) remains at L14', $rSnap, new SourceRange($rSnap, 'app/PriceCalculator.php', 14, 14, $priceHash)),
            ],
            lifecycle: new DiagnosisLifecycleState(placeholderCandidatePresent: true, markerPresent: true, codeChanged: true),
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $q006Bundle->diagnosisResult->status);
        self::assertTrue($q006Bundle->questionRequired);
        $q006Payload = $q006Bundle->toPerturbPayload();
        $constHint = null;
        foreach ($q006Payload['probe_compatibility_matrix'] as $p) {
            if ($p['probe_key'] === 'constantization_refactor_hint') {
                $constHint = $p;
            }
        }
        self::assertNotNull($constHint);
        self::assertTrue($constHint['is_nondeterministic_overlap']);

        // Q-008 marked: database/schema.sql is out of PHP analysis scope -> NotApplicableOutOfScope + HoldCoverage!
        $marked = $this->extractC4('marked');
        $mSnap = $marked->graph->snapshot;
        $sqlHash = $this->fileHash($marked, 'database/schema.sql');
        $q008Bundle = $assembler->assembleAndDiagnose(AtlasDiagnosisRequest::fromExtractionResult(
            target: new DiagnosisTarget(
                snapshot: $mSnap,
                structureRef: null,
                focusLocation: new SourceRange($mSnap, 'database/schema.sql', 12, 13, $sqlHash),
                targetGranularity: DiagnosisTarget::GRANULARITY_OUT_OF_SCOPE_FILE,
                scopeDescription: 'C4 marked Q-008 database/schema.sql phone NULL',
                kariCode: 'Q-008',
            ),
            extractionResult: $marked,
            registry: $catalog,
            scope: 'emisys_php_app_scope',
            targetId: 'database/schema.sql:L12-13',
            lifecycle: new DiagnosisLifecycleState(placeholderCandidatePresent: true, markerPresent: true),
        ));
        self::assertSame([], $q008Bundle->matchedRuleIds);
        foreach ($q008Bundle->patternEvaluations as $e) {
            self::assertSame(AtlasApplicabilityStatus::NotApplicableOutOfScope, $e->applicabilityStatus);
        }
        self::assertSame(DiagnosisStatus::HoldCoverage, $q008Bundle->diagnosisResult->status);
        self::assertContains('target_file_excluded_or_unanalyzed_in_php_scope', $q008Bundle->diagnosisResult->analysisCoverageGaps);
    }
}
