<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\MosaicCode\Atlas\AtlasAdoptionRecord;
use App\MosaicCode\Atlas\AtlasDiagnosisAssembler;
use App\MosaicCode\Atlas\AtlasDiagnosisBundle;
use App\MosaicCode\Atlas\AtlasDiagnosisRequest;
use App\MosaicCode\Atlas\AtlasEvidenceSupport;
use App\MosaicCode\Atlas\AtlasFactRecord;
use App\MosaicCode\Atlas\AtlasFeatureObservation;
use App\MosaicCode\Atlas\AtlasPatternRegistry;
use App\MosaicCode\Atlas\AtlasPatternRule;
use App\MosaicCode\Atlas\FeatureOrigin;
use App\MosaicCode\Atlas\ResolutionConditionBasis;
use App\MosaicCode\Diagnosis\ConditionFact;
use App\MosaicCode\Diagnosis\DeficiencyCategory;
use App\MosaicCode\Diagnosis\DiagnosisEvaluators;
use App\MosaicCode\Diagnosis\DiagnosisEvidence;
use App\MosaicCode\Diagnosis\DiagnosisInput;
use App\MosaicCode\Diagnosis\DiagnosisLifecycleState;
use App\MosaicCode\Diagnosis\DiagnosisResult;
use App\MosaicCode\Diagnosis\DiagnosisTarget;
use App\MosaicCode\Diagnosis\DiagnosticHypothesis;
use App\MosaicCode\Diagnosis\EvaluatedCondition;
use App\MosaicCode\Diagnosis\EvaluatedHypothesis;
use App\MosaicCode\Diagnosis\StructuralDeficiencyDiagnoser;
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
use App\MosaicCode\Graph\TargetScopeStatus;

/**
 * Shared self-contained synthetic fixture builder for SA2 F8-accepted kernel
 * regression suites (SA2-T01..T09). Uses only in-memory MosaicCode DTOs with
 * zero dependency on external files or audit paths.
 */
trait BuildsF8KernelRegressionFixture
{
    private const F8_REG_FILE_PATH = 'src/Fee.php';

    private const F8_REG_UNREGISTERED_PATH = 'src/Unregistered.php';

    private const F8_REG_METHOD_NODE_ID = 'method:Fee::calc';

    private const F8_REG_FILE_NODE_ID = 'file:src/Fee.php';

    private const F8_REG_SCOPE = 'billing';

    protected function f8Snapshot(string $rev = 'rev-f8'): SnapshotId
    {
        return new SnapshotId('f8-regression', 'imp-1', 'run-1', $rev, 'root');
    }

    protected function f8ValidHash(): string
    {
        return str_repeat('a', 64);
    }

    protected function f8MismatchedHash(): string
    {
        return str_repeat('b', 64);
    }

    /**
     * @return array{
     *     snapshot: SnapshotId,
     *     graph: GraphResult,
     *     manifest: AnalysisTargetManifest,
     *     coverage: CoverageReport,
     *     verificationReport: GraphVerificationReport,
     *     target: DiagnosisTarget,
     *     lifecycle: DiagnosisLifecycleState,
     *     hash: string,
     * }
     */
    protected function buildF8Environment(
        int $lineCount = 50,
        bool $partialCoverage = false,
        bool $placeholderCandidatePresent = true,
    ): array {
        $snapshot = $this->f8Snapshot();
        $hash = $this->f8ValidHash();

        $fileNode = new StructureNode(
            reference: new StructureRef($snapshot, self::F8_REG_FILE_NODE_ID),
            type: StructureType::File,
            source: $lineCount > 0 ? new SourceRange($snapshot, self::F8_REG_FILE_PATH, 1, $lineCount, $hash) : null,
        );
        $methodNode = new StructureNode(
            reference: new StructureRef($snapshot, self::F8_REG_METHOD_NODE_ID),
            type: StructureType::Method,
            source: $lineCount >= 20 ? new SourceRange($snapshot, self::F8_REG_FILE_PATH, 5, 20, $hash) : null,
        );

        $nodes = $lineCount >= 20 ? [$fileNode, $methodNode] : [$fileNode];
        $graph = new GraphResult($snapshot, $nodes, []);

        $manifest = new AnalysisTargetManifest(
            snapshot: $snapshot,
            files: [
                new ManifestFileEntry($snapshot, self::F8_REG_FILE_PATH, $hash, $lineCount, TargetScopeStatus::InScope),
            ],
            declaredStructureTypes: $lineCount >= 20
                ? [StructureType::File, StructureType::Method]
                : [StructureType::File],
            declaredRelationTypes: [RelationType::Contains],
        );

        $coverage = new CoverageReport(
            snapshot: $snapshot,
            claimedStatus: $partialCoverage ? CoverageClaim::Partial : CoverageClaim::CompleteForDeclaredScope,
            fileRecords: [
                new FileCoverageRecord($snapshot, self::F8_REG_FILE_PATH, $hash, FileAnalysisStatus::Parsed),
            ],
            relationRecords: [
                new RelationCoverageRecord(
                    $snapshot,
                    RelationType::Contains,
                    $partialCoverage ? RelationCoverageStatus::Partial : RelationCoverageStatus::CoveredForDeclaredScope,
                ),
            ],
            unresolvedReferenceCount: 0,
            truncated: false,
        );

        $verificationReport = (new GraphScopeValidator)->validate($graph, $manifest, $coverage);

        $target = new DiagnosisTarget(
            snapshot: $snapshot,
            structureRef: new StructureRef(
                $snapshot,
                $lineCount >= 20 ? self::F8_REG_METHOD_NODE_ID : self::F8_REG_FILE_NODE_ID,
            ),
            focusLocation: $lineCount >= 20
                ? new SourceRange($snapshot, self::F8_REG_FILE_PATH, 10, 10, $hash)
                : null,
            targetGranularity: DiagnosisTarget::GRANULARITY_EXACT_NODE,
            scopeDescription: 'Fee::calc logic',
            kariCode: 'Q-001',
            kariBindingEstablished: false,
        );

        $lifecycle = new DiagnosisLifecycleState(
            placeholderCandidatePresent: $placeholderCandidatePresent,
            markerPresent: false,
            markerRemovedSincePriorSnapshot: true,
            questionCreated: true,
            answerReceived: true,
            codeChanged: true,
            fixVerified: true,
            explicitResolutionCriteriaMet: true,
        );

        return compact(
            'snapshot',
            'graph',
            'manifest',
            'coverage',
            'verificationReport',
            'target',
            'lifecycle',
            'hash',
        );
    }

    protected function f8InRangeLocation(?SnapshotId $snapshot = null, ?string $hash = null): SourceRange
    {
        return new SourceRange(
            $snapshot ?? $this->f8Snapshot(),
            self::F8_REG_FILE_PATH,
            10,
            10,
            $hash ?? $this->f8ValidHash(),
        );
    }

    protected function f8OutOfBoundsLocation(?SnapshotId $snapshot = null, ?string $hash = null, int $line = 51): SourceRange
    {
        return new SourceRange(
            $snapshot ?? $this->f8Snapshot(),
            self::F8_REG_FILE_PATH,
            $line,
            $line,
            $hash ?? $this->f8ValidHash(),
        );
    }

    protected function f8UnregisteredFileLocation(?SnapshotId $snapshot = null, ?string $hash = null): SourceRange
    {
        return new SourceRange(
            $snapshot ?? $this->f8Snapshot(),
            self::F8_REG_UNREGISTERED_PATH,
            51,
            51,
            $hash ?? $this->f8ValidHash(),
        );
    }

    /**
     * @param  list<string>  $conditionScope
     */
    protected function makeVerificationEvidence(
        string $id,
        string $outcome,
        ?SourceRange $location,
        array $conditionScope = [],
        string $crossSnapshotPolicy = DiagnosisEvidence::SNAPSHOT_POLICY_CURRENT_ONLY,
        ?string $reverificationEvidenceId = null,
        ?string $reverifiedEvidenceId = null,
        ?string $targetNodeId = self::F8_REG_METHOD_NODE_ID,
        ?SnapshotId $boundSnapshot = null,
    ): DiagnosisEvidence {
        return new DiagnosisEvidence(
            id: $id,
            kind: DiagnosisEvidence::KIND_VERIFICATION_RECORD,
            summary: "verification record {$id}",
            boundSnapshot: $boundSnapshot ?? $this->f8Snapshot(),
            location: $location,
            targetNodeId: $targetNodeId,
            applicableConditionIds: $conditionScope,
            crossSnapshotPolicy: $crossSnapshotPolicy,
            reverificationEvidenceId: $reverificationEvidenceId,
            verificationOutcome: $outcome,
            reverifiedEvidenceId: $reverifiedEvidenceId,
        );
    }

    /**
     * @param  array{
     *     snapshot: SnapshotId,
     *     graph: GraphResult,
     *     manifest: AnalysisTargetManifest,
     *     coverage: CoverageReport,
     *     verificationReport: GraphVerificationReport,
     *     target: DiagnosisTarget,
     *     lifecycle: DiagnosisLifecycleState,
     *     hash: string,
     * }  $env
     * @param  list<ConditionFact>  $conditions
     * @param  list<DiagnosisEvidence>  $evidences
     * @param  list<string>  $requiredResolutionConditionIds
     * @param  list<DiagnosticHypothesis>  $hypotheses
     */
    protected function buildDiagnosisInput(
        array $env,
        array $conditions,
        array $evidences,
        array $requiredResolutionConditionIds = [],
        array $hypotheses = [],
        ?AnalysisTargetManifest $manifestOverride = null,
        bool $clearManifest = false,
        bool $requireCodeFixVerification = true,
    ): DiagnosisInput {
        $manifest = $clearManifest ? null : ($manifestOverride ?? $env['manifest']);
        $verificationReport = ($clearManifest || $manifestOverride !== null)
            ? ($manifest !== null ? (new GraphScopeValidator)->validate($env['graph'], $manifest, $env['coverage']) : null)
            : $env['verificationReport'];

        return new DiagnosisInput(
            target: $env['target'],
            graph: $env['graph'],
            verificationReport: $verificationReport,
            coverageReport: $env['coverage'],
            manifest: $manifest,
            conditions: $conditions,
            evidences: $evidences,
            hypotheses: $hypotheses,
            lifecycle: $env['lifecycle'],
            requiredResolutionConditionIds: $requiredResolutionConditionIds,
            requireCoverageForResolution: ! $clearManifest && $manifestOverride === null,
            requireCodeFixVerificationForResolution: $requireCodeFixVerification,
        );
    }

    /**
     * @param  array{
     *     snapshot: SnapshotId,
     *     graph: GraphResult,
     *     manifest: AnalysisTargetManifest,
     *     coverage: CoverageReport,
     *     verificationReport: GraphVerificationReport,
     *     target: DiagnosisTarget,
     *     lifecycle: DiagnosisLifecycleState,
     *     hash: string,
     * }  $env
     * @param  list<ConditionFact>  $conditions
     * @param  list<DiagnosisEvidence>  $evidences
     * @param  list<string>  $requiredResolutionConditionIds
     * @param  list<DiagnosticHypothesis>  $hypotheses
     * @return array{
     *     input: DiagnosisInput,
     *     applicability: array{
     *         applicableById: array<string, DiagnosisEvidence>,
     *         effectiveConditionScopeById: array<string, non-empty-list<string>|null>,
     *         inapplicableReasons: array<string, string>,
     *         gaps: list<string>,
     *         positiveUseIneligibleIds: list<string>,
     *     },
     *     result: DiagnosisResult,
     *     conditionsById: array<int|string, EvaluatedCondition>,
     *     hypothesesById: array<string, EvaluatedHypothesis>,
     * }
     */
    protected function runSdaRegressionCase(
        array $env,
        array $conditions,
        array $evidences,
        array $requiredResolutionConditionIds = [],
        array $hypotheses = [],
        ?AnalysisTargetManifest $manifestOverride = null,
        bool $clearManifest = false,
        bool $requireCodeFixVerification = true,
    ): array {
        $input = $this->buildDiagnosisInput(
            env: $env,
            conditions: $conditions,
            evidences: $evidences,
            requiredResolutionConditionIds: $requiredResolutionConditionIds,
            hypotheses: $hypotheses,
            manifestOverride: $manifestOverride,
            clearManifest: $clearManifest,
            requireCodeFixVerification: $requireCodeFixVerification,
        );

        /** @var array<string, DiagnosisEvidence> $evidenceById */
        $evidenceById = [];
        foreach ($evidences as $ev) {
            $evidenceById[$ev->id] = $ev;
        }

        $applicability = DiagnosisEvaluators::evaluateEvidenceApplicability($input, $evidenceById);
        $result = (new StructuralDeficiencyDiagnoser)->diagnose($input);

        return [
            'input' => $input,
            'applicability' => $applicability,
            'result' => $result,
            'conditionsById' => $this->indexEvaluatedConditions($result),
            'hypothesesById' => $this->indexEvaluatedHypotheses($result),
        ];
    }

    /**
     * @param  array{
     *     snapshot: SnapshotId,
     *     graph: GraphResult,
     *     manifest: AnalysisTargetManifest,
     *     coverage: CoverageReport,
     *     verificationReport: GraphVerificationReport,
     *     target: DiagnosisTarget,
     *     lifecycle: DiagnosisLifecycleState,
     *     hash: string,
     * }  $env
     * @param  list<ConditionFact>  $conditions
     * @param  list<DiagnosisEvidence>  $evidences
     * @param  list<string>  $requiredResolutionConditionIds
     * @param  list<DiagnosticHypothesis>  $hypotheses
     * @return array{
     *     bundle: AtlasDiagnosisBundle,
     *     diagnosis: DiagnosisResult,
     *     support: AtlasEvidenceSupport,
     *     conditionsById: array<int|string, EvaluatedCondition>,
     *     hypothesesById: array<string, EvaluatedHypothesis>,
     *     payload: array<string, mixed>,
     * }
     */
    protected function runAtlasRegressionCase(
        array $env,
        array $conditions,
        array $evidences,
        array $requiredResolutionConditionIds,
        array $hypotheses = [],
        bool $knownRule = true,
        bool $declareRequiredVerificationKind = false,
        bool $allowCoverageWaiver = false,
        ?AnalysisTargetManifest $manifestOverride = null,
        string $ruleConditionId = 'c',
    ): array {
        $snapshot = $env['snapshot'];
        $hash = $env['hash'];
        $manifest = $manifestOverride ?? $env['manifest'];
        $verificationReport = $manifestOverride !== null
            ? (new GraphScopeValidator)->validate($env['graph'], $manifest, $env['coverage'])
            : $env['verificationReport'];

        $basis = new ResolutionConditionBasis(
            conditionId: $ruleConditionId,
            requiredTargetScope: self::F8_REG_SCOPE,
            resolutionClaimScope: 'local',
            requiredEvidenceKinds: $declareRequiredVerificationKind
                ? [DiagnosisEvidence::KIND_VERIFICATION_RECORD]
                : [],
            dependsOnAbsenceOfUnobservedCode: false,
        );

        $rules = [];
        $features = [];
        $facts = [];
        $adoptions = [];

        if ($knownRule) {
            $rule = new AtlasPatternRule(
                id: 'rule.known_fee',
                version: '1.0',
                description: 'Known fee rule',
                patternFeatureKey: 'feat.fee_calc',
                guardKey: 'guard.fee',
                exceptionKey: 'exc.fee',
                derivedConditionId: $ruleConditionId,
                derivedConditionDescription: 'local condition',
                derivedConditionCategory: DeficiencyCategory::InformationState,
                accepted: true,
                resolutionBasis: $basis,
                applicableScope: self::F8_REG_SCOPE,
                requiredNodeTypes: [StructureType::Method],
                requiredGranularities: [DiagnosisTarget::GRANULARITY_EXACT_NODE],
            );
            $rules[] = $rule;
            $features[] = new AtlasFeatureObservation(
                featureKey: 'feat.fee_calc',
                origin: FeatureOrigin::MosaicObservedStructure,
                snapshot: $snapshot,
                summary: 'Fee::calc observation',
                targetNodeId: self::F8_REG_METHOD_NODE_ID,
                focusLocation: new SourceRange($snapshot, self::F8_REG_FILE_PATH, 10, 10, $hash),
            );
            $facts[] = new AtlasFactRecord('f_guard', 'guard.fee', true, self::F8_REG_SCOPE, $snapshot, self::F8_REG_METHOD_NODE_ID, true);
            $facts[] = new AtlasFactRecord('f_exc', 'exc.fee', false, self::F8_REG_SCOPE, $snapshot, self::F8_REG_METHOD_NODE_ID, true);
            $adoptions[] = AtlasAdoptionRecord::forRule(
                $rule,
                self::F8_REG_SCOPE,
                $snapshot,
                self::F8_REG_METHOD_NODE_ID,
                true,
                'reviewer-1',
                $ruleConditionId,
                $env['target'],
            );
        }

        $request = new AtlasDiagnosisRequest(
            target: $env['target'],
            graph: $env['graph'],
            verificationReport: $verificationReport,
            coverageReport: $env['coverage'],
            manifest: $manifest,
            registry: new AtlasPatternRegistry($rules),
            scope: self::F8_REG_SCOPE,
            targetId: self::F8_REG_METHOD_NODE_ID,
            mappingEstablished: true,
            features: $features,
            facts: $facts,
            adoptionRecords: $adoptions,
            behavioralObservationsByRuleId: $knownRule ? ['rule.known_fee@1.0' => [true]] : [],
            authorizedActors: ['reviewer-1'],
            additionalConditions: $conditions,
            additionalResolutionBases: $knownRule ? [] : [$basis],
            evidences: $evidences,
            additionalHypotheses: $hypotheses,
            lifecycle: $env['lifecycle'],
            requiredResolutionConditionIds: $requiredResolutionConditionIds,
            allowCoverageWaiver: $allowCoverageWaiver,
            coverageWaiverReason: $allowCoverageWaiver ? 'local_only_fix' : null,
            resolutionClaimScope: 'local',
            requireCodeFixVerificationForResolution: true,
        );

        $bundle = (new AtlasDiagnosisAssembler)->assembleAndDiagnose($request);
        $diagnosis = $bundle->diagnosisResult;

        $supportInput = new DiagnosisInput(
            target: $env['target'],
            graph: $env['graph'],
            verificationReport: $verificationReport,
            coverageReport: $env['coverage'],
            manifest: $manifest,
            conditions: $conditions,
            evidences: $evidences,
            hypotheses: $hypotheses,
            lifecycle: $env['lifecycle'],
            requiredResolutionConditionIds: $requiredResolutionConditionIds,
            requireCodeFixVerificationForResolution: true,
        );
        $support = AtlasEvidenceSupport::evaluate($supportInput);

        return [
            'bundle' => $bundle,
            'diagnosis' => $diagnosis,
            'support' => $support,
            'conditionsById' => $this->indexEvaluatedConditions($diagnosis),
            'hypothesesById' => $this->indexEvaluatedHypotheses($diagnosis),
            'payload' => $bundle->toPerturbPayload(),
        ];
    }

    /**
     * @return array<int|string, EvaluatedCondition>
     */
    protected function indexEvaluatedConditions(DiagnosisResult $result): array
    {
        $byId = [];
        foreach ($result->evaluatedConditions as $evaluated) {
            $byId[$evaluated->condition->id] = $evaluated;
        }

        return $byId;
    }

    /**
     * @param  array<int|string, EvaluatedCondition>  $byId
     */
    protected function evaluatedCondition(array $byId, string $conditionId): EvaluatedCondition
    {
        self::assertArrayHasKey($conditionId, $byId, "EvaluatedCondition '{$conditionId}' not found.");

        return $byId[$conditionId];
    }

    /**
     * @return array<string, EvaluatedHypothesis>
     */
    protected function indexEvaluatedHypotheses(DiagnosisResult $result): array
    {
        $byId = [];
        foreach ($result->evaluatedHypotheses as $evaluated) {
            $byId[$evaluated->hypothesis->id] = $evaluated;
        }

        return $byId;
    }

    /**
     * @param  array<string, list<string>|null>  $effectiveScopeById
     */
    protected function assertNoEmptyEffectiveScope(array $effectiveScopeById): void
    {
        foreach ($effectiveScopeById as $evidenceId => $scope) {
            self::assertNotSame(
                [],
                $scope,
                "effectiveConditionScopeById[{$evidenceId}] must never be overwritten with an empty array.",
            );
        }
    }
}
