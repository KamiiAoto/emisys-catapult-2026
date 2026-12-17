<?php

declare(strict_types=1);

namespace App\MosaicCode\Verification;

use App\MosaicCode\Graph\GraphValidator;

/**
 * Minimal G7 connection layer validating provisional-profile G3 candidate raw JSON
 * against an app-owned TrustedVerificationContext backed by existing DVB
 * (GraphValidator, GraphScopeValidator, GraphVerificationReport, VerificationSubjectBinding).
 *
 * Responsibilities:
 * - Strict raw JSON decoding (duplicate keys, lone surrogates, limits, non-finite numbers)
 * - Target snapshot / context binding check (reusing DVB VerificationSubjectBinding)
 * - Provisional G7-I01-PREP G3 schema & type validation (rejecting unknown / app-owned keys)
 * - Source evidence path, line range, and exact quote verification
 * - Verified GraphResult node existence & local evidence containment check
 * - Same-snapshot KARI code existence check & existing-marker line overlap finding
 * - Explicit separation of candidate-only status from semantic validity or human approval
 *
 * Out of scope (must NOT be duplicated here):
 * - A1 question generation or A1 response structure validation (owned by A1 #28)
 * - G3-P02-F8 deterministic SDA/Atlas diagnosis core (owned by SA1 / #38)
 * - G4 developer approval workflow (owned by #40)
 */
final class G3CandidateReferenceValidator
{
    public function __construct(
        private readonly StrictJsonDecoder $decoder = new StrictJsonDecoder,
        private readonly GraphValidator $graphValidator = new GraphValidator,
        private readonly CandidateVerificationLimits $limits = new CandidateVerificationLimits,
    ) {}

    /**
     * Validate a raw G3 candidate JSON payload against the trusted app-owned context.
     *
     * `$requestBinding` must be captured by the application at request creation time
     * and must NEVER be taken from AI output.
     */
    public function validate(
        mixed $rawJson,
        TrustedVerificationContext $context,
        mixed $requestBinding,
    ): G3CandidateVerificationResult {
        $dimensions = [
            CandidateVerificationCategory::ContextBinding->value => false,
            CandidateVerificationCategory::StructureAndType->value => false,
            CandidateVerificationCategory::SourceEvidence->value => false,
            CandidateVerificationCategory::NodeReference->value => false,
            CandidateVerificationCategory::KariReference->value => false,
            CandidateVerificationCategory::CandidateBoundary->value => false,
        ];

        // 1. Target version / DVB subject binding check.
        if (! is_string($requestBinding) || ! hash_equals($context->contextBinding, $requestBinding)) {
            return $this->reject(
                $context,
                $dimensions,
                new CandidateVerificationViolation(
                    code: 'stale_or_wrong_context',
                    category: CandidateVerificationCategory::ContextBinding,
                    path: 'context.binding',
                    message: 'Request context binding does not match current trusted snapshot context.',
                ),
            );
        }

        if (! $context->verificationReport->appliesTo($context->graph, $context->manifest, $context->coverageReport)) {
            return $this->reject(
                $context,
                $dimensions,
                new CandidateVerificationViolation(
                    code: 'graph_subject_mismatch',
                    category: CandidateVerificationCategory::ContextBinding,
                    path: 'context.verificationReport',
                    message: 'GraphVerificationReport subject binding does not match provided graph, manifest, and coverage report.',
                ),
            );
        }

        if (! $context->verificationReport->referenceIntegrityPassed || $this->graphValidator->validate($context->graph) !== []) {
            return $this->reject(
                $context,
                $dimensions,
                new CandidateVerificationViolation(
                    code: 'graph_reference_integrity_failed',
                    category: CandidateVerificationCategory::ContextBinding,
                    path: 'context.graph',
                    message: 'GraphResult failed DVB reference integrity verification.',
                ),
            );
        }

        $dimensions[CandidateVerificationCategory::ContextBinding->value] = true;

        // 2. Strict raw JSON decoding.
        if (! is_string($rawJson)) {
            return $this->reject(
                $context,
                $dimensions,
                new CandidateVerificationViolation(
                    code: 'invalid_raw_type',
                    category: CandidateVerificationCategory::StructureAndType,
                    path: '$',
                    message: 'Raw payload must be a string.',
                ),
            );
        }

        try {
            $decoded = $this->decoder->decode($rawJson, $this->limits->maxRawBytes, $this->limits->maxDepth);
        } catch (StrictJsonException $e) {
            return $this->reject(
                $context,
                $dimensions,
                new CandidateVerificationViolation(
                    code: $e->reasonCode,
                    category: CandidateVerificationCategory::StructureAndType,
                    path: '$',
                    message: $e->getMessage(),
                ),
            );
        }

        // 3. Top-level shape: strictly {candidates: [...]}. Rejects unknown / app-owned keys (e.g., snapshot, status, approved).
        $shapeViolation = $this->requireExactObjectKeys($decoded, ['candidates'], '$');
        if ($shapeViolation !== null) {
            return $this->reject($context, $dimensions, $shapeViolation);
        }

        /** @var StrictJsonObject $decoded */
        $rawCandidates = $decoded->get('candidates');
        $arrayViolation = $this->requireList($rawCandidates, $this->limits->maxCandidates, '$.candidates');
        if ($arrayViolation !== null) {
            return $this->reject($context, $dimensions, $arrayViolation);
        }

        /** @var list<mixed> $rawCandidates */
        $verifiedCandidates = [];
        $seenCandidates = [];
        $hasExistingOverlap = false;

        foreach ($rawCandidates as $index => $candidateObj) {
            $basePath = "$.candidates.{$index}";

            $candidateShapeViolation = $this->requireExactObjectKeys(
                $candidateObj,
                ['description', 'evidence', 'node_ids', 'kari_codes'],
                $basePath,
            );
            if ($candidateShapeViolation !== null) {
                return $this->reject($context, $dimensions, $candidateShapeViolation);
            }

            /** @var StrictJsonObject $candidateObj */
            $description = $candidateObj->get('description');
            $descViolation = $this->requireValidText($description, $this->limits->maxDescriptionLength, "{$basePath}.description");
            if ($descViolation !== null) {
                return $this->reject($context, $dimensions, $descViolation);
            }
            /** @var string $description */
            $evidenceObj = $candidateObj->get('evidence');
            $evidenceShapeViolation = $this->requireExactObjectKeys(
                $evidenceObj,
                ['file', 'start_line', 'end_line', 'quote'],
                "{$basePath}.evidence",
            );
            if ($evidenceShapeViolation !== null) {
                return $this->reject($context, $dimensions, $evidenceShapeViolation);
            }

            /** @var StrictJsonObject $evidenceObj */
            $file = $evidenceObj->get('file');
            $fileTextViolation = $this->requireValidText($file, $this->limits->maxFilePathLength, "{$basePath}.evidence.file");
            if ($fileTextViolation !== null) {
                return $this->reject($context, $dimensions, $fileTextViolation);
            }
            /** @var string $file */
            $quote = $evidenceObj->get('quote');
            $quoteTextViolation = $this->requireValidText($quote, $this->limits->maxQuoteLength, "{$basePath}.evidence.quote");
            if ($quoteTextViolation !== null) {
                return $this->reject($context, $dimensions, $quoteTextViolation);
            }
            /** @var string $quote */

            // 4. Source evidence integrity check (case-sensitive exact path, int line types, valid range, exact quote match).
            if (! array_key_exists($file, $context->sourceLinesByPath)) {
                return $this->reject(
                    $context,
                    $dimensions,
                    new CandidateVerificationViolation(
                        code: 'unknown_file',
                        category: CandidateVerificationCategory::SourceEvidence,
                        path: "{$basePath}.evidence.file",
                        message: "Evidence file '{$file}' is not present in trusted snapshot files.",
                    ),
                );
            }

            $startLine = $evidenceObj->get('start_line');
            $endLine = $evidenceObj->get('end_line');
            if (! is_int($startLine) || ! is_int($endLine)) {
                return $this->reject(
                    $context,
                    $dimensions,
                    new CandidateVerificationViolation(
                        code: 'invalid_line_type',
                        category: CandidateVerificationCategory::SourceEvidence,
                        path: "{$basePath}.evidence",
                        message: 'Evidence start_line and end_line must be integers.',
                    ),
                );
            }

            $fileLines = $context->sourceLinesByPath[$file];
            $lineCount = count($fileLines);
            if ($startLine < 1 || $endLine < $startLine || $endLine > $lineCount) {
                return $this->reject(
                    $context,
                    $dimensions,
                    new CandidateVerificationViolation(
                        code: 'invalid_line_range',
                        category: CandidateVerificationCategory::SourceEvidence,
                        path: "{$basePath}.evidence",
                        message: "Evidence line range [{$startLine}, {$endLine}] is outside valid file bounds [1, {$lineCount}].",
                    ),
                );
            }

            $expectedQuote = implode("\n", array_slice($fileLines, $startLine - 1, $endLine - $startLine + 1));
            if ($quote !== $expectedQuote) {
                return $this->reject(
                    $context,
                    $dimensions,
                    new CandidateVerificationViolation(
                        code: 'evidence_mismatch',
                        category: CandidateVerificationCategory::SourceEvidence,
                        path: "{$basePath}.evidence.quote",
                        message: "Evidence quote does not match actual source lines {$startLine}..{$endLine} of '{$file}'.",
                    ),
                );
            }

            $candidateKey = implode("\0", [$file, (string) $startLine, (string) $endLine, $description]);
            if (isset($seenCandidates[$candidateKey])) {
                return $this->reject(
                    $context,
                    $dimensions,
                    new CandidateVerificationViolation(
                        code: 'duplicate_candidate',
                        category: CandidateVerificationCategory::StructureAndType,
                        path: $basePath,
                        message: 'Duplicate candidate entry with identical file, line range, and description.',
                    ),
                );
            }
            $seenCandidates[$candidateKey] = true;

            // 5. Node & KARI reference arrays.
            $rawNodeIds = $candidateObj->get('node_ids');
            $nodeListViolation = $this->requireList($rawNodeIds, $this->limits->maxNodeRefs, "{$basePath}.node_ids");
            if ($nodeListViolation !== null) {
                return $this->reject($context, $dimensions, $nodeListViolation);
            }
            /** @var list<mixed> $rawNodeIds */
            $rawKariCodes = $candidateObj->get('kari_codes');
            $kariListViolation = $this->requireList($rawKariCodes, $this->limits->maxKariRefs, "{$basePath}.kari_codes");
            if ($kariListViolation !== null) {
                return $this->reject($context, $dimensions, $kariListViolation);
            }
            /** @var list<mixed> $rawKariCodes */
            $nodeIds = [];
            $seenNodeIds = [];
            foreach ($rawNodeIds as $nIdx => $nodeId) {
                if (! is_string($nodeId)) {
                    return $this->reject(
                        $context,
                        $dimensions,
                        new CandidateVerificationViolation(
                            code: 'invalid_reference_type',
                            category: CandidateVerificationCategory::NodeReference,
                            path: "{$basePath}.node_ids.{$nIdx}",
                            message: 'Node reference ID must be a string.',
                        ),
                    );
                }

                $nKey = 'n:'.$nodeId;
                if (isset($seenNodeIds[$nKey])) {
                    return $this->reject(
                        $context,
                        $dimensions,
                        new CandidateVerificationViolation(
                            code: 'duplicate_reference',
                            category: CandidateVerificationCategory::NodeReference,
                            path: "{$basePath}.node_ids.{$nIdx}",
                            message: "Duplicate node reference '{$nodeId}'.",
                        ),
                    );
                }
                $seenNodeIds[$nKey] = true;

                if (! isset($context->nodesById[$nKey])) {
                    return $this->reject(
                        $context,
                        $dimensions,
                        new CandidateVerificationViolation(
                            code: 'unknown_node',
                            category: CandidateVerificationCategory::NodeReference,
                            path: "{$basePath}.node_ids.{$nIdx}",
                            message: "Referenced node '{$nodeId}' does not exist in verified GraphResult.",
                        ),
                    );
                }

                $nodeIds[] = $nodeId;
            }

            $kariCodes = [];
            $seenKariCodes = [];
            foreach ($rawKariCodes as $kIdx => $kariCode) {
                if (! is_string($kariCode)) {
                    return $this->reject(
                        $context,
                        $dimensions,
                        new CandidateVerificationViolation(
                            code: 'invalid_reference_type',
                            category: CandidateVerificationCategory::KariReference,
                            path: "{$basePath}.kari_codes.{$kIdx}",
                            message: 'KARI reference code must be a string.',
                        ),
                    );
                }

                $kKey = 'k:'.$kariCode;
                if (isset($seenKariCodes[$kKey])) {
                    return $this->reject(
                        $context,
                        $dimensions,
                        new CandidateVerificationViolation(
                            code: 'duplicate_reference',
                            category: CandidateVerificationCategory::KariReference,
                            path: "{$basePath}.kari_codes.{$kIdx}",
                            message: "Duplicate KARI reference '{$kariCode}'.",
                        ),
                    );
                }
                $seenKariCodes[$kKey] = true;

                if (! isset($context->kariCodeLookup[$kKey])) {
                    return $this->reject(
                        $context,
                        $dimensions,
                        new CandidateVerificationViolation(
                            code: 'unknown_kari',
                            category: CandidateVerificationCategory::KariReference,
                            path: "{$basePath}.kari_codes.{$kIdx}",
                            message: "Referenced KARI code '{$kariCode}' does not exist in trusted snapshot KARI set.",
                        ),
                    );
                }

                $kariCodes[] = $kariCode;
            }

            // Local evidence containment check for referenced nodes (provisional local evidence role).
            foreach ($nodeIds as $nIdx => $nodeId) {
                $node = $context->nodesById['n:'.$nodeId];
                $source = $node->source;
                if (
                    $source === null
                    || $source->path !== $file
                    || $source->startLine > $startLine
                    || $source->endLine < $endLine
                ) {
                    return $this->reject(
                        $context,
                        $dimensions,
                        new CandidateVerificationViolation(
                            code: 'node_evidence_mismatch',
                            category: CandidateVerificationCategory::NodeReference,
                            path: "{$basePath}.node_ids.{$nIdx}",
                            message: "Referenced node '{$nodeId}' does not contain evidence range {$file}:{$startLine}-{$endLine}.",
                        ),
                    );
                }
            }

            // Existing KARI marker line overlap check (review finding only; does not prove unrecorded KARI).
            $overlaps = false;
            $markedLines = $context->markedLinesLookup[$file] ?? [];
            for ($line = $startLine; $line <= $endLine; $line++) {
                if (isset($markedLines[$line])) {
                    $overlaps = true;
                    break;
                }
            }

            if ($overlaps) {
                $hasExistingOverlap = true;
            }

            $verifiedCandidates[] = new VerifiedG3Candidate(
                description: $description,
                file: $file,
                startLine: $startLine,
                endLine: $endLine,
                quote: $quote,
                nodeIds: $nodeIds,
                kariCodes: $kariCodes,
                overlapsExistingMarker: $overlaps,
            );
        }

        $dimensions[CandidateVerificationCategory::StructureAndType->value] = true;
        $dimensions[CandidateVerificationCategory::SourceEvidence->value] = true;
        $dimensions[CandidateVerificationCategory::NodeReference->value] = true;
        $dimensions[CandidateVerificationCategory::KariReference->value] = true;
        $dimensions[CandidateVerificationCategory::CandidateBoundary->value] = true;

        return new G3CandidateVerificationResult(
            outcome: $hasExistingOverlap
                ? CandidateVerificationOutcome::ReviewExistingOverlap
                : CandidateVerificationOutcome::Candidate,
            snapshot: $context->snapshot(),
            graphSubjectBinding: $context->verificationReport->subject,
            contextBinding: $context->contextBinding,
            candidates: $verifiedCandidates,
            violations: [],
            dimensionChecks: $dimensions,
        );
    }

    /**
     * @param  list<string>  $expectedKeys
     */
    private function requireExactObjectKeys(
        mixed $value,
        array $expectedKeys,
        string $path,
    ): ?CandidateVerificationViolation {
        if (! $value instanceof StrictJsonObject) {
            return new CandidateVerificationViolation(
                code: 'invalid_fields',
                category: CandidateVerificationCategory::StructureAndType,
                path: $path,
                message: 'Expected a JSON object with exact required fields.',
            );
        }

        $actualKeys = $value->keys();
        sort($actualKeys, SORT_STRING);
        $sortedExpected = $expectedKeys;
        sort($sortedExpected, SORT_STRING);

        if ($actualKeys !== $sortedExpected) {
            $category = $this->hasAppOwnedExtraKey($actualKeys, $sortedExpected)
                ? CandidateVerificationCategory::CandidateBoundary
                : CandidateVerificationCategory::StructureAndType;

            return new CandidateVerificationViolation(
                code: 'invalid_fields',
                category: $category,
                path: $path,
                message: 'JSON object keys do not match exact required field set.',
            );
        }

        return null;
    }

    /**
     * @param  list<string>  $actualKeys
     * @param  list<string>  $expectedKeys
     */
    private function hasAppOwnedExtraKey(array $actualKeys, array $expectedKeys): bool
    {
        $extra = array_diff($actualKeys, $expectedKeys);
        $appOwned = ['status', 'snapshot', 'approved', 'confirmed', 'request_id', 'input_hash'];

        return array_intersect($extra, $appOwned) !== [];
    }

    private function requireList(mixed $value, int $limit, string $path): ?CandidateVerificationViolation
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return new CandidateVerificationViolation(
                code: 'invalid_type',
                category: CandidateVerificationCategory::StructureAndType,
                path: $path,
                message: 'Expected a JSON array.',
            );
        }

        if (count($value) > $limit) {
            return new CandidateVerificationViolation(
                code: 'array_limit',
                category: CandidateVerificationCategory::StructureAndType,
                path: $path,
                message: "JSON array exceeds limit of {$limit} elements.",
            );
        }

        return null;
    }

    private function requireValidText(mixed $value, int $limit, string $path): ?CandidateVerificationViolation
    {
        if (! is_string($value)) {
            return new CandidateVerificationViolation(
                code: 'invalid_type',
                category: CandidateVerificationCategory::StructureAndType,
                path: $path,
                message: 'Expected a string value.',
            );
        }

        // Reject empty or whitespace / invisible format / control-only strings.
        $hasVisibleChar = preg_match('/[^\p{Z}\s\p{Cf}\p{Cc}\p{Cs}]/u', $value) === 1;
        if (! $hasVisibleChar) {
            return new CandidateVerificationViolation(
                code: 'empty_text',
                category: CandidateVerificationCategory::StructureAndType,
                path: $path,
                message: 'Text value must contain at least one visible character.',
            );
        }

        if (mb_strlen($value, 'UTF-8') > $limit) {
            return new CandidateVerificationViolation(
                code: 'text_limit',
                category: CandidateVerificationCategory::StructureAndType,
                path: $path,
                message: "Text value exceeds maximum length of {$limit} Unicode code points.",
            );
        }

        // Reject control characters (Unicode Cc) other than \n, \t, \r.
        if (preg_match('/(?!\n|\t|\r)\p{Cc}/u', $value) === 1) {
            return new CandidateVerificationViolation(
                code: 'control_character',
                category: CandidateVerificationCategory::StructureAndType,
                path: $path,
                message: 'Text value contains forbidden control character.',
            );
        }

        return null;
    }

    /**
     * @param  array<string, bool>  $dimensions
     */
    private function reject(
        TrustedVerificationContext $context,
        array $dimensions,
        CandidateVerificationViolation $violation,
    ): G3CandidateVerificationResult {
        return new G3CandidateVerificationResult(
            outcome: CandidateVerificationOutcome::Rejected,
            snapshot: $context->snapshot(),
            graphSubjectBinding: $context->verificationReport->subject,
            contextBinding: $context->contextBinding,
            candidates: [],
            violations: [$violation],
            dimensionChecks: $dimensions,
        );
    }
}
