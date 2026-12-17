<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\SourceRange;
use InvalidArgumentException;

/**
 * Explicit evidence item supporting or refuting conditions/hypotheses during SDA (G3-P01-F1 / Sections 5 & 9).
 *
 * Distinguishes evidence kind, target applicability (`targetNodeId`, `targetKariCode`, `applicableConditionIds`),
 * and version-binding policy (`crossSnapshotPolicy`, `reverificationEvidenceId`), and encodes the FULL
 * SnapshotId (projectId, importId, runId, revision, rootPath) in canonical serialization (CE-G3-R1-06a).
 */
final readonly class DiagnosisEvidence
{
    public const KIND_SPECIFICATION = 'specification';

    public const KIND_CLIENT_ANSWER = 'client_answer';

    public const KIND_MARKER_OBSERVATION = 'marker_observation';

    public const KIND_CODE_OBSERVATION = 'code_observation';

    public const KIND_VERIFICATION_RECORD = 'verification_record';

    public const KIND_EXTERNAL_REFERENCE = 'external_reference';

    public const KIND_RESOLUTION_ATTESTATION = 'resolution_attestation';

    public const SNAPSHOT_POLICY_CURRENT_ONLY = 'current_snapshot_only';

    public const SNAPSHOT_POLICY_CROSS_SNAPSHOT_SPECIFICATION = 'cross_snapshot_specification';

    public const SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD = 'reverified_carry_forward';

    public const VERIFICATION_OUTCOME_PASSED = 'passed';

    public const VERIFICATION_OUTCOME_FAILED = 'failed';

    public const VERIFICATION_OUTCOME_INCONCLUSIVE = 'inconclusive';

    public const VERIFICATION_OUTCOME_NOT_EXECUTED = 'not_executed';

    public const VERIFICATION_OUTCOME_UNKNOWN = 'unknown';

    private const ALLOWED_VERIFICATION_OUTCOMES = [
        self::VERIFICATION_OUTCOME_PASSED => true,
        self::VERIFICATION_OUTCOME_FAILED => true,
        self::VERIFICATION_OUTCOME_INCONCLUSIVE => true,
        self::VERIFICATION_OUTCOME_NOT_EXECUTED => true,
        self::VERIFICATION_OUTCOME_UNKNOWN => true,
    ];

    private const ALLOWED_KINDS = [
        self::KIND_SPECIFICATION => true,
        self::KIND_CLIENT_ANSWER => true,
        self::KIND_MARKER_OBSERVATION => true,
        self::KIND_CODE_OBSERVATION => true,
        self::KIND_VERIFICATION_RECORD => true,
        self::KIND_EXTERNAL_REFERENCE => true,
        self::KIND_RESOLUTION_ATTESTATION => true,
    ];

    private const ALLOWED_SNAPSHOT_POLICIES = [
        self::SNAPSHOT_POLICY_CURRENT_ONLY => true,
        self::SNAPSHOT_POLICY_CROSS_SNAPSHOT_SPECIFICATION => true,
        self::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD => true,
    ];

    public string $id;

    public string $kind;

    public string $summary;

    public ?SnapshotId $boundSnapshot;

    public ?SourceRange $location;

    public ?string $referenceUri;

    /** @var array<string, string> */
    public array $attributes;

    public ?string $targetNodeId;

    public ?string $targetKariCode;

    /** @var list<string> */
    public array $applicableConditionIds;

    public string $crossSnapshotPolicy;

    public ?string $reverificationEvidenceId;

    public ?string $verificationOutcome;

    public ?string $reverifiedEvidenceId;

    /**
     * @param  array<string, string>  $attributes
     * @param  list<string>  $applicableConditionIds
     */
    public function __construct(
        mixed $id,
        mixed $kind,
        mixed $summary,
        mixed $boundSnapshot = null,
        mixed $location = null,
        mixed $referenceUri = null,
        mixed $attributes = [],
        mixed $targetNodeId = null,
        mixed $targetKariCode = null,
        mixed $applicableConditionIds = [],
        mixed $crossSnapshotPolicy = self::SNAPSHOT_POLICY_CURRENT_ONLY,
        mixed $reverificationEvidenceId = null,
        mixed $verificationOutcome = null,
        mixed $reverifiedEvidenceId = null,
    ) {
        $this->id = GraphInput::nonBlankString($id, 'id');
        $normKind = GraphInput::nonBlankString($kind, 'kind');
        if (! isset(self::ALLOWED_KINDS[$normKind])) {
            throw new InvalidArgumentException("Invalid evidence kind '{$normKind}'.");
        }
        $this->kind = $normKind;
        $this->summary = GraphInput::nonBlankString($summary, 'summary');

        if ($boundSnapshot !== null && ! $boundSnapshot instanceof SnapshotId) {
            throw new InvalidArgumentException('boundSnapshot must be an instance of SnapshotId or null.');
        }
        if ($location !== null && ! $location instanceof SourceRange) {
            throw new InvalidArgumentException('location must be an instance of SourceRange or null.');
        }
        if ($boundSnapshot !== null && $location !== null && ! $boundSnapshot->equals($location->snapshot)) {
            throw new InvalidArgumentException('Evidence location snapshot must match boundSnapshot.');
        }

        $uri = $referenceUri === null ? null : GraphInput::nonBlankString($referenceUri, 'referenceUri');

        // @phpstan-ignore function.alreadyNarrowedType (runtime guard for untyped/coercive callers despite PHPDoc)
        if (! is_array($attributes)) {
            throw new InvalidArgumentException('attributes must be a map of non-blank string keys to string values.');
        }
        /** @var array<string, string> $normAttrs */
        $normAttrs = [];
        foreach ($attributes as $k => $v) {
            $key = GraphInput::nonBlankString($k, 'attributes.key');
            // @phpstan-ignore function.alreadyNarrowedType (runtime guard for untyped/coercive callers despite PHPDoc)
            if (! is_string($v)) {
                throw new InvalidArgumentException("attributes.{$key} must be a string.");
            }
            $normAttrs[$key] = $v;
        }
        ksort($normAttrs, SORT_STRING);

        $tNode = $targetNodeId === null ? null : GraphInput::nonBlankString($targetNodeId, 'targetNodeId');
        $tKari = $targetKariCode === null ? null : GraphInput::nonBlankString($targetKariCode, 'targetKariCode');

        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType, booleanOr.alwaysFalse (runtime guard for untyped/coercive callers)
        if (! is_array($applicableConditionIds) || ! array_is_list($applicableConditionIds)) {
            throw new InvalidArgumentException('applicableConditionIds must be a list of non-blank strings.');
        }
        /** @var array<string, string> $condSet */
        $condSet = [];
        foreach ($applicableConditionIds as $idx => $cid) {
            $id = GraphInput::nonBlankString($cid, "applicableConditionIds.{$idx}");
            $condSet['id:'.$id] = $id;
        }
        $normCondIds = array_values($condSet);
        sort($normCondIds, SORT_STRING);

        $policy = GraphInput::nonBlankString($crossSnapshotPolicy, 'crossSnapshotPolicy');
        if (! isset(self::ALLOWED_SNAPSHOT_POLICIES[$policy])) {
            throw new InvalidArgumentException("Invalid crossSnapshotPolicy '{$policy}'.");
        }

        $reverifyId = $reverificationEvidenceId === null ? null : GraphInput::nonBlankString($reverificationEvidenceId, 'reverificationEvidenceId');
        if ($policy === self::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD && $reverifyId === null) {
            throw new InvalidArgumentException('reverificationEvidenceId is required when crossSnapshotPolicy is reverified_carry_forward.');
        }
        if ($policy !== self::SNAPSHOT_POLICY_REVERIFIED_CARRY_FORWARD && $reverifyId !== null) {
            throw new InvalidArgumentException('reverificationEvidenceId is only allowed when crossSnapshotPolicy is reverified_carry_forward.');
        }

        $vOutcome = $verificationOutcome === null ? null : GraphInput::nonBlankString($verificationOutcome, 'verificationOutcome');
        if ($vOutcome !== null && ! isset(self::ALLOWED_VERIFICATION_OUTCOMES[$vOutcome])) {
            throw new InvalidArgumentException("Invalid verificationOutcome '{$vOutcome}'.");
        }
        $revTargetId = $reverifiedEvidenceId === null ? null : GraphInput::nonBlankString($reverifiedEvidenceId, 'reverifiedEvidenceId');

        $this->boundSnapshot = $boundSnapshot;
        $this->location = $location;
        $this->referenceUri = $uri;
        $this->attributes = $normAttrs;
        $this->targetNodeId = $tNode;
        $this->targetKariCode = $tKari;
        $this->applicableConditionIds = $normCondIds;
        $this->crossSnapshotPolicy = $policy;
        $this->reverificationEvidenceId = $reverifyId;
        $this->verificationOutcome = $vOutcome;
        $this->reverifiedEvidenceId = $revTargetId;
    }

    /**
     * Resolve the normalized verification outcome for a verification record (G3-P01-F3 / INV-F3-03 / CE-R3-04).
     *
     * Strictly separates explicit `passed`, `failed`, `inconclusive`, `not_executed`, and `unknown`.
     * Never defaults omitted/null outcomes to `passed`, preserves explicit failures against auxiliary
     * attribute conflicts, and downgrades other conflicting field vs attribute outcomes to `inconclusive`.
     */
    public function resolveVerificationOutcome(): string
    {
        if ($this->kind !== self::KIND_VERIFICATION_RECORD) {
            return self::VERIFICATION_OUTCOME_UNKNOWN;
        }

        $attrOutcome = null;
        if (isset($this->attributes['verification_outcome'])) {
            $rawAttr = strtolower(trim($this->attributes['verification_outcome']));
            $attrOutcome = match ($rawAttr) {
                'passed', 'verified' => self::VERIFICATION_OUTCOME_PASSED,
                'failed' => self::VERIFICATION_OUTCOME_FAILED,
                'inconclusive', 'pending' => self::VERIFICATION_OUTCOME_INCONCLUSIVE,
                'not_executed', 'skipped' => self::VERIFICATION_OUTCOME_NOT_EXECUTED,
                default => self::VERIFICATION_OUTCOME_UNKNOWN,
            };
        }

        if ($this->verificationOutcome === self::VERIFICATION_OUTCOME_FAILED) {
            return self::VERIFICATION_OUTCOME_FAILED;
        }

        if ($this->verificationOutcome !== null && $attrOutcome !== null) {
            if ($this->verificationOutcome !== $attrOutcome) {
                return self::VERIFICATION_OUTCOME_INCONCLUSIVE;
            }

            return $this->verificationOutcome;
        }

        return $this->verificationOutcome ?? $attrOutcome ?? self::VERIFICATION_OUTCOME_UNKNOWN;
    }

    /**
     * Determine whether this evidence is an explicitly passing verification record (INV-F3-03).
     * Omitted/null outcomes resolve to `unknown` and NEVER pass by default.
     */
    public function isPassingVerificationRecord(): bool
    {
        return $this->kind === self::KIND_VERIFICATION_RECORD
            && $this->resolveVerificationOutcome() === self::VERIFICATION_OUTCOME_PASSED;
    }

    /**
     * Determine whether this evidence is an explicitly failing verification record (INV-F3-03).
     */
    public function isFailingVerificationRecord(): bool
    {
        return $this->kind === self::KIND_VERIFICATION_RECORD
            && $this->resolveVerificationOutcome() === self::VERIFICATION_OUTCOME_FAILED;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'summary' => $this->summary,
            'bound_snapshot' => self::encodeSnapshot($this->boundSnapshot),
            'bound_snapshot_revision' => $this->boundSnapshot?->revision,
            'location' => $this->location === null ? null : [
                'snapshot' => self::encodeSnapshot($this->location->snapshot),
                'path' => $this->location->path,
                'start_line' => $this->location->startLine,
                'end_line' => $this->location->endLine,
                'content_sha256' => $this->location->contentSha256,
            ],
            'reference_uri' => $this->referenceUri,
            'attributes' => $this->attributes,
            'target_node_id' => $this->targetNodeId,
            'target_kari_code' => $this->targetKariCode,
            'applicable_condition_ids' => $this->applicableConditionIds,
            'cross_snapshot_policy' => $this->crossSnapshotPolicy,
            'reverification_evidence_id' => $this->reverificationEvidenceId,
            'verification_outcome' => $this->verificationOutcome,
            'reverified_evidence_id' => $this->reverifiedEvidenceId,
        ];
    }

    /**
     * @return array{project_id: string, import_id: string, run_id: string, revision: string, root_path: string}|null
     */
    private static function encodeSnapshot(?SnapshotId $s): ?array
    {
        if ($s === null) {
            return null;
        }

        return [
            'project_id' => $s->projectId,
            'import_id' => $s->importId,
            'run_id' => $s->runId,
            'revision' => $s->revision,
            'root_path' => $s->rootPath,
        ];
    }
}
