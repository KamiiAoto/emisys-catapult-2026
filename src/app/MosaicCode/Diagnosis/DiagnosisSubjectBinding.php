<?php

declare(strict_types=1);

namespace App\MosaicCode\Diagnosis;

use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\SourceRange;
use App\MosaicCode\Graph\StructureNode;
use App\MosaicCode\Graph\StructureRef;
use App\MosaicCode\Graph\Traversal\TraversalQuery;
use App\MosaicCode\Graph\Traversal\TraversalResult;
use App\MosaicCode\Graph\Traversal\TraversalSubjectBinding;
use App\MosaicCode\Graph\TypedEdge;
use InvalidArgumentException;

/**
 * Cryptographic subject binding tying a DiagnosisResult to the exact graph, target, DVB
 * reports, Wayfarer TraversalResults, conditions, evidences, hypotheses, and lifecycle state (G3-P01).
 *
 * Prevents silent reuse of stale diagnoses across different snapshots, requirements, or evidence sets.
 * SHA-256 digest equality is a practical integrity check, not a mathematical proof of collision absence.
 */
final readonly class DiagnosisSubjectBinding
{
    private function __construct(
        public SnapshotId $snapshot,
        public bool $subjectValid,
        public string $canonicalGraphDigest,
        public string $targetDigest,
        public string $dvbEvidenceDigest,
        public string $traversalBindingsDigest,
        public string $diagnosisContextDigest,
    ) {}

    public static function create(mixed $input, mixed $subjectValid = true): self
    {
        if (! $input instanceof DiagnosisInput) {
            throw new InvalidArgumentException('input must be an instance of DiagnosisInput.');
        }
        $valid = GraphInput::strictBool($subjectValid, 'subjectValid');

        return new self(
            snapshot: $input->graph->snapshot,
            subjectValid: $valid,
            canonicalGraphDigest: self::digestCanonicalGraph($input->graph),
            targetDigest: self::digestTarget($input->target),
            dvbEvidenceDigest: self::digestDvbEvidence($input),
            traversalBindingsDigest: self::digestTraversals($input->traversalResults),
            diagnosisContextDigest: self::digestContext($input),
        );
    }

    public function matchesInput(DiagnosisInput $input): bool
    {
        if (! $this->subjectValid || ! $this->snapshot->equals($input->graph->snapshot)) {
            return false;
        }

        return hash_equals($this->canonicalGraphDigest, self::digestCanonicalGraph($input->graph))
            && hash_equals($this->targetDigest, self::digestTarget($input->target))
            && hash_equals($this->dvbEvidenceDigest, self::digestDvbEvidence($input))
            && hash_equals($this->traversalBindingsDigest, self::digestTraversals($input->traversalResults))
            && hash_equals($this->diagnosisContextDigest, self::digestContext($input));
    }

    public function equals(self $other): bool
    {
        return $this->snapshot->equals($other->snapshot)
            && $this->subjectValid === $other->subjectValid
            && hash_equals($this->canonicalGraphDigest, $other->canonicalGraphDigest)
            && hash_equals($this->targetDigest, $other->targetDigest)
            && hash_equals($this->dvbEvidenceDigest, $other->dvbEvidenceDigest)
            && hash_equals($this->traversalBindingsDigest, $other->traversalBindingsDigest)
            && hash_equals($this->diagnosisContextDigest, $other->diagnosisContextDigest);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'snapshot' => [
                'project_id' => $this->snapshot->projectId,
                'import_id' => $this->snapshot->importId,
                'run_id' => $this->snapshot->runId,
                'revision' => $this->snapshot->revision,
                'root_path' => $this->snapshot->rootPath,
            ],
            'subject_valid' => $this->subjectValid,
            'canonical_graph_digest' => $this->canonicalGraphDigest,
            'target_digest' => $this->targetDigest,
            'dvb_evidence_digest' => $this->dvbEvidenceDigest,
            'traversal_bindings_digest' => $this->traversalBindingsDigest,
            'diagnosis_context_digest' => $this->diagnosisContextDigest,
        ];
    }

    private static function digestCanonicalGraph(GraphResult $graph): string
    {
        $nodes = array_map(
            static fn (StructureNode $n): array => [
                'nodeId' => bin2hex($n->reference->nodeId),
                'snapshot' => self::encodeSnapshot($n->reference->snapshot),
                'type' => $n->type->name,
                'source' => self::encodeRange($n->source),
            ],
            $graph->nodes,
        );
        usort($nodes, static fn (array $a, array $b): int => strcmp($a['nodeId'], $b['nodeId']) ?: strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));

        $edges = array_map(
            static fn (TypedEdge $e): array => [
                'id' => bin2hex($e->id),
                'source' => bin2hex($e->source->nodeId),
                'sourceSnapshot' => self::encodeSnapshot($e->source->snapshot),
                'target' => bin2hex($e->target->nodeId),
                'targetSnapshot' => self::encodeSnapshot($e->target->snapshot),
                'type' => $e->type->name,
                'site' => self::encodeRange($e->site),
            ],
            $graph->edges,
        );
        usort($edges, static fn (array $a, array $b): int => strcmp($a['id'], $b['id']) ?: strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));

        return hash('sha256', json_encode([
            'kind' => 'diagnosis_canonical_graph_v1',
            'snapshot' => self::encodeSnapshot($graph->snapshot),
            'coverage' => $graph->coverage->name,
            'nodes' => $nodes,
            'edges' => $edges,
        ], JSON_THROW_ON_ERROR));
    }

    private static function digestTarget(DiagnosisTarget $target): string
    {
        return hash('sha256', json_encode([
            'kind' => 'diagnosis_target_v1',
            'snapshot' => self::encodeSnapshot($target->snapshot),
            'structureRef' => $target->structureRef === null ? null : [
                'snapshot' => self::encodeSnapshot($target->structureRef->snapshot),
                'nodeId' => bin2hex($target->structureRef->nodeId),
            ],
            'focusLocation' => self::encodeRange($target->focusLocation),
            'targetGranularity' => bin2hex($target->targetGranularity),
            'scopeDescription' => bin2hex($target->scopeDescription),
            'kariCode' => $target->kariCode === null ? null : bin2hex($target->kariCode),
            'kariBindingEstablished' => $target->kariBindingEstablished,
        ], JSON_THROW_ON_ERROR));
    }

    private static function digestDvbEvidence(DiagnosisInput $input): string
    {
        // Reuse audited G1-P03-F1 TraversalSubjectBinding evidence canonicalization directly via toTraversalInput().
        $anchorRef = $input->target->structureRef ?? new StructureRef($input->graph->snapshot, '__diagnosis_anchor__');
        $probeQuery = TraversalQuery::forwardReachability($anchorRef, [RelationType::Calls]);

        return TraversalSubjectBinding::create($input->toTraversalInput(), $probeQuery, true)->evidenceDigest;
    }

    /**
     * @param  list<TraversalResult>  $traversals
     */
    private static function digestTraversals(array $traversals): string
    {
        $items = array_map(
            static fn (TraversalResult $tr): array => [
                'outcome' => $tr->outcome->value,
                'binding' => $tr->binding->toArray(),
                'query_scope_verdict' => $tr->assurance->queryScopeCoverageVerdict->value,
                'query_relation_scope_covered' => $tr->assurance->queryRelationScopeCovered,
                'exploration_truncated' => $tr->limitsReport->explorationTruncated,
                'induced_edge_set_complete' => $tr->subgraph->inducedEdgeSetComplete,
            ],
            $traversals,
        );
        usort($items, static fn (array $a, array $b): int => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));

        return hash('sha256', json_encode([
            'kind' => 'diagnosis_traversals_v1',
            'traversals' => $items,
        ], JSON_THROW_ON_ERROR));
    }

    private static function digestContext(DiagnosisInput $input): string
    {
        $conds = array_map(static fn (ConditionFact $c): array => $c->toArray(), $input->conditions);
        usort($conds, static fn (array $a, array $b): int => strcmp((string) $a['id'], (string) $b['id']) ?: strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));

        $evs = array_map(static fn (DiagnosisEvidence $e): array => $e->toArray(), $input->evidences);
        usort($evs, static fn (array $a, array $b): int => strcmp((string) $a['id'], (string) $b['id']) ?: strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));

        $hyps = array_map(static fn (DiagnosticHypothesis $h): array => $h->toArray(), $input->hypotheses);
        usort($hyps, static fn (array $a, array $b): int => strcmp((string) $a['id'], (string) $b['id']) ?: strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));

        $tReqs = array_map(static fn (TraversalRequirement $r): array => $r->toArray(), $input->traversalRequirements);
        usort($tReqs, static fn (array $a, array $b): int => strcmp((string) $a['id'], (string) $b['id']) ?: strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));

        return hash('sha256', json_encode([
            'kind' => 'diagnosis_context_v2',
            'conditions' => $conds,
            'evidences' => $evs,
            'hypotheses_explicit' => $hyps,
            'lifecycle' => $input->lifecycle->toArray(),
            'requiredResolutionConditionIds' => $input->requiredResolutionConditionIds,
            'requireCoverageForResolution' => $input->requireCoverageForResolution,
            'requireCompleteExploration' => $input->requireCompleteExploration,
            'traversalRequirements' => $tReqs,
            'requireCodeFixVerificationForResolution' => $input->requireCodeFixVerificationForResolution,
            'requireMarkerRemovalForResolution' => $input->requireMarkerRemovalForResolution,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{projectId: string, importId: string, runId: string, revision: string, rootPath: string}
     */
    private static function encodeSnapshot(SnapshotId $s): array
    {
        return [
            'projectId' => bin2hex($s->projectId),
            'importId' => bin2hex($s->importId),
            'runId' => bin2hex($s->runId),
            'revision' => bin2hex($s->revision),
            'rootPath' => bin2hex($s->rootPath),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function encodeRange(?SourceRange $range): ?array
    {
        if ($range === null) {
            return null;
        }

        return [
            'snapshot' => self::encodeSnapshot($range->snapshot),
            'path' => bin2hex($range->path),
            'startLine' => $range->startLine,
            'endLine' => $range->endLine,
            'contentSha256' => $range->contentSha256,
        ];
    }
}
