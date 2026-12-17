<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Atlas\AtlasAdoptionRecord;
use App\MosaicCode\Atlas\AtlasApplicabilityEvaluator;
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
use App\MosaicCode\Graph\AnalysisCoverage;
use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\CoverageClaim;
use App\MosaicCode\Graph\CoverageReport;
use App\MosaicCode\Graph\FileAnalysisStatus;
use App\MosaicCode\Graph\FileCoverageRecord;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\GraphScopeValidator;
use App\MosaicCode\Graph\GraphVerificationReport;
use App\MosaicCode\Graph\ManifestFileEntry;
use App\MosaicCode\Graph\RelationCoverageRecord;
use App\MosaicCode\Graph\RelationCoverageStatus;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\SourceRange;
use App\MosaicCode\Graph\StructureNode;
use App\MosaicCode\Graph\StructureRef;
use App\MosaicCode\Graph\StructureType;
use App\MosaicCode\Graph\Traversal\GraphExplorer;
use App\MosaicCode\Graph\Traversal\TraversalDirection;
use App\MosaicCode\Graph\Traversal\TraversalInput;
use App\MosaicCode\Graph\Traversal\TraversalMode;
use App\MosaicCode\Graph\Traversal\TraversalQuery;
use App\MosaicCode\Graph\TypedEdge;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * EC-A01 / EC-A01-R boundary suite, OBS-G3-R4-01 label-independent policy guard,
 * 512-state composite finite oracle, adversarial controls (Section 13),
 * and PT-01 / Perturb / PR #56 C5 payload contract tests (G3-P02 / Sections 5–15).
 */
final class StructureAtlasEcBoundaryTest extends TestCase
{
    private static function fixtureSource(): string
    {
        return str_repeat('
', 9).'return 10;
'.str_repeat('
', 40);
    }

    /**
     * @return array{0: SnapshotId, 1: GraphResult, 2: DiagnosisTarget, 3: CoverageReport, 4: AnalysisTargetManifest, 5: string, 6: GraphVerificationReport}
     */
    private function syntheticGraph(string $tag = 's1', bool $declaredCovered = true): array
    {
        $s = new SnapshotId('atlas-ec', "imp-{$tag}", "run-{$tag}", "rev-{$tag}", 'root');
        $hash = hash('sha256', self::fixtureSource());

        $graph = new GraphResult(
            $s,
            [
                new StructureNode(new StructureRef($s, 'file:src/Fee.php'), StructureType::File, new SourceRange($s, 'src/Fee.php', 1, 50, $hash)),
                new StructureNode(new StructureRef($s, 'class:Fee'), StructureType::ClassDefinition, new SourceRange($s, 'src/Fee.php', 3, 48, $hash)),
                new StructureNode(new StructureRef($s, 'method:Fee::calc'), StructureType::Method, new SourceRange($s, 'src/Fee.php', 5, 15, $hash)),
                new StructureNode(new StructureRef($s, 'method:Fee::bill'), StructureType::Method, new SourceRange($s, 'src/Fee.php', 17, 25, $hash)),
                new StructureNode(new StructureRef($s, 'method:Fee::display'), StructureType::Method, new SourceRange($s, 'src/Fee.php', 27, 35, $hash)),
            ],
            [
                new TypedEdge('e.c1', new StructureRef($s, 'file:src/Fee.php'), new StructureRef($s, 'class:Fee'), RelationType::Contains, new SourceRange($s, 'src/Fee.php', 3, 48, $hash)),
                new TypedEdge('e.c2', new StructureRef($s, 'class:Fee'), new StructureRef($s, 'method:Fee::calc'), RelationType::Contains, new SourceRange($s, 'src/Fee.php', 5, 15, $hash)),
                new TypedEdge('e.call1', new StructureRef($s, 'method:Fee::bill'), new StructureRef($s, 'method:Fee::calc'), RelationType::Calls, new SourceRange($s, 'src/Fee.php', 20, 20, $hash)),
                new TypedEdge('e.call2', new StructureRef($s, 'method:Fee::display'), new StructureRef($s, 'method:Fee::calc'), RelationType::Calls, new SourceRange($s, 'src/Fee.php', 30, 30, $hash)),
            ],
            AnalysisCoverage::Unestablished,
        );

        $manifest = new AnalysisTargetManifest(
            snapshot: $s,
            files: [
                new ManifestFileEntry($s, 'src/Fee.php', $hash, 50),
            ],
            declaredStructureTypes: [StructureType::File, StructureType::ClassDefinition, StructureType::Method],
            declaredRelationTypes: [RelationType::Contains, RelationType::Calls],
        );

        $covRep = new CoverageReport(
            snapshot: $s,
            claimedStatus: $declaredCovered ? CoverageClaim::CompleteForDeclaredScope : CoverageClaim::Partial,
            fileRecords: [
                new FileCoverageRecord($s, 'src/Fee.php', $hash, FileAnalysisStatus::Parsed),
            ],
            relationRecords: [
                new RelationCoverageRecord($s, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope),
                new RelationCoverageRecord($s, RelationType::Calls, $declaredCovered ? RelationCoverageStatus::CoveredForDeclaredScope : RelationCoverageStatus::Partial),
            ],
        );

        $verRep = (new GraphScopeValidator)->validate($graph, $manifest, $covRep);

        $target = new DiagnosisTarget(
            snapshot: $s,
            structureRef: new StructureRef($s, 'method:Fee::calc'),
            focusLocation: new SourceRange($s, 'src/Fee.php', 10, 10, $hash),
            targetGranularity: DiagnosisTarget::GRANULARITY_EXACT_NODE,
            scopeDescription: 'Fee::calc pricing logic',
        );

        return [$s, $graph, $target, $covRep, $manifest, $hash, $verRep];
    }

    public function test_registry_rejects_conflicting_duplicate_and_preserves_competing_rules_order_independently(): void
    {
        $r1 = AtlasPatternRegistry::sa01Catalog()->get('R1', 'sa-01.v1');
        self::assertNotNull($r1);

        $reg = new AtlasPatternRegistry([$r1]);
        // Re-registering identical rule is idempotent
        $reg->register($r1);
        self::assertSame(1, $reg->count());

        // Re-registering same (id, version) with different content MUST throw (no silent overwrite!)
        $tampered = $r1->withAccepted(false);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('silent overwrite is prohibited');
        $reg->register($tampered);
    }

    public function test_competing_matched_rules_are_retained_without_mutual_exclusion_and_order_independently(): void
    {
        [$s, $graph, $target, $covRep, $manifest, , $verRep] = $this->syntheticGraph('comp', true);
        $saRules = AtlasPatternRegistry::sa01Catalog()->all();
        [$r1, $r2, $r3] = $saRules;

        $regA = new AtlasPatternRegistry([$r1, $r2, $r3]);
        $regB = new AtlasPatternRegistry([$r3, $r2, $r1]);

        $feats = [
            new AtlasFeatureObservation('pricing', FeatureOrigin::MosaicObservedStructure, $s),
            new AtlasFeatureObservation('shared_parameter', FeatureOrigin::MosaicObservedStructure, $s),
        ];
        $facts = [
            new AtlasFactRecord('f1', 'quantity_sensitive', true, 'billing', $s, 'calc', true),
            new AtlasFactRecord('f2', 'flat_rate', false, 'billing', $s, 'calc', true),
            new AtlasFactRecord('f3', 'single_value_required', true, 'billing', $s, 'calc', true),
            new AtlasFactRecord('f4', 'context_split_allowed', false, 'billing', $s, 'calc', true),
        ];

        $assembler = new AtlasDiagnosisAssembler;
        $bundleA = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: $regA,
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verRep,
            coverageReport: $covRep,
            manifest: $manifest,
            features: $feats,
            facts: $facts,
        ));
        $bundleB = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: $regB,
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verRep,
            coverageReport: $covRep,
            manifest: $manifest,
            features: array_reverse($feats),
            facts: array_reverse($facts),
        ));

        self::assertSame(['R1', 'R2'], $bundleA->matchedRuleIds);
        self::assertSame(['R1', 'R2'], $bundleA->competingMatchedRuleIds);
        self::assertFalse($bundleA->unknownOrUncataloguedStructure);
        self::assertSame($bundleA->toPerturbPayload(), $bundleB->toPerturbPayload());
    }

    public function test_obs_g3_r4_01_policy_depends_on_actual_condition_basis_not_ui_us_uc_category_label(): void
    {
        [$s, $graph, $target, $covRep, $manifest, $hash, $verRep] = $this->syntheticGraph('obs', false); // Partial coverage!
        $assembler = new AtlasDiagnosisAssembler;
        $emptyReg = new AtlasPatternRegistry;

        $evidences = [
            new DiagnosisEvidence('ev.ans', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Client confirmed value.', $s),
            new DiagnosisEvidence(
                'ev.ver',
                DiagnosisEvidence::KIND_VERIFICATION_RECORD,
                'Verified local constant.',
                $s,
                new SourceRange($s, 'src/Fee.php', 10, 10, $hash),
                verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
            ),
        ];
        $lifecycle = new DiagnosisLifecycleState(
            placeholderCandidatePresent: true,
            markerPresent: false,
            markerRemovedSincePriorSnapshot: true,
            questionCreated: true,
            answerReceived: true,
            codeChanged: true,
            fixVerified: true,
            explicitResolutionCriteriaMet: true,
        );

        // 1. Condition labeled U_I (`InformationState`) BUT actually depends on absence of unobserved code -> WAIVER DENIED!
        $uiWithAbsence = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: $emptyReg,
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verRep,
            coverageReport: $covRep,
            manifest: $manifest,
            additionalConditions: [
                new ConditionFact('cond.ui_absence', 'Labeled U_I but claims no other callers exist.', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ans', 'ev.ver']),
            ],
            additionalResolutionBases: [
                new ResolutionConditionBasis(
                    conditionId: 'cond.ui_absence',
                    requiredTargetScope: 'billing',
                    resolutionClaimScope: 'Claims no other callers exist',
                    dependsOnAbsenceOfUnobservedCode: true,
                ),
            ],
            evidences: $evidences,
            lifecycle: $lifecycle,
            requiredResolutionConditionIds: ['cond.ui_absence'],
            allowCoverageWaiver: true,
            coverageWaiverReason: 'Attempted waiver on U_I with absence claim',
            resolutionClaimScope: 'Attempted scope',
        ));
        self::assertFalse($uiWithAbsence->policyDeclaration->coverageWaiverGranted);
        self::assertTrue($uiWithAbsence->policyDeclaration->effectiveRequireCoverageForResolution);
        self::assertContains('condition_depends_on_absence_of_unobserved_code:cond.ui_absence', $uiWithAbsence->policyDeclaration->coverageWaiverDeniedReasons);
        self::assertNotSame(DiagnosisStatus::Resolved, $uiWithAbsence->diagnosisResult->status);

        // 2. Condition labeled U_I BUT requires RelationType::Calls -> WAIVER DENIED!
        $uiWithCalls = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: $emptyReg,
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verRep,
            coverageReport: $covRep,
            manifest: $manifest,
            additionalConditions: [
                new ConditionFact('cond.ui_calls', 'Labeled U_I but needs CALLS.', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ans', 'ev.ver']),
            ],
            additionalResolutionBases: [
                new ResolutionConditionBasis(
                    conditionId: 'cond.ui_calls',
                    requiredTargetScope: 'billing',
                    resolutionClaimScope: 'Needs CALLS graph',
                    requiredRelationTypes: [RelationType::Calls],
                    dependsOnAbsenceOfUnobservedCode: false,
                ),
            ],
            evidences: $evidences,
            lifecycle: $lifecycle,
            requiredResolutionConditionIds: ['cond.ui_calls'],
            allowCoverageWaiver: true,
            coverageWaiverReason: 'Attempted waiver on U_I with CALLS',
            resolutionClaimScope: 'Attempted scope',
        ));
        self::assertFalse($uiWithCalls->policyDeclaration->coverageWaiverGranted);
        self::assertTrue($uiWithCalls->policyDeclaration->effectiveRequireCoverageForResolution);
        self::assertNotSame(DiagnosisStatus::Resolved, $uiWithCalls->diagnosisResult->status);

        // 3. Condition with NO ResolutionConditionBasis -> conservative WAIVER DENIED!
        $noBasis = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: $emptyReg,
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verRep,
            coverageReport: $covRep,
            manifest: $manifest,
            additionalConditions: [
                new ConditionFact('cond.no_basis', 'Missing basis.', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ans', 'ev.ver']),
            ],
            evidences: $evidences,
            lifecycle: $lifecycle,
            requiredResolutionConditionIds: ['cond.no_basis'],
            allowCoverageWaiver: true,
            coverageWaiverReason: 'Missing basis attempt',
            resolutionClaimScope: 'Attempted scope',
        ));
        self::assertFalse($noBasis->policyDeclaration->coverageWaiverGranted);
        self::assertContains('missing_resolution_condition_basis:cond.no_basis', $noBasis->policyDeclaration->coverageWaiverDeniedReasons);
        self::assertNotSame(DiagnosisStatus::Resolved, $noBasis->diagnosisResult->status);

        // 4. Truly local condition satisfying ALL 5 PREP-R1 conditions -> WAIVER GRANTED (even under Partial coverage, gaps preserved)!
        $localValid = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: $emptyReg,
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verRep,
            coverageReport: $covRep,
            manifest: $manifest,
            additionalConditions: [
                new ConditionFact('cond.local_val', 'Pure local value confirmation.', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ans', 'ev.ver']),
            ],
            additionalResolutionBases: [
                new ResolutionConditionBasis(
                    conditionId: 'cond.local_val',
                    requiredTargetScope: 'Fee::calc L10 local literal only',
                    resolutionClaimScope: 'Local literal confirmation only; no cross-file impact claimed.',
                    requiredStructureKinds: [],
                    requiredRelationTypes: [],
                    requiredTraversalSpecs: [],
                    requiredEvidenceKinds: [DiagnosisEvidence::KIND_CLIENT_ANSWER, DiagnosisEvidence::KIND_VERIFICATION_RECORD],
                    dependsOnAbsenceOfUnobservedCode: false,
                ),
            ],
            evidences: $evidences,
            lifecycle: $lifecycle,
            requiredResolutionConditionIds: ['cond.local_val'],
            allowCoverageWaiver: true,
            coverageWaiverReason: 'local_value_only_no_cross_file_relation_claim',
            resolutionClaimScope: 'Local literal confirmation only; no cross-file impact claimed.',
        ));
        self::assertTrue($localValid->policyDeclaration->coverageWaiverGranted);
        self::assertFalse($localValid->policyDeclaration->effectiveRequireCoverageForResolution);
        self::assertSame(DiagnosisStatus::Resolved, $localValid->diagnosisResult->status);
        self::assertSame(AtlasDiagnosisBundle::RESOLUTION_CLASS_RESOLVED_PLACEHOLDER, $localValid->resolutionClassification);
        self::assertContains('source_analysis_verdict:partial', $localValid->diagnosisResult->analysisCoverageGaps);
    }

    public function test_ec_a01r_512_state_composite_resolution_gate_oracle(): void
    {
        // Mirrors EC-A01-R 2^9 = 512 finite combinations against an independent `all($bits)` predicate:
        // Bits: [repaired(verPassed), approved(clientAns), markerClear, coverageOk, ruleAdopted, nonConflicted, explicitCriteria, auditsComplete, contractPinned]
        [$sCov, $gCov, $tCov, $covFull, $mCov, $hash, $vCov] = $this->syntheticGraph('o512-cov', true);
        [$sPart, $gPart, $tPart, $covPart, $mPart, , $vPart] = $this->syntheticGraph('o512-part', false);

        $r1 = AtlasPatternRegistry::sa01Catalog()->get('R1', 'sa-01.v1');
        self::assertNotNull($r1);
        $reg = new AtlasPatternRegistry([$r1]);
        $assembler = new AtlasDiagnosisAssembler;
        $explorer = new GraphExplorer;

        $travCov = $explorer->explore(
            new TraversalInput($gCov, $vCov, $covFull, $mCov),
            new TraversalQuery(TraversalMode::BackwardReachability, new StructureRef($sCov, 'method:Fee::calc'), TraversalDirection::Backward, [RelationType::Calls]),
        );
        $travPart = $explorer->explore(
            new TraversalInput($gPart, $vPart, $covPart, $mPart),
            new TraversalQuery(TraversalMode::BackwardReachability, new StructureRef($sPart, 'method:Fee::calc'), TraversalDirection::Backward, [RelationType::Calls]),
        );

        $total = 0;
        $resolvedCount = 0;

        for ($mask = 0; $mask < 512; $mask++) {
            $verPassed = (bool) (($mask >> 0) & 1);
            $approved = (bool) (($mask >> 1) & 1);
            $markerClear = (bool) (($mask >> 2) & 1);
            $coverageOk = (bool) (($mask >> 3) & 1);
            $adopted = (bool) (($mask >> 4) & 1);
            $nonConflicted = (bool) (($mask >> 5) & 1);
            $explicitCriteria = (bool) (($mask >> 6) & 1);
            $auditsComplete = (bool) (($mask >> 7) & 1);
            $contractPinned = (bool) (($mask >> 8) & 1);

            $s = $coverageOk ? $sCov : $sPart;
            $g = $coverageOk ? $gCov : $gPart;
            $t = $coverageOk ? $tCov : $tPart;
            $cov = $coverageOk ? $covFull : $covPart;
            $m = $coverageOk ? $mCov : $mPart;
            $vRep = $coverageOk ? $vCov : $vPart;
            $trav = $coverageOk ? $travCov : $travPart;

            $facts = [
                new AtlasFactRecord('f.qs', 'quantity_sensitive', true, 'billing', $s, 'calc', true),
                new AtlasFactRecord('f.fr', 'flat_rate', false, 'billing', $s, 'calc', true),
                new AtlasFactRecord('f.tr', 'temporary_record', true, 'billing', $s, 'calc', true),
                new AtlasFactRecord('f.dr', 'dependence_required', true, 'billing', $s, 'calc', true),
            ];
            if ($auditsComplete) {
                $facts[] = new AtlasFactRecord('f.dc', 'delegated_choice', false, 'billing', $s, 'calc', true);
            }
            if (! $nonConflicted) {
                $facts[] = new AtlasFactRecord('f.conflict', 'flat_rate', true, 'billing', $s, 'calc', true);
            }

            $evidences = [];
            $supportingIds = [];
            if ($approved) {
                $evidences[] = new DiagnosisEvidence('ev.spec', DiagnosisEvidence::KIND_SPECIFICATION, 'Approved formula spec', $s);
                $supportingIds[] = 'ev.spec';
            }
            $evidences[] = new DiagnosisEvidence(
                'ev.ver',
                DiagnosisEvidence::KIND_VERIFICATION_RECORD,
                'Verification record',
                $s,
                new SourceRange($s, 'src/Fee.php', 10, 10, $hash),
                verificationOutcome: $verPassed ? DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED : null, // C2: null MUST NOT pass!
            );
            $supportingIds[] = 'ev.ver';

            $bundle = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
                target: $t,
                graph: $g,
                registry: $reg,
                scope: 'billing',
                targetId: 'calc',
                verificationReport: $vRep,
                coverageReport: $cov,
                manifest: $m,
                features: [new AtlasFeatureObservation('pricing', FeatureOrigin::SyntheticTestFeature, $s)],
                facts: $facts,
                adoptionsByRuleId: $adopted ? ['R1' => AtlasAdoptionRecord::forRule($r1, 'billing', $s, 'calc', true, 'fixture_owner', target: $t)] : [],
                behavioralObservationsByRuleId: ['R1' => [$verPassed]],
                traversalResults: [$trav],
                additionalConditions: [
                    new ConditionFact('output_depends_on_x', 'Output depends on x', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_SATISFIED, $supportingIds),
                ],
                evidences: $evidences,
                lifecycle: new DiagnosisLifecycleState(
                    placeholderCandidatePresent: true,
                    markerPresent: ! $markerClear,
                    markerRemovedSincePriorSnapshot: $markerClear,
                    questionCreated: true,
                    answerReceived: $approved,
                    codeChanged: true,
                    fixVerified: $verPassed,
                    explicitResolutionCriteriaMet: $explicitCriteria,
                ),
                requiredResolutionConditionIds: ['output_depends_on_x'],
                requireMarkerRemovalForResolution: true,
                auditContractPinned: $contractPinned,
            ));

            $oracle = $verPassed && $approved && $markerClear && $coverageOk && $adopted && $nonConflicted && $explicitCriteria && $auditsComplete && $contractPinned;
            $actualResolved = $bundle->diagnosisResult->status === DiagnosisStatus::Resolved && ! $bundle->policyConflictDetected;

            self::assertSame($oracle, $actualResolved, "512-state oracle mismatch at mask={$mask}");
            if ($actualResolved) {
                $resolvedCount++;
            }
            $total++;
        }

        self::assertSame(512, $total);
        self::assertSame(1, $resolvedCount);
    }

    public function test_adversarial_controls_self_support_cross_snapshot_strict_types_relation_obligations_and_perturb_payload(): void
    {
        [$s, $graph, $target, $covRep, $manifest, $hash, $verRep] = $this->syntheticGraph('adv', true);
        $staleSnap = new SnapshotId('atlas-ec', 'imp-adv', 'run-adv', 'rev-old', 'root');
        $assembler = new AtlasDiagnosisAssembler;
        $saReg = AtlasPatternRegistry::sa01Catalog();

        // 1. Self-support & unanalyzed features MUST NOT match patterns or forge verified evidence
        $selfSupportBundle = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: $saReg,
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verRep,
            coverageReport: $covRep,
            manifest: $manifest,
            features: [
                new AtlasFeatureObservation('pricing', FeatureOrigin::AtlasInferredCandidate, $s),
                new AtlasFeatureObservation('shared_parameter', FeatureOrigin::UnanalyzedOrUnknown, $s),
            ],
            evidences: [
                new DiagnosisEvidence(
                    'ev.forged',
                    DiagnosisEvidence::KIND_VERIFICATION_RECORD,
                    'Attempted self-supporting verification from Atlas candidate',
                    $s,
                    attributes: ['atlas_origin' => FeatureOrigin::AtlasInferredCandidate->value],
                    verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
                ),
            ],
            lifecycle: new DiagnosisLifecycleState(explicitResolutionCriteriaMet: true, fixVerified: true),
        ));
        self::assertSame([], $selfSupportBundle->matchedRuleIds);
        self::assertTrue($selfSupportBundle->unknownOrUncataloguedStructure);
        self::assertContains('rejected_self_supporting_or_unanalyzed_evidence:ev.forged', $selfSupportBundle->atlasWarnings);
        self::assertNotSame(DiagnosisStatus::Resolved, $selfSupportBundle->diagnosisResult->status);

        // 2. Cross-snapshot feature is ignored (stale candidate reuse prevented)
        $staleFeatEval = (new AtlasApplicabilityEvaluator)->evaluateRule(
            $saReg->get('R1', 'sa-01.v1'),
            [new AtlasFeatureObservation('pricing', FeatureOrigin::MosaicObservedStructure, $staleSnap)],
            [],
            true,
            'billing',
            $s,
            'calc',
        );
        self::assertSame(AtlasEvaluationState::NoMatch, $staleFeatEval->sa01State);
        self::assertContains('ignored_cross_snapshot_feature:pricing', $staleFeatEval->applicabilityNotes);

        // 3. Explicit cross-structure relation obligation enforced ONLY when declared (EC-A01-R)
        $withRelObligation = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: new AtlasPatternRegistry,
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verRep,
            coverageReport: $covRep,
            manifest: $manifest,
            additionalConditions: [
                new ConditionFact('cond.local_ok', 'Local ok', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ok']),
            ],
            evidences: [
                new DiagnosisEvidence('ev.ok', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Local verified', $s, new SourceRange($s, 'src/Fee.php', 10, 10, $hash), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED),
                new DiagnosisEvidence('ev.rel_fail', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'bill=10 vs display=19 mismatch', $s, new SourceRange($s, 'src/Fee.php', 27, 35, $hash), applicableConditionIds: ['cond.bill_eq_display'], verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_FAILED),
            ],
            lifecycle: new DiagnosisLifecycleState(codeChanged: true, fixVerified: true, explicitResolutionCriteriaMet: true),
            requiredResolutionConditionIds: ['cond.local_ok'],
            explicitRelationObligations: [
                new ConditionFact('cond.bill_eq_display', 'bill and display must produce equal output', DeficiencyCategory::CriteriaConstraint, ConditionFact::STATUS_KNOWN_UNSATISFIED, [], ['ev.rel_fail']),
            ],
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $withRelObligation->diagnosisResult->status);

        // Without explicit relation obligation, arbitrary cross-consumer equality is NOT forced (EC-A01-R `unrequired_equality`)
        $withoutRelObligation = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: new AtlasPatternRegistry,
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verRep,
            coverageReport: $covRep,
            manifest: $manifest,
            additionalConditions: [
                new ConditionFact('cond.local_ok', 'Local ok', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ok']),
            ],
            evidences: [
                new DiagnosisEvidence('ev.ok', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Local verified', $s, new SourceRange($s, 'src/Fee.php', 10, 10, $hash), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED),
            ],
            lifecycle: new DiagnosisLifecycleState(codeChanged: true, fixVerified: true, explicitResolutionCriteriaMet: true),
            requiredResolutionConditionIds: ['cond.local_ok'],
        ));
        self::assertSame(DiagnosisStatus::Resolved, $withoutRelObligation->diagnosisResult->status);
        self::assertSame(AtlasDiagnosisBundle::RESOLUTION_CLASS_COMPLIANT_WITHOUT_PLACEHOLDER, $withoutRelObligation->resolutionClassification);
        self::assertFalse($withoutRelObligation->questionRequired); // EC-A01-R `approved_fixed_question`

        $target = new DiagnosisTarget($s, $target->structureRef, $target->focusLocation, $target->targetGranularity, $target->scopeDescription, 'Q-001');
        // 4. PT-01 overlapping nondeterministic probe & PR #56 C5 payload verification
        $perturbBundle = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: $saReg,
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verRep,
            coverageReport: $covRep,
            manifest: $manifest,
            features: [new AtlasFeatureObservation('pricing', FeatureOrigin::MosaicObservedStructure, $s)],
            facts: [
                new AtlasFactRecord('f1', 'quantity_sensitive', true, 'billing', $s, 'calc', true),
                new AtlasFactRecord('f2', 'flat_rate', false, 'billing', $s, 'calc', true),
            ],
            questionSourceContents: self::fixtureSource(),
            c5QuestionContext: [
                'code' => 'Q-001',
                'description' => '料金計算が定額か従量か未確定',
                'reason' => '数量依存の有無を確認したい',
                'alternatives' => ['固定料金', '数量に応じた計算'],
                'file' => 'src/Fee.php',
                'snippet' => 'return 10;',
            ],
        ));
        $payload = $perturbBundle->toPerturbPayload();
        self::assertFalse($payload['condition_dependencies_inferred_by_sda']);
        self::assertNotEmpty($payload['condition_dependencies']);
        self::assertFalse($payload['guarantee_limitations']['eidora_canonical_equivalence_claimed']);
        self::assertFalse($payload['guarantee_limitations']['direct_sda_bypass_covered_by_atlas_guard']);
        self::assertTrue($payload['question_required']);
        self::assertSame('Q-001', $payload['c5_question_context']['code']);
        self::assertContains('hyp.other_unidentified', $payload['sda_summary']['surviving_hypothesis_ids']);

        // Confirm PT-01 `hint` probe retains nondeterministic ['0', '1'] overlap without binary compression
        $hintProbe = null;
        foreach ($payload['probe_compatibility_matrix'] as $p) {
            if ($p['probe_key'] === 'hint') {
                $hintProbe = $p;
            }
        }
        self::assertNotNull($hintProbe);
        self::assertTrue($hintProbe['is_nondeterministic_overlap']);
        self::assertSame(['0', '1'], $hintProbe['allowed_outcomes_by_hypothesis_id']['hyp.value_temp']);
        self::assertSame(['0', '1'], $hintProbe['allowed_outcomes_by_hypothesis_id']['hyp.formula_temp']);

        // 5. Strict runtime type & legacy C5 key rejection (EC-A01-R `coverage_string_false` / Section 15)
        $rejectedCoercions = 0;
        try {
            new AtlasFactRecord('bad', 'k', 'false', 'billing', $s, 'calc', true);
        } catch (InvalidArgumentException) {
            $rejectedCoercions++;
        }
        try {
            new AtlasAdoptionRecord('R1', 'c', 'billing', $s, 'calc', 1, 'fixture_owner', 'sa-01.v1', str_repeat('a', 64));
        } catch (InvalidArgumentException) {
            $rejectedCoercions++;
        }
        try {
            new AtlasDiagnosisRequest($target, $graph, $saReg, 'billing', 'calc', mappingEstablished: 'false');
        } catch (InvalidArgumentException) {
            $rejectedCoercions++;
        }
        try {
            new AtlasDiagnosisRequest($target, $graph, $saReg, 'billing', 'calc', c5QuestionContext: ['rephrased_question' => 'legacy']);
        } catch (InvalidArgumentException) {
            $rejectedCoercions++;
        }
        try {
            new AtlasDiagnosisRequest($target, $graph, $saReg, 'billing', 'calc', c5QuestionContext: ['question_revision' => 'q-r1']);
        } catch (InvalidArgumentException) {
            $rejectedCoercions++;
        }
        self::assertSame(5, $rejectedCoercions);

        // 6. Out-of-scope target is flagged NotApplicableOutOfScope (never matched)
        $oosTarget = new DiagnosisTarget($s, null, new SourceRange($s, 'db/schema.sql', 1, 2, $hash), DiagnosisTarget::GRANULARITY_OUT_OF_SCOPE_FILE, 'SQL');
        $oosEval = (new AtlasApplicabilityEvaluator)->evaluateRule($saReg->get('R1', 'sa-01.v1'), [new AtlasFeatureObservation('pricing', FeatureOrigin::MosaicObservedStructure, $s)], [], true, 'billing', $s, 'sql', $oosTarget);
        self::assertSame(AtlasApplicabilityStatus::NotApplicableOutOfScope, $oosEval->applicabilityStatus);
        self::assertSame(AtlasEvaluationState::NoMatch, $oosEval->sa01State);
    }
}
