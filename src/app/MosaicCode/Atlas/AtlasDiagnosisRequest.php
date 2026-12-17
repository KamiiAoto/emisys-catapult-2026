<?php

declare(strict_types=1);

namespace App\MosaicCode\Atlas;

use App\MosaicCode\Diagnosis\ConditionFact;
use App\MosaicCode\Diagnosis\DiagnosisEvidence;
use App\MosaicCode\Diagnosis\DiagnosisLifecycleState;
use App\MosaicCode\Diagnosis\DiagnosisTarget;
use App\MosaicCode\Diagnosis\DiagnosticHypothesis;
use App\MosaicCode\Diagnosis\TraversalRequirement;
use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\CoverageReport;
use App\MosaicCode\Graph\Extractor\PhpGraphExtractionResult;
use App\MosaicCode\Graph\Extractor\UnresolvedReference;
use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\GraphVerificationReport;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\Traversal\TraversalResult;
use InvalidArgumentException;

/**
 * Strictly typed input DTO for Structure Atlas evaluation and safe SDA assembly (G3-P02-F1 / INV-ATLAS-01, 02, 05).
 *
 * Enforces:
 * - Rejection of reserved `atlas.*` identifiers in caller-supplied conditions, bases, evidences, hypotheses, and required IDs.
 * - Rejection of duplicate IDs in caller-supplied lists (eliminating order-dependent last-write-wins).
 * - Support for `adoptionRecords` list (enabling multiple competing approval/rejection records and multi-version rules).
 * - Strict runtime type validation blocking non-`strict_types` coercion.
 */
final readonly class AtlasDiagnosisRequest
{
    public DiagnosisTarget $target;

    public GraphResult $graph;

    public ?GraphVerificationReport $verificationReport;

    public ?CoverageReport $coverageReport;

    public ?AnalysisTargetManifest $manifest;

    /** @var list<UnresolvedReference> */
    public array $unresolvedReferences;

    public bool $sourceAnalysisTruncated;

    public AtlasPatternRegistry $registry;

    public string $scope;

    public string $targetId;

    public bool $mappingEstablished;

    /** @var list<AtlasFeatureObservation> */
    public array $features;

    /** @var list<AtlasFactRecord> */
    public array $facts;

    /** @var array<int|string, AtlasAdoptionRecord> */
    public array $adoptionsByRuleId;

    /** @var list<AtlasAdoptionRecord> */
    public array $adoptionRecords;

    /** @var array<int|string, list<bool>> */
    public array $behavioralObservationsByRuleId;

    /** @var array<int|string, bool> */
    public array $syntacticOnlyObservationsByRuleId;

    /** @var list<string> */
    public array $authorizedActors;

    /** @var list<TraversalResult> */
    public array $traversalResults;

    /** @var list<TraversalRequirement> */
    public array $additionalTraversalRequirements;

    /** @var list<ConditionFact> */
    public array $additionalConditions;

    /** @var list<ResolutionConditionBasis> */
    public array $additionalResolutionBases;

    /** @var list<DiagnosisEvidence> */
    public array $evidences;

    /** @var list<DiagnosticHypothesis> */
    public array $additionalHypotheses;

    public DiagnosisLifecycleState $lifecycle;

    /** @var list<string> */
    public array $requiredResolutionConditionIds;

    public bool $allowCoverageWaiver;

    public ?string $coverageWaiverReason;

    public ?string $resolutionClaimScope;

    public bool $requireCompleteExploration;

    public bool $requireCodeFixVerificationForResolution;

    public bool $requireMarkerRemovalForResolution;

    public bool $auditContractPinned;

    /** @var list<ConditionFact> */
    public array $explicitRelationObligations;

    /** @var array<string, mixed>|null */
    public ?array $c5QuestionContext;

    public ?string $questionSourceContents;

    public ?SnapshotId $questionContextSnapshot;

    /**
     * @param  mixed  $features  list<AtlasFeatureObservation>
     * @param  mixed  $facts  list<AtlasFactRecord>
     * @param  mixed  $adoptionsByRuleId  array<int|string, AtlasAdoptionRecord>
     * @param  mixed  $behavioralObservationsByRuleId  array<int|string, list<bool>>
     * @param  mixed  $syntacticOnlyObservationsByRuleId  array<int|string, bool>
     * @param  mixed  $authorizedActors  list<string>
     * @param  mixed  $traversalResults  list<TraversalResult>
     * @param  mixed  $additionalTraversalRequirements  list<TraversalRequirement>
     * @param  mixed  $additionalConditions  list<ConditionFact>
     * @param  mixed  $additionalResolutionBases  list<ResolutionConditionBasis>
     * @param  mixed  $evidences  list<DiagnosisEvidence>
     * @param  mixed  $additionalHypotheses  list<DiagnosticHypothesis>
     * @param  mixed  $requiredResolutionConditionIds  list<string>
     * @param  mixed  $unresolvedReferences  list<UnresolvedReference>
     * @param  mixed  $explicitRelationObligations  list<ConditionFact>
     * @param  mixed  $c5QuestionContext  array<string, mixed>|null
     * @param  mixed  $adoptionRecords  list<AtlasAdoptionRecord>
     */
    public function __construct(
        mixed $target,
        mixed $graph,
        mixed $registry,
        mixed $scope,
        mixed $targetId,
        mixed $mappingEstablished = true,
        mixed $verificationReport = null,
        mixed $coverageReport = null,
        mixed $manifest = null,
        mixed $unresolvedReferences = [],
        mixed $sourceAnalysisTruncated = false,
        mixed $features = [],
        mixed $facts = [],
        mixed $adoptionsByRuleId = [],
        mixed $behavioralObservationsByRuleId = [],
        mixed $syntacticOnlyObservationsByRuleId = [],
        mixed $authorizedActors = ['fixture_owner'],
        mixed $traversalResults = [],
        mixed $additionalTraversalRequirements = [],
        mixed $additionalConditions = [],
        mixed $additionalResolutionBases = [],
        mixed $evidences = [],
        mixed $additionalHypotheses = [],
        mixed $lifecycle = new DiagnosisLifecycleState,
        mixed $requiredResolutionConditionIds = [],
        mixed $allowCoverageWaiver = false,
        mixed $coverageWaiverReason = null,
        mixed $resolutionClaimScope = null,
        mixed $requireCompleteExploration = false,
        mixed $requireCodeFixVerificationForResolution = true,
        mixed $requireMarkerRemovalForResolution = false,
        mixed $auditContractPinned = true,
        mixed $explicitRelationObligations = [],
        mixed $c5QuestionContext = null,
        mixed $adoptionRecords = [],
        mixed $questionSourceContents = null,
        mixed $questionContextSnapshot = null,
    ) {
        if (! $target instanceof DiagnosisTarget) {
            throw new InvalidArgumentException('target must be an instance of DiagnosisTarget.');
        }
        $this->target = $target;

        if (! $graph instanceof GraphResult) {
            throw new InvalidArgumentException('graph must be an instance of GraphResult.');
        }
        $this->graph = $graph;

        if (! $registry instanceof AtlasPatternRegistry) {
            throw new InvalidArgumentException('registry must be an instance of AtlasPatternRegistry.');
        }
        $this->registry = $registry;

        $this->scope = GraphInput::nonBlankString($scope, 'scope');
        $this->targetId = GraphInput::nonBlankString($targetId, 'targetId');
        $this->mappingEstablished = GraphInput::strictBool($mappingEstablished, 'mappingEstablished');

        if ($verificationReport !== null && ! $verificationReport instanceof GraphVerificationReport) {
            throw new InvalidArgumentException('verificationReport must be a GraphVerificationReport or null.');
        }
        $this->verificationReport = $verificationReport;

        if ($coverageReport !== null && ! $coverageReport instanceof CoverageReport) {
            throw new InvalidArgumentException('coverageReport must be a CoverageReport or null.');
        }
        $this->coverageReport = $coverageReport;

        if ($manifest !== null && ! $manifest instanceof AnalysisTargetManifest) {
            throw new InvalidArgumentException('manifest must be an AnalysisTargetManifest or null.');
        }
        $this->manifest = $manifest;

        $this->unresolvedReferences = self::typedList($unresolvedReferences, UnresolvedReference::class, 'unresolvedReferences');
        $this->sourceAnalysisTruncated = GraphInput::strictBool($sourceAnalysisTruncated, 'sourceAnalysisTruncated');
        $this->features = self::typedList($features, AtlasFeatureObservation::class, 'features');
        $this->facts = self::typedList($facts, AtlasFactRecord::class, 'facts');
        $this->adoptionsByRuleId = self::adoptionMap($adoptionsByRuleId);
        $this->adoptionRecords = self::typedList($adoptionRecords, AtlasAdoptionRecord::class, 'adoptionRecords');
        $this->behavioralObservationsByRuleId = self::behavioralObsMap($behavioralObservationsByRuleId);
        $this->syntacticOnlyObservationsByRuleId = self::boolMap($syntacticOnlyObservationsByRuleId, 'syntacticOnlyObservationsByRuleId');
        $this->authorizedActors = self::stringList($authorizedActors, 'authorizedActors');
        $this->traversalResults = self::typedList($traversalResults, TraversalResult::class, 'traversalResults');

        $this->additionalTraversalRequirements = self::uniqueTypedList(
            $additionalTraversalRequirements,
            TraversalRequirement::class,
            'additionalTraversalRequirements',
            static fn (TraversalRequirement $t): string => $t->id,
            false,
        );
        $this->additionalConditions = self::uniqueTypedList(
            $additionalConditions,
            ConditionFact::class,
            'additionalConditions',
            static fn (ConditionFact $c): string => $c->id,
            true,
        );
        $this->additionalResolutionBases = self::uniqueTypedList(
            $additionalResolutionBases,
            ResolutionConditionBasis::class,
            'additionalResolutionBases',
            static fn (ResolutionConditionBasis $b): string => $b->conditionId,
            true,
        );
        $this->evidences = self::uniqueTypedList(
            $evidences,
            DiagnosisEvidence::class,
            'evidences',
            static fn (DiagnosisEvidence $e): string => $e->id,
            true,
        );
        $this->additionalHypotheses = self::uniqueTypedList(
            $additionalHypotheses,
            DiagnosticHypothesis::class,
            'additionalHypotheses',
            static fn (DiagnosticHypothesis $h): string => $h->id,
            true,
        );

        if (! $lifecycle instanceof DiagnosisLifecycleState) {
            throw new InvalidArgumentException('lifecycle must be a DiagnosisLifecycleState.');
        }
        $this->lifecycle = $lifecycle;

        $reqIds = self::stringList($requiredResolutionConditionIds, 'requiredResolutionConditionIds');
        foreach ($reqIds as $i => $cid) {
            AtlasNamespaceGuard::assertNotReserved($cid, "requiredResolutionConditionIds[{$i}]");
        }
        $this->requiredResolutionConditionIds = $reqIds;

        $this->allowCoverageWaiver = GraphInput::strictBool($allowCoverageWaiver, 'allowCoverageWaiver');
        $this->coverageWaiverReason = $coverageWaiverReason === null ? null : GraphInput::nonBlankString($coverageWaiverReason, 'coverageWaiverReason');
        $this->resolutionClaimScope = $resolutionClaimScope === null ? null : GraphInput::nonBlankString($resolutionClaimScope, 'resolutionClaimScope');
        $this->requireCompleteExploration = GraphInput::strictBool($requireCompleteExploration, 'requireCompleteExploration');
        $this->requireCodeFixVerificationForResolution = GraphInput::strictBool($requireCodeFixVerificationForResolution, 'requireCodeFixVerificationForResolution');
        $this->requireMarkerRemovalForResolution = GraphInput::strictBool($requireMarkerRemovalForResolution, 'requireMarkerRemovalForResolution');
        $this->auditContractPinned = GraphInput::strictBool($auditContractPinned, 'auditContractPinned');

        $this->explicitRelationObligations = self::uniqueTypedList(
            $explicitRelationObligations,
            ConditionFact::class,
            'explicitRelationObligations',
            static fn (ConditionFact $c): string => $c->id,
            true,
        );
        $this->c5QuestionContext = self::validateC5Context($c5QuestionContext);
        if ($questionSourceContents !== null && ! is_string($questionSourceContents)) {
            throw new InvalidArgumentException('questionSourceContents must be a string or null.');
        }
        $this->questionSourceContents = $questionSourceContents;
        if ($questionContextSnapshot !== null && ! $questionContextSnapshot instanceof SnapshotId) {
            throw new InvalidArgumentException('questionContextSnapshot must be a SnapshotId or null.');
        }
        $this->questionContextSnapshot = $questionContextSnapshot;
    }

    /**
     * Collect ALL adoption/rejection records supplied via either `adoptionsByRuleId` or `adoptionRecords`
     * matching a rule's `(ruleId)` so AtlasAdoptionGate can verify version/digest/conflict order-independently.
     *
     * @return list<AtlasAdoptionRecord>
     */
    public function adoptionRecordsForRule(AtlasPatternRule $rule): array
    {
        $compositeKey = $rule->compositeKey();
        $out = [];
        if (isset($this->adoptionsByRuleId[$compositeKey])) {
            $out[] = $this->adoptionsByRuleId[$compositeKey];
        }
        if (isset($this->adoptionsByRuleId[$rule->id])) {
            $out[] = $this->adoptionsByRuleId[$rule->id];
        }
        foreach ($this->adoptionRecords as $rec) {
            if ($rec->ruleId === $rule->id) {
                $out[] = $rec;
            }
        }

        return $out;
    }

    /**
     * Resolve behavioral observations for a rule preferring composite `ruleId@version` key over bare `ruleId`.
     *
     * @return list<bool>
     */
    public function behavioralObservationsForRule(AtlasPatternRule $rule): array
    {
        $ck = $rule->compositeKey();
        if (isset($this->behavioralObservationsByRuleId[$ck])) {
            return $this->behavioralObservationsByRuleId[$ck];
        }

        return $this->canUseBareRuleKey($rule) ? ($this->behavioralObservationsByRuleId[$rule->id] ?? []) : [];
    }

    /**
     * Resolve syntactic-only flag for a rule preferring composite `ruleId@version` key over bare `ruleId`.
     */
    public function syntacticOnlyForRule(AtlasPatternRule $rule): bool
    {
        $ck = $rule->compositeKey();
        if (isset($this->syntacticOnlyObservationsByRuleId[$ck])) {
            return $this->syntacticOnlyObservationsByRuleId[$ck];
        }

        return $this->canUseBareRuleKey($rule) && ($this->syntacticOnlyObservationsByRuleId[$rule->id] ?? false);
    }

    private function canUseBareRuleKey(AtlasPatternRule $rule): bool
    {
        return ! $this->registry->hasMultipleVersionsForId($rule->id)
            && ! array_any($this->registry->all(), static fn (AtlasPatternRule $registered): bool => $registered->compositeKey() === $rule->id);
    }

    /**
     * Convenience factory wiring directly from G1-E01-F2 PhpGraphExtractionResult.
     *
     * @param  mixed  $features  list<AtlasFeatureObservation>
     * @param  mixed  $facts  list<AtlasFactRecord>
     * @param  mixed  $adoptionsByRuleId  array<string, AtlasAdoptionRecord>
     * @param  mixed  $behavioralObservationsByRuleId  array<string, list<bool>>
     * @param  mixed  $syntacticOnlyObservationsByRuleId  array<string, bool>
     * @param  mixed  $authorizedActors  list<string>
     * @param  mixed  $traversalResults  list<TraversalResult>
     * @param  mixed  $additionalTraversalRequirements  list<TraversalRequirement>
     * @param  mixed  $additionalConditions  list<ConditionFact>
     * @param  mixed  $additionalResolutionBases  list<ResolutionConditionBasis>
     * @param  mixed  $evidences  list<DiagnosisEvidence>
     * @param  mixed  $additionalHypotheses  list<DiagnosticHypothesis>
     * @param  mixed  $requiredResolutionConditionIds  list<string>
     * @param  mixed  $explicitRelationObligations  list<ConditionFact>
     * @param  mixed  $c5QuestionContext  array<string, mixed>|null
     * @param  mixed  $adoptionRecords  list<AtlasAdoptionRecord>
     */
    public static function fromExtractionResult(
        mixed $target,
        mixed $extractionResult,
        mixed $registry,
        mixed $scope,
        mixed $targetId,
        mixed $mappingEstablished = true,
        mixed $features = [],
        mixed $facts = [],
        mixed $adoptionsByRuleId = [],
        mixed $behavioralObservationsByRuleId = [],
        mixed $syntacticOnlyObservationsByRuleId = [],
        mixed $authorizedActors = ['fixture_owner'],
        mixed $traversalResults = [],
        mixed $additionalTraversalRequirements = [],
        mixed $additionalConditions = [],
        mixed $additionalResolutionBases = [],
        mixed $evidences = [],
        mixed $additionalHypotheses = [],
        mixed $lifecycle = new DiagnosisLifecycleState,
        mixed $requiredResolutionConditionIds = [],
        mixed $allowCoverageWaiver = false,
        mixed $coverageWaiverReason = null,
        mixed $resolutionClaimScope = null,
        mixed $requireCompleteExploration = false,
        mixed $requireCodeFixVerificationForResolution = true,
        mixed $requireMarkerRemovalForResolution = false,
        mixed $auditContractPinned = true,
        mixed $explicitRelationObligations = [],
        mixed $c5QuestionContext = null,
        mixed $adoptionRecords = [],
        mixed $questionSourceContents = null,
        mixed $questionContextSnapshot = null,
    ): self {
        if (! $extractionResult instanceof PhpGraphExtractionResult) {
            throw new InvalidArgumentException('extractionResult must be an instance of PhpGraphExtractionResult.');
        }

        return new self(
            target: $target,
            graph: $extractionResult->graph,
            registry: $registry,
            scope: $scope,
            targetId: $targetId,
            mappingEstablished: $mappingEstablished,
            verificationReport: $extractionResult->verificationReport,
            coverageReport: $extractionResult->coverageReport,
            manifest: $extractionResult->manifest,
            unresolvedReferences: $extractionResult->unresolvedReferences,
            sourceAnalysisTruncated: $extractionResult->truncated,
            features: $features,
            facts: $facts,
            adoptionsByRuleId: $adoptionsByRuleId,
            behavioralObservationsByRuleId: $behavioralObservationsByRuleId,
            syntacticOnlyObservationsByRuleId: $syntacticOnlyObservationsByRuleId,
            authorizedActors: $authorizedActors,
            traversalResults: $traversalResults,
            additionalTraversalRequirements: $additionalTraversalRequirements,
            additionalConditions: $additionalConditions,
            additionalResolutionBases: $additionalResolutionBases,
            evidences: $evidences,
            additionalHypotheses: $additionalHypotheses,
            lifecycle: $lifecycle,
            requiredResolutionConditionIds: $requiredResolutionConditionIds,
            allowCoverageWaiver: $allowCoverageWaiver,
            coverageWaiverReason: $coverageWaiverReason,
            resolutionClaimScope: $resolutionClaimScope,
            requireCompleteExploration: $requireCompleteExploration,
            requireCodeFixVerificationForResolution: $requireCodeFixVerificationForResolution,
            requireMarkerRemovalForResolution: $requireMarkerRemovalForResolution,
            auditContractPinned: $auditContractPinned,
            explicitRelationObligations: $explicitRelationObligations,
            c5QuestionContext: $c5QuestionContext,
            adoptionRecords: $adoptionRecords,
            questionSourceContents: $questionSourceContents,
            questionContextSnapshot: $questionContextSnapshot,
        );
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $className
     * @return list<T>
     */
    private static function typedList(mixed $value, string $className, string $field): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException("{$field} must be a list of {$className}.");
        }
        $out = [];
        foreach ($value as $i => $item) {
            if (! $item instanceof $className) {
                throw new InvalidArgumentException("{$field}[{$i}] must be an instance of {$className}.");
            }
            $out[] = $item;
        }

        return $out;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $className
     * @param  callable(T): string  $idExtractor
     * @return list<T>
     */
    private static function uniqueTypedList(
        mixed $value,
        string $className,
        string $field,
        callable $idExtractor,
        bool $forbidReservedPrefix,
    ): array {
        $items = self::typedList($value, $className, $field);
        $seen = [];
        foreach ($items as $i => $item) {
            $id = $idExtractor($item);
            if ($forbidReservedPrefix) {
                AtlasNamespaceGuard::assertNotReserved($id, "{$field}[{$i}].id");
            }
            if (isset($seen[$id])) {
                throw new InvalidArgumentException(
                    "Duplicate identifier '{$id}' in {$field}: silent last-write-wins overwrite is prohibited.",
                );
            }
            $seen[$id] = true;
        }

        return $items;
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value, string $field): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException("{$field} must be a list of non-blank strings.");
        }
        $out = [];
        foreach ($value as $i => $item) {
            $out[] = GraphInput::nonBlankString($item, "{$field}[{$i}]");
        }

        return $out;
    }

    /**
     * @return array<int|string, AtlasAdoptionRecord>
     */
    private static function adoptionMap(mixed $value): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException('adoptionsByRuleId must be a map of ruleKey => AtlasAdoptionRecord.');
        }
        $out = [];
        foreach ($value as $k => $v) {
            $key = GraphInput::nonBlankString((string) $k, 'adoptionsByRuleId key');
            if (! $v instanceof AtlasAdoptionRecord) {
                throw new InvalidArgumentException("adoptionsByRuleId[{$key}] must be an AtlasAdoptionRecord.");
            }
            $out[$key] = $v;
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /**
     * @return array<int|string, list<bool>>
     */
    private static function behavioralObsMap(mixed $value): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException('behavioralObservationsByRuleId must be a map of ruleKey => list<bool>.');
        }
        $out = [];
        foreach ($value as $k => $list) {
            $key = GraphInput::nonBlankString((string) $k, 'behavioralObservationsByRuleId key');
            if (! is_array($list) || ! array_is_list($list)) {
                throw new InvalidArgumentException("behavioralObservationsByRuleId[{$key}] must be a list of strict booleans.");
            }
            $bools = [];
            foreach ($list as $i => $b) {
                $bools[] = GraphInput::strictBool($b, "behavioralObservationsByRuleId[{$key}][{$i}]");
            }
            $out[$key] = $bools;
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /**
     * @return array<int|string, bool>
     */
    private static function boolMap(mixed $value, string $field): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException("{$field} must be a map of string => strict bool.");
        }
        $out = [];
        foreach ($value as $k => $v) {
            $key = GraphInput::nonBlankString((string) $k, "{$field} key");
            $out[$key] = GraphInput::strictBool($v, "{$field}[{$key}]");
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /**
     * Validates optional C5 (PR #56) new question-generation context (NEVER reviving old `rephrased_question` or `question_revision`).
     *
     * @return array<string, mixed>|null
     */
    private static function validateC5Context(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        if (! is_array($value)) {
            throw new InvalidArgumentException('c5QuestionContext must be an associative array or null.');
        }

        $forbiddenLegacyKeys = ['rephrased_question', 'original_question', 'question_revision'];
        foreach ($forbiddenLegacyKeys as $legacyKey) {
            if (array_key_exists($legacyKey, $value)) {
                throw new InvalidArgumentException(
                    "Legacy C5 paraphrasing key '{$legacyKey}' is prohibited; use PR #56 question-generation context (code, description, reason, alternatives, file, snippet).",
                );
            }
        }

        $allowedKeys = ['code', 'description', 'reason', 'alternatives', 'file', 'snippet'];
        /** @var array<string, mixed> $clean */
        $clean = [];
        foreach ($value as $k => $v) {
            if (! is_string($k) || ! in_array($k, $allowedKeys, true)) {
                throw new InvalidArgumentException('Unsupported c5QuestionContext key.');
            }
            if ($k === 'alternatives') {
                $clean[$k] = self::stringList($v, 'c5QuestionContext.alternatives');
            } else {
                $clean[$k] = GraphInput::nonBlankString($v, "c5QuestionContext.{$k}");
            }
        }
        ksort($clean, SORT_STRING);

        return $clean;
    }
}
