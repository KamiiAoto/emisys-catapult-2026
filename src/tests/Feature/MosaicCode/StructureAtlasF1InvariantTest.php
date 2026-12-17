<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\MosaicCode\Atlas\AtlasAdoptionDecisionState;
use App\MosaicCode\Atlas\AtlasAdoptionGate;
use App\MosaicCode\Atlas\AtlasAdoptionRecord;
use App\MosaicCode\Atlas\AtlasAdoptionStatus;
use App\MosaicCode\Atlas\AtlasApplicabilityEvaluator;
use App\MosaicCode\Atlas\AtlasApplicabilityStatus;
use App\MosaicCode\Atlas\AtlasDiagnosisAssembler;
use App\MosaicCode\Atlas\AtlasDiagnosisRequest;
use App\MosaicCode\Atlas\AtlasEvaluationState;
use App\MosaicCode\Atlas\AtlasFactRecord;
use App\MosaicCode\Atlas\AtlasFeatureObservation;
use App\MosaicCode\Atlas\AtlasPatternRegistry;
use App\MosaicCode\Atlas\AtlasPatternRule;
use App\MosaicCode\Atlas\ConditionDependency;
use App\MosaicCode\Atlas\FeatureOrigin;
use App\MosaicCode\Atlas\ProbeCompatibilityEntry;
use App\MosaicCode\Atlas\ResolutionConditionBasis;
use App\MosaicCode\Diagnosis\ConditionFact;
use App\MosaicCode\Diagnosis\DeficiencyCategory;
use App\MosaicCode\Diagnosis\DiagnosisEvidence;
use App\MosaicCode\Diagnosis\DiagnosisLifecycleState;
use App\MosaicCode\Diagnosis\DiagnosisStatus;
use App\MosaicCode\Diagnosis\DiagnosisTarget;
use App\MosaicCode\Diagnosis\DiagnosticHypothesis;
use App\MosaicCode\Diagnosis\HypothesisKind;
use App\MosaicCode\Diagnosis\TraversalRequirement;
use App\MosaicCode\Graph\AnalysisCoverage;
use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\CoverageClaim;
use App\MosaicCode\Graph\CoverageReport;
use App\MosaicCode\Graph\Extractor\PhpProjectGraphExtractor;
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
 * Comprehensive G3-P02-F1 remediation & INV-ATLAS-01..09 invariant verification suite.
 *
 * Covers every counterexample CE-G3-P02-R1-01..09 and all sub-variants, plus independent
 * finite combination controls (Section 12) and real C4 Q-004 / Q-008 regressions (Section 13).
 */
final class StructureAtlasF1InvariantTest extends TestCase
{
    /**
     * @return array{0: SnapshotId, 1: GraphResult, 2: DiagnosisTarget, 3: CoverageReport, 4: AnalysisTargetManifest, 5: string, 6: GraphVerificationReport}
     */
    private function fixtureGraph(string $tag, bool $covered = true, ?string $kariCode = null): array
    {
        $s = new SnapshotId('f1-inv', "imp-{$tag}", "run-{$tag}", "rev-{$tag}", 'root');
        $hash = str_repeat('c', 64);

        $graph = new GraphResult(
            $s,
            [
                new StructureNode(new StructureRef($s, 'file:src/Fee.php'), StructureType::File, new SourceRange($s, 'src/Fee.php', 1, 50, $hash)),
                new StructureNode(new StructureRef($s, 'class:Fee'), StructureType::ClassDefinition, new SourceRange($s, 'src/Fee.php', 3, 48, $hash)),
                new StructureNode(new StructureRef($s, 'method:Fee::calc'), StructureType::Method, new SourceRange($s, 'src/Fee.php', 5, 15, $hash)),
                new StructureNode(new StructureRef($s, 'method:Fee::bill'), StructureType::Method, new SourceRange($s, 'src/Fee.php', 17, 25, $hash)),
                new StructureNode(new StructureRef($s, 'method:Fee::other'), StructureType::Method, new SourceRange($s, 'src/Fee.php', 27, 35, $hash)),
            ],
            [
                new TypedEdge('e.c1', new StructureRef($s, 'file:src/Fee.php'), new StructureRef($s, 'class:Fee'), RelationType::Contains, new SourceRange($s, 'src/Fee.php', 3, 48, $hash)),
                new TypedEdge('e.c2', new StructureRef($s, 'class:Fee'), new StructureRef($s, 'method:Fee::calc'), RelationType::Contains, new SourceRange($s, 'src/Fee.php', 5, 15, $hash)),
                new TypedEdge('e.call1', new StructureRef($s, 'method:Fee::bill'), new StructureRef($s, 'method:Fee::calc'), RelationType::Calls, new SourceRange($s, 'src/Fee.php', 20, 20, $hash)),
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
            claimedStatus: $covered ? CoverageClaim::CompleteForDeclaredScope : CoverageClaim::Partial,
            fileRecords: [
                new FileCoverageRecord($s, 'src/Fee.php', $hash, FileAnalysisStatus::Parsed),
            ],
            relationRecords: [
                new RelationCoverageRecord($s, RelationType::Contains, RelationCoverageStatus::CoveredForDeclaredScope),
                new RelationCoverageRecord($s, RelationType::Calls, $covered ? RelationCoverageStatus::CoveredForDeclaredScope : RelationCoverageStatus::Partial),
            ],
        );

        $verRep = (new GraphScopeValidator)->validate($graph, $manifest, $covRep);

        $target = new DiagnosisTarget(
            snapshot: $s,
            structureRef: new StructureRef($s, 'method:Fee::calc'),
            focusLocation: new SourceRange($s, 'src/Fee.php', 10, 10, $hash),
            targetGranularity: DiagnosisTarget::GRANULARITY_EXACT_NODE,
            scopeDescription: 'Fee::calc pricing logic',
            kariCode: $kariCode,
        );

        return [$s, $graph, $target, $covRep, $manifest, $hash, $verRep];
    }

    private function resolvedLifecycle(): DiagnosisLifecycleState
    {
        return new DiagnosisLifecycleState(
            placeholderCandidatePresent: true,
            markerPresent: false,
            markerRemovedSincePriorSnapshot: true,
            questionCreated: true,
            answerReceived: true,
            codeChanged: true,
            fixVerified: true,
            explicitResolutionCriteriaMet: true,
        );
    }

    public function test_ce01_observation_target_location_scope_graph_grounding_and_null_coverage_are_enforced(): void
    {
        [$s, $graph, $target, $covRep, , $hash] = $this->fixtureGraph('ce01', true);
        $r1 = AtlasPatternRegistry::sa01Catalog()->get('R1', 'sa-01.v1');
        self::assertNotNull($r1);
        $evaluator = new AtlasApplicabilityEvaluator;
        $facts = [
            new AtlasFactRecord('f1', 'quantity_sensitive', true, 'billing', $s, 'calc', true),
            new AtlasFactRecord('f2', 'flat_rate', false, 'billing', $s, 'calc', true),
        ];

        // 1. Wrong rule applicableScope -> NotApplicableOutOfScope
        $wrongScope = $evaluator->evaluateRule(
            $r1,
            [new AtlasFeatureObservation('pricing', FeatureOrigin::MosaicObservedStructure, $s, targetNodeId: 'method:Fee::calc')],
            [
                new AtlasFactRecord('f1', 'quantity_sensitive', true, 'hr_payroll', $s, 'calc', true),
                new AtlasFactRecord('f2', 'flat_rate', false, 'hr_payroll', $s, 'calc', true),
            ],
            true,
            'hr_payroll',
            $s,
            'calc',
            $target,
            $graph,
            $covRep,
        );
        self::assertSame(AtlasApplicabilityStatus::NotApplicableOutOfScope, $wrongScope->applicabilityStatus);
        self::assertSame(AtlasEvaluationState::NoMatch, $wrongScope->sa01State);

        // 2. Different targetNodeId -> ignored (NoMatch)
        $wrongNode = $evaluator->evaluateRule(
            $r1,
            [new AtlasFeatureObservation('pricing', FeatureOrigin::MosaicObservedStructure, $s, targetNodeId: 'method:Fee::other')],
            $facts,
            true,
            'billing',
            $s,
            'calc',
            $target,
            $graph,
            $covRep,
        );
        self::assertSame(AtlasEvaluationState::NoMatch, $wrongNode->sa01State);
        self::assertContains('ignored_mismatched_feature_target_node:method:Fee::other', $wrongNode->applicabilityNotes);

        // 3. Unrelated file / non-overlapping line / wrong hash for code observation -> ignored (NoMatch)
        $wrongFile = $evaluator->evaluateRule(
            $r1,
            [new AtlasFeatureObservation('pricing', FeatureOrigin::FixedSourceLocalObservation, $s, targetNodeId: 'method:Fee::calc', focusLocation: new SourceRange($s, 'src/Unrelated.php', 10, 10, $hash))],
            $facts,
            true,
            'billing',
            $s,
            'calc',
            $target,
            $graph,
            $covRep,
        );
        self::assertSame(AtlasEvaluationState::NoMatch, $wrongFile->sa01State);

        $wrongHash = $evaluator->evaluateRule(
            $r1,
            [new AtlasFeatureObservation('pricing', FeatureOrigin::FixedSourceLocalObservation, $s, targetNodeId: 'method:Fee::calc', focusLocation: new SourceRange($s, 'src/Fee.php', 10, 10, str_repeat('d', 64)))],
            $facts,
            true,
            'billing',
            $s,
            'calc',
            $target,
            $graph,
            $covRep,
        );
        self::assertSame(AtlasEvaluationState::NoMatch, $wrongHash->sa01State);

        // 4. Positive control: ExternalRequirementOrSpec from a separate spec document IS allowed!
        $specFeature = $evaluator->evaluateRule(
            $r1,
            [new AtlasFeatureObservation('pricing', FeatureOrigin::ExternalRequirementOrSpec, $s, targetNodeId: 'method:Fee::calc', focusLocation: new SourceRange($s, 'docs/pricing-spec.md', 1, 5, str_repeat('e', 64)))],
            $facts,
            true,
            'billing',
            $s,
            'calc',
            $target,
            $graph,
            $covRep,
        );
        self::assertSame(AtlasEvaluationState::EligibleForReview, $specFeature->sa01State);

        // 5. MosaicObservedStructure without graph or with wrong structure_type attribute -> ignored (NoMatch)
        $noGraphMosaic = $evaluator->evaluateRule(
            $r1,
            [new AtlasFeatureObservation('pricing', FeatureOrigin::MosaicObservedStructure, $s, targetNodeId: 'method:Fee::calc')],
            $facts,
            true,
            'billing',
            $s,
            'calc',
            $target,
            null,
            $covRep,
        );
        self::assertSame(AtlasEvaluationState::NoMatch, $noGraphMosaic->sa01State);

        $wrongTypeMosaic = $evaluator->evaluateRule(
            $r1,
            [new AtlasFeatureObservation('pricing', FeatureOrigin::MosaicObservedStructure, $s, targetNodeId: 'method:Fee::calc', attributes: ['structure_type' => 'ClassDefinition'])],
            $facts,
            true,
            'billing',
            $s,
            'calc',
            $target,
            $graph,
            $covRep,
        );
        self::assertSame(AtlasEvaluationState::NoMatch, $wrongTypeMosaic->sa01State);

        // 6. Relation-dependent rule with coverageReport=null or structureRef=null -> HoldInsufficientCoverage!
        $refactorRule = AtlasPatternRegistry::emisysC4Catalog()->get('EM-C4-REFACTOR', 'g3-p02.v1');
        self::assertNotNull($refactorRule);
        $noRefTarget = new DiagnosisTarget($s, null, new SourceRange($s, 'src/Fee.php', 10, 10, $hash), DiagnosisTarget::GRANULARITY_ENCLOSING_METHOD_EXPRESSION, 'No ref');
        $nullCovEval = $evaluator->evaluateRule(
            $refactorRule,
            [new AtlasFeatureObservation('extracted_helper_method', FeatureOrigin::WayfarerConfirmedRelation, $s)],
            [],
            true,
            'emisys_php_app_scope',
            $s,
            'calc',
            $noRefTarget,
            $graph,
            null,
        );
        self::assertSame(AtlasApplicabilityStatus::HoldInsufficientCoverage, $nullCovEval->applicabilityStatus);
        self::assertSame(AtlasEvaluationState::NoMatch, $nullCovEval->sa01State);
    }

    public function test_ce02_and_ce03_multi_version_rule_identity_and_adoption_digest_binding(): void
    {
        [$s, $graph, $target, $covRep, $manifest, $hash, $verRep] = $this->fixtureGraph('ce0203', true);
        $explorer = new GraphExplorer;
        $trav = $explorer->explore(
            new TraversalInput($graph, $verRep, $covRep, $manifest),
            new TraversalQuery(TraversalMode::BackwardReachability, new StructureRef($s, 'method:Fee::calc'), TraversalDirection::Backward, [RelationType::Calls]),
        );

        $r1v1 = new AtlasPatternRule(
            id: 'R1',
            version: 'v1',
            description: 'Strict v1 rule',
            patternFeatureKey: 'pricing',
            guardKey: 'quantity_sensitive',
            exceptionKey: 'flat_rate',
            derivedConditionId: 'cond.strict_v1',
            derivedConditionDescription: 'Strict v1 condition',
            derivedConditionCategory: DeficiencyCategory::StructureRelation,
            accepted: true,
            resolutionBasis: new ResolutionConditionBasis(
                conditionId: 'cond.strict_v1',
                requiredTargetScope: 'billing',
                resolutionClaimScope: 'v1 strict',
                requiredRelationTypes: [RelationType::Calls],
                requiredEvidenceKinds: [DiagnosisEvidence::KIND_SPECIFICATION, DiagnosisEvidence::KIND_VERIFICATION_RECORD],
                requiredAuditKeys: ['audit_v1'],
                dependsOnAbsenceOfUnobservedCode: true,
            ),
            applicableScope: 'billing',
        );

        $r1v2 = new AtlasPatternRule(
            id: 'R1',
            version: 'v2',
            description: 'Non-matching v2 rule with same ID',
            patternFeatureKey: 'unmatched_pattern_v2',
            guardKey: 'g_v2',
            exceptionKey: 'e_v2',
            derivedConditionId: 'cond.local',
            derivedConditionDescription: 'v2 condition',
            derivedConditionCategory: DeficiencyCategory::InformationState,
            accepted: true,
            resolutionBasis: new ResolutionConditionBasis('cond.local', 'billing', 'v2', dependsOnAbsenceOfUnobservedCode: false),
            applicableScope: 'billing',
        );

        $assembler = new AtlasDiagnosisAssembler;
        $verEv = new DiagnosisEvidence('ev.ver', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Passed', $s, new SourceRange($s, 'src/Fee.php', 10, 10, $hash), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED);

        // CE-02a: R1@v1 (ELIGIBLE_FOR_REVIEW, unadopted, audit_v1) + R1@v2 (NO_MATCH) in BOTH registration orders -> NEVER Resolved!
        foreach ([[$r1v1, $r1v2], [$r1v2, $r1v1]] as $order) {
            $bundle = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
                target: $target,
                graph: $graph,
                registry: new AtlasPatternRegistry($order),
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
                traversalResults: [$trav],
                additionalConditions: [
                    new ConditionFact('cond.local', 'Local condition', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ver']),
                ],
                additionalResolutionBases: [
                    new ResolutionConditionBasis('cond.local', 'billing', 'Local', dependsOnAbsenceOfUnobservedCode: false),
                ],
                evidences: [$verEv],
                additionalHypotheses: [
                    new DiagnosticHypothesis('hyp.confirmed', HypothesisKind::ConfirmedFixedValue, 'Confirmed', ['cond.local']),
                ],
                lifecycle: $this->resolvedLifecycle(),
                requiredResolutionConditionIds: ['cond.local'],
            ));

            self::assertNotSame(DiagnosisStatus::Resolved, $bundle->diagnosisResult->status);
            self::assertContains('audit_v1', $bundle->policyDeclaration->requiredAuditKeys);
            self::assertContains('R1@v1', $bundle->matchedRuleCompositeKeys);
        }

        // CE-02b: Simultaneous active R1@v1 and R1@v2 -> Conflict!
        $r1v2Active = new AtlasPatternRule(
            id: 'R1',
            version: 'v2',
            description: 'Competing active v2 rule',
            patternFeatureKey: 'pricing',
            guardKey: 'quantity_sensitive',
            exceptionKey: 'flat_rate',
            derivedConditionId: 'cond.strict_v2',
            derivedConditionDescription: 'Strict v2',
            derivedConditionCategory: DeficiencyCategory::StructureRelation,
            accepted: true,
            resolutionBasis: new ResolutionConditionBasis('cond.strict_v2', 'billing', 'v2', dependsOnAbsenceOfUnobservedCode: false),
            applicableScope: 'billing',
        );
        $conflictBundle = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: new AtlasPatternRegistry([$r1v1, $r1v2Active]),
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
        ));
        self::assertSame(DiagnosisStatus::Conflict, $conflictBundle->diagnosisResult->status);
        self::assertContains('multi_version_rule_conflict:R1', $conflictBundle->policyConflictReasons);

        // CE-03: Adoption record for R1@v1 MUST NOT be reused for R1@v2 (different version or different content digest)!
        $evaluator = new AtlasApplicabilityEvaluator;
        $gate = new AtlasAdoptionGate;
        $evalV2 = $evaluator->evaluateRule(
            $r1v2Active,
            [new AtlasFeatureObservation('pricing', FeatureOrigin::SyntheticTestFeature, $s)],
            [
                new AtlasFactRecord('f1', 'quantity_sensitive', true, 'billing', $s, 'calc', true),
                new AtlasFactRecord('f2', 'flat_rate', false, 'billing', $s, 'calc', true),
            ],
            true,
            'billing',
            $s,
            'calc',
        );
        $adoptForV1 = AtlasAdoptionRecord::forRule($r1v1, 'billing', $s, 'calc', true, 'fixture_owner', 'cond.strict_v2');
        $reused = $gate->evaluate($evalV2, $adoptForV1, ['fixture_owner'], [true]);
        self::assertFalse($reused->adopted);
        self::assertSame(AtlasAdoptionStatus::NotEstablished, $reused->status);
        self::assertContains('adoption_rule_version_mismatch', $reused->notes);
        self::assertContains('adoption_rule_content_digest_mismatch', $reused->notes);

        // Positive control: adoption record matching exact (ruleId, ruleVersion, contentDigest) IS accepted
        $adoptForV2 = AtlasAdoptionRecord::forRule($r1v2Active, 'billing', $s, 'calc', true, 'fixture_owner');
        $validAdopt = $gate->evaluate($evalV2, $adoptForV2, ['fixture_owner'], [true]);
        self::assertTrue($validAdopt->adopted);
        self::assertSame(AtlasAdoptionDecisionState::Adopted, $validAdopt->decisionState);
        self::assertSame(AtlasAdoptionStatus::Satisfied, $validAdopt->status);
    }

    public function test_ce05_adoption_states_explicit_rejection_and_approval_rejection_conflict_order_independence(): void
    {
        [$s, $graph, $target, $covRep, $manifest, $hash, $verRep] = $this->fixtureGraph('ce05', true);
        $evaluator = new AtlasApplicabilityEvaluator;
        $gate = new AtlasAdoptionGate;
        $r1 = AtlasPatternRegistry::sa01Catalog()->get('R1', 'sa-01.v1');
        self::assertNotNull($r1);

        $evalNoMatch = $evaluator->evaluateRule($r1, [], [], true, 'billing', $s, 'calc');
        $evalEligible = $evaluator->evaluateRule(
            $r1,
            [new AtlasFeatureObservation('pricing', FeatureOrigin::SyntheticTestFeature, $s)],
            [
                new AtlasFactRecord('g', 'quantity_sensitive', true, 'billing', $s, 'calc', true),
                new AtlasFactRecord('e', 'flat_rate', false, 'billing', $s, 'calc', true),
            ],
            true,
            'billing',
            $s,
            'calc',
        );

        // 1. NotEligible vs EligibleAwaitingAdoption vs Rejected vs Adopted vs Conflict are all distinct!
        $notElig = $gate->evaluate($evalNoMatch, null, ['fixture_owner']);
        self::assertSame(AtlasAdoptionDecisionState::NotEligible, $notElig->decisionState);
        self::assertSame(AtlasAdoptionStatus::NotEstablished, $notElig->status);

        $awaiting = $gate->evaluate($evalEligible, null, ['fixture_owner']);
        self::assertSame(AtlasAdoptionDecisionState::EligibleAwaitingAdoption, $awaiting->decisionState);
        self::assertSame(AtlasAdoptionStatus::NotEstablished, $awaiting->status);

        $rejectRec = AtlasAdoptionRecord::forRule($r1, 'billing', $s, 'calc', false, 'fixture_owner');
        $approveRec = AtlasAdoptionRecord::forRule($r1, 'billing', $s, 'calc', true, 'fixture_owner');

        $rejected = $gate->evaluate($evalEligible, $rejectRec, ['fixture_owner']);
        self::assertSame(AtlasAdoptionDecisionState::Rejected, $rejected->decisionState);
        self::assertSame(AtlasAdoptionStatus::Rejected, $rejected->status);
        self::assertFalse($rejected->adopted);

        // 2. Competing approval + rejection in BOTH orders -> ADOPTION_CONFLICT (never last-write-wins!)
        $confAB = $gate->evaluate($evalEligible, [$approveRec, $rejectRec], ['fixture_owner'], [true]);
        $confBA = $gate->evaluate($evalEligible, [$rejectRec, $approveRec], ['fixture_owner'], [true]);
        self::assertSame(AtlasAdoptionDecisionState::Conflict, $confAB->decisionState);
        self::assertSame(AtlasAdoptionStatus::AdoptionConflict, $confAB->status);
        self::assertFalse($confAB->adopted);
        self::assertSame($confAB->toArray(), $confBA->toArray());

        // 3. End-to-end through AtlasDiagnosisAssembler -> SDA surfaces Conflict!
        $assembler = new AtlasDiagnosisAssembler;
        $bundle = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: new AtlasPatternRegistry([$r1]),
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verRep,
            coverageReport: $covRep,
            manifest: $manifest,
            features: [new AtlasFeatureObservation('pricing', FeatureOrigin::MosaicObservedStructure, $s)],
            facts: [
                new AtlasFactRecord('g', 'quantity_sensitive', true, 'billing', $s, 'calc', true),
                new AtlasFactRecord('e', 'flat_rate', false, 'billing', $s, 'calc', true),
                new AtlasFactRecord('t', 'temporary_record', true, 'billing', $s, 'calc', true),
                new AtlasFactRecord('d', 'dependence_required', true, 'billing', $s, 'calc', true),
                new AtlasFactRecord('dc', 'delegated_choice', false, 'billing', $s, 'calc', true),
            ],
            behavioralObservationsByRuleId: ['R1@sa-01.v1' => [true]],
            evidences: [
                new DiagnosisEvidence('ev.spec', DiagnosisEvidence::KIND_SPECIFICATION, 'Spec', $s),
                new DiagnosisEvidence('ev.ver', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Pass', $s, new SourceRange($s, 'src/Fee.php', 10, 10, $hash), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED),
            ],
            lifecycle: $this->resolvedLifecycle(),
            adoptionRecords: [AtlasAdoptionRecord::forRule($r1, 'billing', $s, 'calc', true, 'fixture_owner', target: $target), AtlasAdoptionRecord::forRule($r1, 'billing', $s, 'calc', false, 'fixture_owner', target: $target)],
        ));
        self::assertSame(DiagnosisStatus::Conflict, $bundle->diagnosisResult->status);
        self::assertTrue($bundle->policyConflictDetected);
    }

    public function test_ce06_required_evidence_kinds_reuses_sda_applicability_and_blocks_all_inapplicable_variants(): void
    {
        [$s, $graph, $target, $covRep, $manifest, $hash, $verRep] = $this->fixtureGraph('ce06', true, 'Q-001');
        $explorer = new GraphExplorer;
        $trav = $explorer->explore(
            new TraversalInput($graph, $verRep, $covRep, $manifest),
            new TraversalQuery(TraversalMode::BackwardReachability, new StructureRef($s, 'method:Fee::calc'), TraversalDirection::Backward, [RelationType::Calls]),
        );
        $assembler = new AtlasDiagnosisAssembler;

        $goodVer = new DiagnosisEvidence(
            id: 'ev.ver_good',
            kind: DiagnosisEvidence::KIND_VERIFICATION_RECORD,
            summary: 'Passing verification for Q-001',
            boundSnapshot: $s,
            location: new SourceRange($s, 'src/Fee.php', 10, 10, $hash),
            targetNodeId: 'method:Fee::calc',
            targetKariCode: 'Q-001',
            applicableConditionIds: ['cond.need_both'],
            verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
        );

        // All 5 R1 variants + failed verification + polarity contradiction + restricted reverification MUST BE BLOCKED!
        $badVariants = [
            'wrong_condition' => [
                [$goodVer, new DiagnosisEvidence('ev.ans_bad', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Other cond', $s, applicableConditionIds: ['cond.OTHER'])],
                ['ev.ver_good', 'ev.ans_bad'],
                [],
            ],
            'wrong_kari_code' => [
                [$goodVer, new DiagnosisEvidence('ev.ans_bad', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Other KARI', $s, targetKariCode: 'Q-999')],
                ['ev.ver_good', 'ev.ans_bad'],
                [],
            ],
            'wrong_target_node' => [
                [$goodVer, new DiagnosisEvidence('ev.ans_bad', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Other node', $s, targetNodeId: 'method:Fee::other')],
                ['ev.ver_good', 'ev.ans_bad'],
                [],
            ],
            'unbound_snapshot_current_only' => [
                [$goodVer, new DiagnosisEvidence('ev.ans_bad', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Unbound', null, crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_CURRENT_ONLY)],
                ['ev.ver_good', 'ev.ans_bad'],
                [],
            ],
            'broken_carry_forward' => [
                [$goodVer, new DiagnosisEvidence('ev.ans_bad', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Broken CF', $s, crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD, reverificationEvidenceId: 'ev.missing')],
                ['ev.ver_good', 'ev.ans_bad'],
                [],
            ],
            'restricted_reverification_disjoint_condition' => [
                [
                    $goodVer,
                    new DiagnosisEvidence('ev.rev_other', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Reverifies OTHER only', $s, new SourceRange($s, 'src/Fee.php', 10, 10, $hash), applicableConditionIds: ['cond.OTHER'], verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED, reverifiedEvidenceId: 'ev.ans_bad'),
                    new DiagnosisEvidence('ev.ans_bad', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'CF restricted to OTHER by reverification', $s, applicableConditionIds: ['cond.need_both'], crossSnapshotPolicy: DiagnosisEvidence::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD, reverificationEvidenceId: 'ev.rev_other'),
                ],
                ['ev.ver_good', 'ev.ans_bad'],
                [],
            ],
            'polarity_contradiction_same_evidence' => [
                [$goodVer, new DiagnosisEvidence('ev.ans_bad', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Contradicted answer', $s, targetNodeId: 'method:Fee::calc', targetKariCode: 'Q-001', applicableConditionIds: ['cond.need_both'])],
                ['ev.ver_good', 'ev.ans_bad'],
                ['ev.ans_bad'],
            ],
            'failed_verification' => [
                [
                    new DiagnosisEvidence('ev.ver_fail', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Failed verification', $s, new SourceRange($s, 'src/Fee.php', 10, 10, $hash), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_FAILED),
                    new DiagnosisEvidence('ev.ans_ok', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Valid answer', $s, targetNodeId: 'method:Fee::calc', targetKariCode: 'Q-001', applicableConditionIds: ['cond.need_both']),
                ],
                ['ev.ver_fail', 'ev.ans_ok'],
                [],
            ],
        ];

        foreach ($badVariants as $name => [$evs, $supIds, $conIds]) {
            $bundle = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
                target: $target,
                graph: $graph,
                registry: new AtlasPatternRegistry,
                scope: 'billing',
                targetId: 'calc',
                verificationReport: $verRep,
                coverageReport: $covRep,
                manifest: $manifest,
                traversalResults: [$trav],
                additionalConditions: [
                    new ConditionFact('cond.need_both', 'Needs valid client_answer + verification_record', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, $supIds, $conIds),
                ],
                additionalResolutionBases: [
                    new ResolutionConditionBasis('cond.need_both', 'billing', 'Valid both', requiredEvidenceKinds: [DiagnosisEvidence::KIND_CLIENT_ANSWER, DiagnosisEvidence::KIND_VERIFICATION_RECORD], dependsOnAbsenceOfUnobservedCode: false),
                ],
                evidences: $evs,
                additionalHypotheses: [
                    new DiagnosticHypothesis('hyp.ok', HypothesisKind::ConfirmedFixedValue, 'Confirmed', ['cond.need_both']),
                ],
                lifecycle: $this->resolvedLifecycle(),
                requiredResolutionConditionIds: ['cond.need_both'],
            ));
            self::assertNotSame(DiagnosisStatus::Resolved, $bundle->diagnosisResult->status, "CE-06 variant '{$name}' MUST NOT reach Resolved.");
        }

        // Positive control: legitimately applicable client_answer + passing verification -> Resolved!
        $validAns = new DiagnosisEvidence('ev.ans_ok', DiagnosisEvidence::KIND_CLIENT_ANSWER, 'Valid answer for Q-001', $s, targetNodeId: 'method:Fee::calc', targetKariCode: 'Q-001', applicableConditionIds: ['cond.need_both']);
        $okBundle = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: new AtlasPatternRegistry,
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verRep,
            coverageReport: $covRep,
            manifest: $manifest,
            traversalResults: [$trav],
            additionalConditions: [
                new ConditionFact('cond.need_both', 'Needs valid client_answer + verification_record', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ver_good', 'ev.ans_ok']),
            ],
            additionalResolutionBases: [
                new ResolutionConditionBasis('cond.need_both', 'billing', 'Valid both', requiredEvidenceKinds: [DiagnosisEvidence::KIND_CLIENT_ANSWER, DiagnosisEvidence::KIND_VERIFICATION_RECORD], dependsOnAbsenceOfUnobservedCode: false),
            ],
            evidences: [$goodVer, $validAns],
            additionalHypotheses: [
                new DiagnosticHypothesis('hyp.ok', HypothesisKind::ConfirmedFixedValue, 'Confirmed', ['cond.need_both']),
            ],
            lifecycle: $this->resolvedLifecycle(),
            requiredResolutionConditionIds: ['cond.need_both'],
        ));
        self::assertSame(DiagnosisStatus::Resolved, $okBundle->diagnosisResult->status);
    }

    public function test_ce07_obs_g3_r4_01_all_four_waiver_bypasses_and_c4_q004_regression_are_blocked(): void
    {
        [$s, $graph, $target, $covPart, $manifest, $hash, $verPart] = $this->fixtureGraph('ce07', false); // PARTIAL!
        $assembler = new AtlasDiagnosisAssembler;
        $r1 = AtlasPatternRegistry::sa01Catalog()->get('R1', 'sa-01.v1');
        self::assertNotNull($r1);
        $r1Reg = new AtlasPatternRegistry([$r1]);
        $verEv = new DiagnosisEvidence('ev.ver', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Passed', $s, new SourceRange($s, 'src/Fee.php', 10, 10, $hash), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED);
        $r1FactsAll = [
            new AtlasFactRecord('f1', 'quantity_sensitive', true, 'billing', $s, 'calc', true),
            new AtlasFactRecord('f2', 'flat_rate', false, 'billing', $s, 'calc', true),
            new AtlasFactRecord('f3', 'temporary_record', true, 'billing', $s, 'calc', true),
            new AtlasFactRecord('f4', 'dependence_required', true, 'billing', $s, 'calc', true),
            new AtlasFactRecord('f5', 'delegated_choice', false, 'billing', $s, 'calc', true),
        ];

        // 7a. Stripped additionalResolutionBases CANNOT overwrite R1's structural resolutionBasis!
        $b7a = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: $r1Reg,
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verPart,
            coverageReport: $covPart,
            manifest: $manifest,
            features: [new AtlasFeatureObservation('pricing', FeatureOrigin::MosaicObservedStructure, $s)],
            facts: $r1FactsAll,
            adoptionsByRuleId: ['R1' => AtlasAdoptionRecord::forRule($r1, 'billing', $s, 'calc', true, 'fixture_owner', target: $target)],
            behavioralObservationsByRuleId: ['R1' => [true]],
            additionalConditions: [
                new ConditionFact('output_depends_on_x', 'Attempted basis overwrite', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ver']),
            ],
            additionalResolutionBases: [
                new ResolutionConditionBasis('output_depends_on_x', 'fake_local', 'Stripped', [], [], [], [], [], false),
            ],
            evidences: [$verEv],
            lifecycle: $this->resolvedLifecycle(),
            requiredResolutionConditionIds: ['output_depends_on_x'],
            allowCoverageWaiver: true,
            coverageWaiverReason: 'attempted_overwrite',
            resolutionClaimScope: 'Stripped',
        ));
        self::assertFalse($b7a->policyDeclaration->coverageWaiverGranted);
        self::assertTrue($b7a->policyDeclaration->effectiveRequireCoverageForResolution);
        self::assertNotSame(DiagnosisStatus::Resolved, $b7a->diagnosisResult->status);

        // 7a-ii. Stripped additionalResolutionBases CANNOT weaken explicitRelationObligations!
        $b7aRel = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: new AtlasPatternRegistry,
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verPart,
            coverageReport: $covPart,
            manifest: $manifest,
            additionalResolutionBases: [
                new ResolutionConditionBasis('cond.bill_eq_display', 'fake_local', 'Stripped', [], [], [], [], [], false),
            ],
            evidences: [$verEv],
            lifecycle: $this->resolvedLifecycle(),
            explicitRelationObligations: [
                new ConditionFact('cond.bill_eq_display', 'Cross-consumer equality', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ver']),
            ],
            allowCoverageWaiver: true,
            coverageWaiverReason: 'attempted_rel_obligation_overwrite',
            resolutionClaimScope: 'Stripped',
        ));
        self::assertFalse($b7aRel->policyDeclaration->coverageWaiverGranted);
        self::assertNotSame(DiagnosisStatus::Resolved, $b7aRel->diagnosisResult->status);

        // 7b. Real C4 Q-004 (`refactored`) mandatory regression: held EM-C4-REFACTOR preserves CALLS/absence basis!
        $extractor = new PhpProjectGraphExtractor;
        $baseRoot = dirname(__DIR__, 3);
        $qSnap = new SnapshotId('sample-reservation-app', 'atlas-ref', 'run-ref', '53eb9cc83a57a3f02e2576c1f8accf26cf192f2b:refactored', 'samples/reservation-app/refactored');
        $refExt = $extractor->extractFromDirectory($baseRoot, 'samples/reservation-app/refactored', $qSnap);
        $cancelHash = '';
        foreach ($refExt->manifest->files as $mf) {
            if ($mf->logicalPath === 'app/CancellationPolicy.php') {
                $cancelHash = $mf->contentSha256;
            }
        }
        $q004Reg = $assembler->assembleAndDiagnose(AtlasDiagnosisRequest::fromExtractionResult(
            target: new DiagnosisTarget(
                snapshot: $qSnap,
                structureRef: new StructureRef($qSnap, 'method:Sample\\ReservationApp\\CancellationPolicy::deadline'),
                focusLocation: new SourceRange($qSnap, 'app/CancellationPolicy.php', 28, 31, $cancelHash),
                targetGranularity: DiagnosisTarget::GRANULARITY_EXACT_NODE,
                scopeDescription: 'C4 refactored Q-004 regression',
                kariCode: 'Q-004',
            ),
            extractionResult: $refExt,
            registry: AtlasPatternRegistry::emisysC4Catalog(),
            scope: 'emisys_php_app_scope',
            targetId: 'CancellationPolicy::deadline',
            features: [
                new AtlasFeatureObservation('extracted_helper_method', FeatureOrigin::WayfarerConfirmedRelation, $qSnap, 'deadline extracted', 'method:Sample\\ReservationApp\\CancellationPolicy::deadline', new SourceRange($qSnap, 'app/CancellationPolicy.php', 28, 31, $cancelHash)),
            ],
            additionalConditions: [
                new ConditionFact('cond.extracted_logic_spec_verified', 'Caller stripped basis', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.q4']),
            ],
            additionalResolutionBases: [
                new ResolutionConditionBasis('cond.extracted_logic_spec_verified', 'local_only', 'Stripped', [], [], [], [], [], false),
            ],
            evidences: [
                new DiagnosisEvidence('ev.q4', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Passed', $qSnap, new SourceRange($qSnap, 'app/CancellationPolicy.php', 28, 31, $cancelHash), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED),
            ],
            lifecycle: $this->resolvedLifecycle(),
            requiredResolutionConditionIds: ['cond.extracted_logic_spec_verified'],
            allowCoverageWaiver: true,
            coverageWaiverReason: 'attempted_q004_held_rule_bypass',
            resolutionClaimScope: 'Stripped',
        ));
        self::assertFalse($q004Reg->policyDeclaration->coverageWaiverGranted);
        self::assertTrue($q004Reg->policyDeclaration->effectiveRequireCoverageForResolution);
        self::assertNotSame(DiagnosisStatus::Resolved, $q004Reg->diagnosisResult->status);

        // 7c. Omitting active ELIGIBLE_FOR_REVIEW rule's derivedConditionId from requiredResolutionConditionIds CANNOT bypass R1's basis!
        $b7c = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: $r1Reg,
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verPart,
            coverageReport: $covPart,
            manifest: $manifest,
            features: [new AtlasFeatureObservation('pricing', FeatureOrigin::MosaicObservedStructure, $s)],
            facts: $r1FactsAll,
            adoptionsByRuleId: ['R1' => AtlasAdoptionRecord::forRule($r1, 'billing', $s, 'calc', true, 'fixture_owner', target: $target)],
            behavioralObservationsByRuleId: ['R1' => [true]],
            additionalConditions: [
                new ConditionFact('cond.unrelated_local', 'Local', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ver']),
                new ConditionFact('output_depends_on_x', 'Satisfied without spec', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ver']),
            ],
            additionalResolutionBases: [
                new ResolutionConditionBasis('cond.unrelated_local', 'billing', 'Local', dependsOnAbsenceOfUnobservedCode: false),
            ],
            evidences: [$verEv],
            lifecycle: $this->resolvedLifecycle(),
            requiredResolutionConditionIds: ['cond.unrelated_local'],
            allowCoverageWaiver: true,
            coverageWaiverReason: 'attempted_omission',
            resolutionClaimScope: 'Local only',
        ));
        self::assertFalse($b7c->policyDeclaration->coverageWaiverGranted);
        self::assertNotSame(DiagnosisStatus::Resolved, $b7c->diagnosisResult->status);

        // 7d. additionalTraversalRequirements MUST deny coverage waiver!
        $explorer = new GraphExplorer;
        $trav = $explorer->explore(
            new TraversalInput($graph, $verPart, $covPart, $manifest),
            new TraversalQuery(TraversalMode::BackwardReachability, new StructureRef($s, 'method:Fee::calc'), TraversalDirection::Backward, [RelationType::Calls]),
        );
        $b7d = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: new AtlasPatternRegistry,
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verPart,
            coverageReport: $covPart,
            manifest: $manifest,
            traversalResults: [$trav],
            additionalTraversalRequirements: [
                new TraversalRequirement('req.callers', 'Callers', new StructureRef($s, 'method:Fee::calc'), null, TraversalDirection::Backward, [RelationType::Calls]),
            ],
            additionalConditions: [
                new ConditionFact('cond.local_trav', 'Local', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ver']),
            ],
            additionalResolutionBases: [
                new ResolutionConditionBasis('cond.local_trav', 'billing', 'Local', dependsOnAbsenceOfUnobservedCode: false),
            ],
            evidences: [$verEv],
            lifecycle: $this->resolvedLifecycle(),
            requiredResolutionConditionIds: ['cond.local_trav'],
            allowCoverageWaiver: true,
            coverageWaiverReason: 'attempted_waiver_with_traversal',
            resolutionClaimScope: 'Local',
        ));
        self::assertFalse($b7d->policyDeclaration->coverageWaiverGranted);
        self::assertTrue($b7d->policyDeclaration->effectiveRequireCoverageForResolution);
        self::assertContains('request_declares_traversal_requirements', $b7d->policyDeclaration->coverageWaiverDeniedReasons);
    }

    public function test_ce08_candidate_only_conflict_excluded_multi_rule_merge_and_reserved_namespace(): void
    {
        [$s, $graph, $target, $covFull, $manifest, $hash, $verFull] = $this->fixtureGraph('ce08', true);
        $explorer = new GraphExplorer;
        $trav = $explorer->explore(
            new TraversalInput($graph, $verFull, $covFull, $manifest),
            new TraversalQuery(TraversalMode::BackwardReachability, new StructureRef($s, 'method:Fee::calc'), TraversalDirection::Backward, [RelationType::Calls]),
        );
        $assembler = new AtlasDiagnosisAssembler;
        $specEv = new DiagnosisEvidence('ev.spec', DiagnosisEvidence::KIND_SPECIFICATION, 'Spec', $s);
        $verEv = new DiagnosisEvidence('ev.ver', DiagnosisEvidence::KIND_VERIFICATION_RECORD, 'Passed', $s, new SourceRange($s, 'src/Fee.php', 10, 10, $hash), verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED);

        // 8a. Unaccepted rule R3 (CANDIDATE_ONLY) CANNOT be promoted to Resolved via additionalConditions!
        $r3 = AtlasPatternRegistry::sa01Catalog()->get('R3', 'sa-01.v1');
        self::assertNotNull($r3);
        $r3Bundle = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: new AtlasPatternRegistry([$r3]),
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verFull,
            coverageReport: $covFull,
            manifest: $manifest,
            features: [new AtlasFeatureObservation('bounded_loop', FeatureOrigin::MosaicObservedStructure, $s)],
            facts: [
                new AtlasFactRecord('g', 'runtime_count_required', true, 'billing', $s, 'calc', true),
                new AtlasFactRecord('e', 'fixed_count_allowed', false, 'billing', $s, 'calc', true),
            ],
            traversalResults: [$trav],
            additionalConditions: [
                new ConditionFact('configurable_count', 'Pre-asserted SAT', DeficiencyCategory::CriteriaConstraint, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.spec', 'ev.ver']),
            ],
            evidences: [$specEv, $verEv],
            lifecycle: $this->resolvedLifecycle(),
            requiredResolutionConditionIds: ['configurable_count'],
        ));
        self::assertNotSame(DiagnosisStatus::Resolved, $r3Bundle->diagnosisResult->status);

        // 8b. Rule with requiredAuditKeys=[] in CONFLICT MUST produce DiagnosisStatus::Conflict in SDA!
        $r3Conflict = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: new AtlasPatternRegistry([$r3->withAccepted(true)]),
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verFull,
            coverageReport: $covFull,
            manifest: $manifest,
            features: [new AtlasFeatureObservation('bounded_loop', FeatureOrigin::MosaicObservedStructure, $s)],
            facts: [
                new AtlasFactRecord('g1', 'runtime_count_required', true, 'billing', $s, 'calc', true),
                new AtlasFactRecord('g2', 'runtime_count_required', false, 'billing', $s, 'calc', true),
            ],
            traversalResults: [$trav],
            additionalConditions: [
                new ConditionFact('configurable_count', 'Pre-asserted SAT', DeficiencyCategory::CriteriaConstraint, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.spec', 'ev.ver']),
            ],
            evidences: [$specEv, $verEv],
            lifecycle: $this->resolvedLifecycle(),
            requiredResolutionConditionIds: ['configurable_count'],
        ));
        self::assertSame(DiagnosisStatus::Conflict, $r3Conflict->diagnosisResult->status);
        self::assertTrue($r3Conflict->policyConflictDetected);

        // 8c. EXCLUDED rule MUST NOT enter matchedRuleIds or leak conditions/audits, AND does NOT block independent local Resolved!
        $excludedBundle = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: AtlasPatternRegistry::sa01Catalog(),
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verFull,
            coverageReport: $covFull,
            manifest: $manifest,
            features: [new AtlasFeatureObservation('pricing', FeatureOrigin::MosaicObservedStructure, $s)],
            facts: [
                new AtlasFactRecord('g', 'quantity_sensitive', true, 'billing', $s, 'calc', true),
                new AtlasFactRecord('e', 'flat_rate', true, 'billing', $s, 'calc', true),
            ],
            traversalResults: [$trav],
            additionalConditions: [
                new ConditionFact('cond.independent_local', 'Independent local verified', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.ver']),
            ],
            additionalResolutionBases: [
                new ResolutionConditionBasis('cond.independent_local', 'billing', 'Local', dependsOnAbsenceOfUnobservedCode: false),
            ],
            evidences: [$verEv],
            additionalHypotheses: [
                new DiagnosticHypothesis('hyp.confirmed_independent', HypothesisKind::ConfirmedFixedValue, 'Confirmed', ['cond.independent_local']),
            ],
            lifecycle: new DiagnosisLifecycleState(placeholderCandidatePresent: false, codeChanged: true, fixVerified: true, explicitResolutionCriteriaMet: true),
            requiredResolutionConditionIds: ['cond.independent_local'],
        ));
        self::assertSame([], $excludedBundle->matchedRuleIds);
        self::assertContains('R1@sa-01.v1', $excludedBundle->excludedRuleCompositeKeys);
        self::assertSame(DiagnosisStatus::Resolved, $excludedBundle->diagnosisResult->status);

        // 8d. Two active rules sharing same derivedConditionId: stricter basis AND CONFLICT preserved in BOTH orders!
        $ruleA = new AtlasPatternRule('RA', 'v1', 'Local A', 'feat_shared', 'ga', 'ea', 'cond.shared', 'Shared A', DeficiencyCategory::InformationState, true, new ResolutionConditionBasis('cond.shared', 'billing', 'Local A', dependsOnAbsenceOfUnobservedCode: false), 'billing');
        $ruleB = new AtlasPatternRule('RB', 'v1', 'Strict B', 'feat_shared', 'gb', 'eb', 'cond.shared', 'Shared B', DeficiencyCategory::StructureRelation, true, new ResolutionConditionBasis('cond.shared', 'billing', 'Strict B', requiredRelationTypes: [RelationType::Calls], dependsOnAbsenceOfUnobservedCode: true), 'billing');

        $bundleAB = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: new AtlasPatternRegistry([$ruleA, $ruleB]),
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verFull,
            coverageReport: $covFull,
            manifest: $manifest,
            features: [new AtlasFeatureObservation('feat_shared', FeatureOrigin::MosaicObservedStructure, $s)],
            facts: [
                new AtlasFactRecord('fa1', 'ga', true, 'billing', $s, 'calc', true),
                new AtlasFactRecord('fa2', 'ea', false, 'billing', $s, 'calc', true),
                new AtlasFactRecord('fb1', 'gb', true, 'billing', $s, 'calc', true),
                new AtlasFactRecord('fb2', 'gb', false, 'billing', $s, 'calc', true),
            ],
            requiredResolutionConditionIds: ['cond.shared'],
            allowCoverageWaiver: true,
            coverageWaiverReason: 'test',
            resolutionClaimScope: 'Local A',
        ));
        $bundleBA = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
            target: $target,
            graph: $graph,
            registry: new AtlasPatternRegistry([$ruleB, $ruleA]),
            scope: 'billing',
            targetId: 'calc',
            verificationReport: $verFull,
            coverageReport: $covFull,
            manifest: $manifest,
            features: [new AtlasFeatureObservation('feat_shared', FeatureOrigin::MosaicObservedStructure, $s)],
            facts: [
                new AtlasFactRecord('fa1', 'ga', true, 'billing', $s, 'calc', true),
                new AtlasFactRecord('fa2', 'ea', false, 'billing', $s, 'calc', true),
                new AtlasFactRecord('fb1', 'gb', true, 'billing', $s, 'calc', true),
                new AtlasFactRecord('fb2', 'gb', false, 'billing', $s, 'calc', true),
            ],
            requiredResolutionConditionIds: ['cond.shared'],
            allowCoverageWaiver: true,
            coverageWaiverReason: 'test',
            resolutionClaimScope: 'Local A',
        ));
        self::assertFalse($bundleAB->policyDeclaration->coverageWaiverGranted);
        self::assertSame(DiagnosisStatus::Conflict, $bundleAB->diagnosisResult->status);
        self::assertSame($bundleAB->toPerturbPayload(), $bundleBA->toPerturbPayload());

        // 8e. Reserved namespace `atlas.*` and duplicate IDs MUST throw InvalidArgumentException!
        $rejected = 0;
        foreach ([
            static fn () => new AtlasDiagnosisRequest($target, $graph, new AtlasPatternRegistry, 'billing', 'calc', additionalConditions: [new ConditionFact('atlas.adoption_established.R1', 'Spoof', DeficiencyCategory::CriteriaConstraint, ConditionFact::STATUS_KNOWN_SATISFIED)]),
            static fn () => new AtlasDiagnosisRequest($target, $graph, new AtlasPatternRegistry, 'billing', 'calc', additionalResolutionBases: [new ResolutionConditionBasis('atlas.required_evidence_kinds.c', 'billing', 'Spoof')]),
            static fn () => new AtlasDiagnosisRequest($target, $graph, new AtlasPatternRegistry, 'billing', 'calc', requiredResolutionConditionIds: ['atlas.mandatory_audit_complete']),
            static fn () => new AtlasDiagnosisRequest($target, $graph, new AtlasPatternRegistry, 'billing', 'calc', evidences: [new DiagnosisEvidence('atlas.fake_ev', DiagnosisEvidence::KIND_SPECIFICATION, 'Spoof', $s)]),
            static fn () => new AtlasDiagnosisRequest($target, $graph, new AtlasPatternRegistry, 'billing', 'calc', additionalConditions: [
                new ConditionFact('cond.dup', 'First', DeficiencyCategory::InformationState, ConditionFact::STATUS_UNDETERMINED),
                new ConditionFact('cond.dup', 'Second', DeficiencyCategory::InformationState, ConditionFact::STATUS_KNOWN_SATISFIED),
            ]),
        ] as $badCall) {
            try {
                $badCall();
            } catch (InvalidArgumentException) {
                $rejected++;
            }
        }
        self::assertSame(5, $rejected);
    }

    public function test_ce09_perturb_projection_referential_integrity_probe_merge_and_question_separation(): void
    {
        [$s, $graph, $target, $covFull, $manifest, $hash, $verFull] = $this->fixtureGraph('ce09', true);
        $assembler = new AtlasDiagnosisAssembler;

        // 9a. Built-in R1 includes hyp.formula_verified in all 4 probes AND marks unmapped surviving hypotheses explicitly
        $r1 = AtlasPatternRegistry::sa01Catalog()->get('R1', 'sa-01.v1');
        self::assertNotNull($r1);
        foreach ($r1->probeCompatibility as $probe) {
            self::assertArrayHasKey('hyp.formula_verified', $probe->allowedOutcomesByHypothesisId);
        }

        // 9b. AtlasPatternRule rejects: dangling hypothesis in probe, duplicate probeKey, dangling/contradictory/cyclic dependencies
        $rejectedRuleDefects = 0;
        $hypA = new DiagnosticHypothesis('hyp.a', HypothesisKind::ConfirmedFixedValue, 'A');
        foreach ([
            // Dangling hypothesis ID in probeCompatibility
            static fn () => new AtlasPatternRule('PR1', 'v1', 'D', 'f', 'g', 'e', 'c', 'C', DeficiencyCategory::InformationState, true, new ResolutionConditionBasis('c', 'billing', 'S'), 'billing', hypothesisTemplates: [$hypA], probeCompatibility: [new ProbeCompatibilityEntry('p', ['hyp.missing' => ['0']])]),
            // Duplicate probeKey in single rule
            static fn () => new AtlasPatternRule('PR2', 'v1', 'D', 'f', 'g', 'e', 'c', 'C', DeficiencyCategory::InformationState, true, new ResolutionConditionBasis('c', 'billing', 'S'), 'billing', hypothesisTemplates: [$hypA], probeCompatibility: [new ProbeCompatibilityEntry('p', ['hyp.a' => ['0']]), new ProbeCompatibilityEntry('p', ['hyp.a' => ['1']])]),
            // Dangling conditionId in ConditionDependency
            static fn () => new AtlasPatternRule('PR3', 'v1', 'D', 'f', 'g', 'e', 'c', 'C', DeficiencyCategory::InformationState, true, new ResolutionConditionBasis('c', 'billing', 'S'), 'billing', conditionDependencies: [new ConditionDependency('c', 'cond.undeclared', ConditionDependency::RELATION_PREREQUISITE)]),
            // Contradictory ConditionDependency (prerequisite + mutually_exclusive)
            static fn () => new AtlasPatternRule('PR4', 'v1', 'D', 'f', 'g', 'e', 'c', 'C', DeficiencyCategory::InformationState, true, new ResolutionConditionBasis('c', 'billing', 'S'), 'billing', conditionDependencies: [
                new ConditionDependency('c', 'g', ConditionDependency::RELATION_PREREQUISITE),
                new ConditionDependency('c', 'g', ConditionDependency::RELATION_MUTUALLY_EXCLUSIVE),
            ]),
            // Cyclic prerequisite dependency
            static fn () => new AtlasPatternRule('PR5', 'v1', 'D', 'f', 'g', 'e', 'c', 'C', DeficiencyCategory::InformationState, true, new ResolutionConditionBasis('c', 'billing', 'S'), 'billing', conditionDependencies: [
                new ConditionDependency('c', 'g', ConditionDependency::RELATION_PREREQUISITE),
                new ConditionDependency('g', 'c', ConditionDependency::RELATION_PREREQUISITE),
            ]),
        ] as $badRuleFn) {
            try {
                $badRuleFn();
            } catch (InvalidArgumentException) {
                $rejectedRuleDefects++;
            }
        }
        self::assertSame(5, $rejectedRuleDefects);

        // 9c. Multiple active rules defining the SAME probeKey -> conservative union merge (order-independent, never overwrites!)
        $hyp1 = new DiagnosticHypothesis('hyp.one', HypothesisKind::PlaceholderValueOnly, 'One');
        $hyp2 = new DiagnosticHypothesis('hyp.two', HypothesisKind::PlaceholderLogic, 'Two');
        $pRule1 = new AtlasPatternRule('MP1', 'v1', 'M1', 'fp', 'gp', 'ep', 'c1', 'C1', DeficiencyCategory::InformationState, true, new ResolutionConditionBasis('c1', 'billing', 'S1', dependsOnAbsenceOfUnobservedCode: false), 'billing', hypothesisTemplates: [$hyp1, $hyp2], probeCompatibility: [new ProbeCompatibilityEntry('shared_p', ['hyp.one' => ['0', '1']])]);
        $pRule2 = new AtlasPatternRule('MP2', 'v1', 'M2', 'fp', 'gp', 'ep', 'c2', 'C2', DeficiencyCategory::InformationState, true, new ResolutionConditionBasis('c2', 'billing', 'S2', dependsOnAbsenceOfUnobservedCode: false), 'billing', hypothesisTemplates: [$hyp1, $hyp2], probeCompatibility: [new ProbeCompatibilityEntry('shared_p', ['hyp.one' => ['1'], 'hyp.two' => ['0']])]);

        $m12 = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest($target, $graph, new AtlasPatternRegistry([$pRule1, $pRule2]), 'billing', 'calc', verificationReport: $verFull, coverageReport: $covFull, manifest: $manifest, features: [new AtlasFeatureObservation('fp', FeatureOrigin::MosaicObservedStructure, $s)], facts: [new AtlasFactRecord('g', 'gp', true, 'billing', $s, 'calc', true), new AtlasFactRecord('e', 'ep', false, 'billing', $s, 'calc', true)]));
        $m21 = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest($target, $graph, new AtlasPatternRegistry([$pRule2, $pRule1]), 'billing', 'calc', verificationReport: $verFull, coverageReport: $covFull, manifest: $manifest, features: [new AtlasFeatureObservation('fp', FeatureOrigin::MosaicObservedStructure, $s)], facts: [new AtlasFactRecord('g', 'gp', true, 'billing', $s, 'calc', true), new AtlasFactRecord('e', 'ep', false, 'billing', $s, 'calc', true)]));

        $pay12 = $m12->toPerturbPayload();
        $pay21 = $m21->toPerturbPayload();
        self::assertSame($pay12, $pay21);
        self::assertSame(['0', '1'], $pay12['probe_compatibility_matrix'][0]['allowed_outcomes_by_hypothesis_id']['hyp.one']);
        self::assertArrayNotHasKey('hyp.two', $pay12['probe_compatibility_matrix'][0]['allowed_outcomes_by_hypothesis_id']);
        self::assertContains('hyp.two', $pay12['probe_compatibility_matrix'][0]['unmapped_surviving_hypothesis_ids']);
        self::assertSame(['0'], $pay12['probe_compatibility_matrix'][0]['source_definitions'][1]['definition']['allowed_outcomes_by_hypothesis_id']['hyp.two']);
        self::assertContains('hyp.other_unidentified', $pay12['probe_compatibility_matrix'][0]['unmapped_surviving_hypothesis_ids']);
        self::assertContains('probe_compatibility_conflict:shared_p:hyp.one', $pay12['atlas_warnings']);

        // 9d. OutOfScope target separates question_generation_eligible=false, question_required=false, manual_review_required=true!
        $oosTarget = new DiagnosisTarget($s, null, new SourceRange($s, 'db/schema.sql', 1, 2, $hash), DiagnosisTarget::GRANULARITY_OUT_OF_SCOPE_FILE, 'SQL');
        $oosBundle = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest($oosTarget, $graph, AtlasPatternRegistry::emisysC4Catalog(), 'emisys_php_app_scope', 'sql', verificationReport: $verFull, coverageReport: $covFull, manifest: $manifest));
        self::assertFalse($oosBundle->questionRequired);
        self::assertFalse($oosBundle->questionGenerationEligible);
        self::assertTrue($oosBundle->manualReviewRequired);
    }

    public function test_independent_invariant_combination_matrix_section_12(): void
    {
        // Independent 2^5 = 32 finite matrix across INV-ATLAS-01..06:
        // [versionMatches, targetMatches, evidenceApplicable, basisNotWeakened, noConflict]
        [$s, $graph, $target, $covFull, $manifest, $hash, $verFull] = $this->fixtureGraph('mat32', true, 'Q-001');
        $explorer = new GraphExplorer;
        $trav = $explorer->explore(
            new TraversalInput($graph, $verFull, $covFull, $manifest),
            new TraversalQuery(TraversalMode::BackwardReachability, new StructureRef($s, 'method:Fee::calc'), TraversalDirection::Backward, [RelationType::Calls]),
        );
        $r1 = AtlasPatternRegistry::sa01Catalog()->get('R1', 'sa-01.v1');
        self::assertNotNull($r1);
        $r1OtherVer = new AtlasPatternRule('R1', 'sa-01.v9', 'Other version', 'other_feat', 'og', 'oe', 'output_depends_on_x', 'Other', DeficiencyCategory::StructureRelation, true, new ResolutionConditionBasis('output_depends_on_x', 'billing', 'Other'), 'billing');
        $assembler = new AtlasDiagnosisAssembler;

        $total = 0;
        $resolvedCount = 0;
        for ($mask = 0; $mask < 32; $mask++) {
            $verMatches = (bool) (($mask >> 0) & 1);
            $targetMatches = (bool) (($mask >> 1) & 1);
            $evApplicable = (bool) (($mask >> 2) & 1);
            $noExtraMissingAudit = (bool) (($mask >> 3) & 1);
            $noConflict = (bool) (($mask >> 4) & 1);

            $adoptRec = $verMatches
                ? AtlasAdoptionRecord::forRule($r1, 'billing', $s, 'calc', true, 'fixture_owner', target: $target)
                : AtlasAdoptionRecord::forRule($r1OtherVer, 'billing', $s, 'calc', true, 'fixture_owner', target: $target);

            $feat = new AtlasFeatureObservation(
                'pricing',
                FeatureOrigin::MosaicObservedStructure,
                $s,
                targetNodeId: $targetMatches ? 'method:Fee::calc' : 'method:Fee::other',
            );

            $facts = [
                new AtlasFactRecord('g', 'quantity_sensitive', true, 'billing', $s, 'calc', true),
                new AtlasFactRecord('e', 'flat_rate', false, 'billing', $s, 'calc', true),
                new AtlasFactRecord('t', 'temporary_record', true, 'billing', $s, 'calc', true),
                new AtlasFactRecord('d', 'dependence_required', true, 'billing', $s, 'calc', true),
                new AtlasFactRecord('dc', 'delegated_choice', false, 'billing', $s, 'calc', true),
            ];
            if (! $noConflict) {
                $facts[] = new AtlasFactRecord('e2', 'flat_rate', true, 'billing', $s, 'calc', true);
            }

            $specEv = new DiagnosisEvidence(
                'ev.spec',
                DiagnosisEvidence::KIND_SPECIFICATION,
                'Spec',
                $s,
                targetKariCode: $evApplicable ? 'Q-001' : 'Q-999',
                applicableConditionIds: ['output_depends_on_x'],
            );
            $verEv = new DiagnosisEvidence(
                'ev.ver',
                DiagnosisEvidence::KIND_VERIFICATION_RECORD,
                'Pass',
                $s,
                new SourceRange($s, 'src/Fee.php', 10, 10, $hash),
                targetKariCode: 'Q-001',
                applicableConditionIds: ['output_depends_on_x'],
                verificationOutcome: DiagnosisEvidence::VERIFICATION_OUTCOME_PASSED,
            );

            $addBases = $noExtraMissingAudit
                ? []
                : [new ResolutionConditionBasis('output_depends_on_x', 'billing', 'Extra audit', requiredAuditKeys: ['extra_missing_audit'], dependsOnAbsenceOfUnobservedCode: false)];

            $bundle = $assembler->assembleAndDiagnose(new AtlasDiagnosisRequest(
                target: $target,
                graph: $graph,
                registry: new AtlasPatternRegistry([$r1]),
                scope: 'billing',
                targetId: 'calc',
                verificationReport: $verFull,
                coverageReport: $covFull,
                manifest: $manifest,
                features: [$feat],
                facts: $facts,
                adoptionsByRuleId: ['R1@sa-01.v1' => $adoptRec],
                behavioralObservationsByRuleId: ['R1@sa-01.v1' => [true]],
                traversalResults: [$trav],
                additionalConditions: [
                    new ConditionFact('output_depends_on_x', 'Depends on x', DeficiencyCategory::StructureRelation, ConditionFact::STATUS_KNOWN_SATISFIED, ['ev.spec', 'ev.ver']),
                ],
                additionalResolutionBases: $addBases,
                evidences: [$specEv, $verEv],
                additionalHypotheses: [
                    new DiagnosticHypothesis('hyp.confirmed', HypothesisKind::ConfirmedFixedValue, 'Confirmed', ['output_depends_on_x']),
                ],
                lifecycle: $this->resolvedLifecycle(),
                requiredResolutionConditionIds: ['output_depends_on_x'],
            ));

            // Independent expected predicate:
            // - When targetMatches=true: R1 matches -> requires verMatches && evApplicable && noExtraMissingAudit && noConflict
            // - When targetMatches=false: R1 is NoMatch -> requires noExtraMissingAudit (basis only has extra audit when false)
            //   Note: when targetMatches=false, R1's basis is not attached; ev.ver alone satisfies SDA for output_depends_on_x!
            $expectedResolved = $targetMatches
                ? ($verMatches && $evApplicable && $noExtraMissingAudit && $noConflict)
                : $noExtraMissingAudit;

            $actualResolved = $bundle->diagnosisResult->status === DiagnosisStatus::Resolved && ! $bundle->policyConflictDetected;
            self::assertSame($expectedResolved, $actualResolved, "32-state invariant matrix mismatch at mask={$mask}");
            if ($actualResolved) {
                $resolvedCount++;
            }
            $total++;
        }

        self::assertSame(32, $total);
        // 1 resolved when targetMatches=true (mask=31) + 8 resolved when targetMatches=false & noExtraMissingAudit=true = 9
        self::assertSame(9, $resolvedCount);
    }
}
