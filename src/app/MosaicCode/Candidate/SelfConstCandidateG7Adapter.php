<?php

declare(strict_types=1);

namespace App\MosaicCode\Candidate;

use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Verification\G3CandidateReferenceValidator;
use App\MosaicCode\Verification\G3CandidateVerificationResult;
use App\MosaicCode\Verification\TrustedVerificationContext;
use InvalidArgumentException;

/**
 * Isolated G7 adapter mapping `SelfConstComparisonCandidate` entries (`direct` and
 * `local_var_hop`) to the unchanged provisional G7 `G3CandidateReferenceValidator`
 * JSON payload without modifying G7 or its schema.
 *
 * - Keeps byte offsets (separately for assignment and comparison sides in `local_var_hop`)
 *   and original candidate objects strictly on the adapter side.
 * - For `local_var_hop`, verifies that both assignment and comparison positions belong to
 *   the same source file, target SnapshotId, and enclosing `method:` node, and sends all
 *   lines from assignment line through comparison line verbatim as a single G7 quote.
 * - G7 checks only position, quote, node containment, and version binding; it does not
 *   guarantee variable correspondence, semantic validity, or tentative-value meaning.
 */
final class SelfConstCandidateG7Adapter
{
    /**
     * Convert extracted candidates to a provisional G7 payload paired with an
     * index-aligned map back to each original candidate.
     *
     * @param  list<SelfConstComparisonCandidate>  $candidates
     * @param  array<string, string>  $rawSourcesByPath
     * @return array{
     *     raw_json: string,
     *     request_binding: string,
     *     candidate_map: list<array{
     *         index: int,
     *         source_candidate: SelfConstComparisonCandidate,
     *         match_kind: string,
     *         assignment_byte_position: ?array{
     *             start_line: int,
     *             end_line: int,
     *             start_offset: int,
     *             end_offset: int,
     *         },
     *         comparison_byte_position: array{
     *             start_line: int,
     *             end_line: int,
     *             start_offset: int,
     *             end_offset: int,
     *         },
     *         g7_file: string,
     *         g7_start_line: int,
     *         g7_end_line: int,
     *         g7_quote: string,
     *         g7_node_ids: list<string>,
     *         g7_description: string,
     *     }>,
     * }
     */
    public function adapt(
        array $candidates,
        array $rawSourcesByPath,
        TrustedVerificationContext $context,
    ): array {
        $contextSnapshot = $context->snapshot();
        $manifestSha256ByPath = self::indexManifestSha256ByPath($context);
        $g7Candidates = [];
        $candidateMap = [];

        foreach ($candidates as $index => $candidate) {
            $this->assertSnapshotMatches($candidate, $contextSnapshot);

            if (! array_key_exists($candidate->file, $rawSourcesByPath)) {
                throw new InvalidArgumentException("Raw source for '{$candidate->file}' was not provided.");
            }

            if (! array_key_exists($candidate->file, $context->sourceLinesByPath)) {
                throw new InvalidArgumentException("Trusted context does not contain source lines for '{$candidate->file}'.");
            }

            if (! array_key_exists($candidate->file, $manifestSha256ByPath)) {
                throw new InvalidArgumentException("Trusted manifest does not contain an entry for '{$candidate->file}'.");
            }

            $rawSource = $rawSourcesByPath[$candidate->file];
            $rawSourceSha256 = hash('sha256', $rawSource);
            if (! hash_equals($candidate->contentSha256, $rawSourceSha256)) {
                throw new InvalidArgumentException("Source SHA-256 mismatch for '{$candidate->file}'.");
            }

            if (! hash_equals($manifestSha256ByPath[$candidate->file], $rawSourceSha256)) {
                throw new InvalidArgumentException("Raw source SHA-256 does not match trusted manifest for '{$candidate->file}'.");
            }

            $contextLines = $context->sourceLinesByPath[$candidate->file];
            $rawLines = self::splitLines($rawSource);
            if ($rawLines !== $contextLines) {
                throw new InvalidArgumentException("Provided raw source lines do not match trusted context lines for '{$candidate->file}'.");
            }

            $lineCount = count($contextLines);
            if ($candidate->startLine < 1 || $candidate->endLine < $candidate->startLine || $candidate->endLine > $lineCount) {
                throw new InvalidArgumentException("Candidate line range {$candidate->startLine}..{$candidate->endLine} is out of bounds for '{$candidate->file}'.");
            }

            $assignmentBytePosition = null;
            if ($candidate->matchKind === 'local_var_hop') {
                $assignStartLine = $candidate->assignmentStartLine;
                $assignEndLine = $candidate->assignmentEndLine;
                $assignStartOffset = $candidate->assignmentStartOffset;
                $assignEndOffset = $candidate->assignmentEndOffset;
                $viaVariable = $candidate->viaVariable;

                if (
                    $assignStartLine === null
                    || $assignEndLine === null
                    || $assignStartOffset === null
                    || $assignEndOffset === null
                    || $viaVariable === null
                ) {
                    throw new InvalidArgumentException("Variable-hop candidate in '{$candidate->file}' is missing assignment metadata.");
                }

                if ($assignStartLine < 1 || $assignEndLine < $assignStartLine || $assignEndLine > $lineCount) {
                    throw new InvalidArgumentException("Assignment line range {$assignStartLine}..{$assignEndLine} is out of bounds for '{$candidate->file}'.");
                }

                if ($assignEndLine > $candidate->startLine) {
                    throw new InvalidArgumentException("Assignment lines {$assignStartLine}..{$assignEndLine} must precede or share comparison start line {$candidate->startLine} in '{$candidate->file}'.");
                }

                $this->assertLocalVarHopByteOffsetsMatchSource(
                    $candidate,
                    $rawSource,
                    $viaVariable,
                    $assignStartOffset,
                    $assignEndOffset,
                    $assignStartLine,
                    $assignEndLine,
                );

                $g7StartLine = $assignStartLine;
                $g7EndLine = $candidate->endLine;
                $assignmentBytePosition = [
                    'start_line' => $assignStartLine,
                    'end_line' => $assignEndLine,
                    'start_offset' => $assignStartOffset,
                    'end_offset' => $assignEndOffset,
                ];
                $description = sprintf(
                    '定数 %s を変数 %s に代入後、比較演算子 %s の%s辺で使用している候補範囲（代入行 %d..%d バイト %d..%d、比較行 %d..%d バイト %d..%d）。位置・引用・版の照合対象であり、変数の対応や仕様確定は未保証。',
                    'self::'.$candidate->constantName,
                    $viaVariable,
                    $candidate->operator,
                    $candidate->side === 'left' ? '左' : '右',
                    $assignStartLine,
                    $assignEndLine,
                    $assignStartOffset,
                    $assignEndOffset,
                    $candidate->startLine,
                    $candidate->endLine,
                    $candidate->startOffset,
                    $candidate->endOffset,
                );
            } else {
                $this->assertByteOffsetsMatchSource($candidate, $rawSource);
                $g7StartLine = $candidate->startLine;
                $g7EndLine = $candidate->endLine;
                $description = sprintf(
                    '定数 %s を比較演算子 %s の%s辺で直接使用している（バイト位置 %d..%d）。',
                    'self::'.$candidate->constantName,
                    $candidate->operator,
                    $candidate->side === 'left' ? '左' : '右',
                    $candidate->startOffset,
                    $candidate->endOffset,
                );
            }

            $nodeIds = $this->resolveContainingNodeIds($candidate, $context, $g7StartLine, $g7EndLine);
            $quote = implode("\n", array_slice($contextLines, $g7StartLine - 1, $g7EndLine - $g7StartLine + 1));

            $g7Candidates[] = [
                'description' => $description,
                'evidence' => [
                    'file' => $candidate->file,
                    'start_line' => $g7StartLine,
                    'end_line' => $g7EndLine,
                    'quote' => $quote,
                ],
                'node_ids' => $nodeIds,
                'kari_codes' => [],
            ];

            $candidateMap[] = [
                'index' => $index,
                'source_candidate' => $candidate,
                'match_kind' => $candidate->matchKind,
                'assignment_byte_position' => $assignmentBytePosition,
                'comparison_byte_position' => [
                    'start_line' => $candidate->startLine,
                    'end_line' => $candidate->endLine,
                    'start_offset' => $candidate->startOffset,
                    'end_offset' => $candidate->endOffset,
                ],
                'g7_file' => $candidate->file,
                'g7_start_line' => $g7StartLine,
                'g7_end_line' => $g7EndLine,
                'g7_quote' => $quote,
                'g7_node_ids' => $nodeIds,
                'g7_description' => $description,
            ];
        }

        $rawJson = json_encode(
            ['candidates' => $g7Candidates],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );

        return [
            'raw_json' => $rawJson,
            'request_binding' => $context->contextBinding,
            'candidate_map' => $candidateMap,
        ];
    }

    /**
     * Adapt extracted candidates and immediately verify them through the unchanged
     * `G3CandidateReferenceValidator` using the app-owned context binding.
     *
     * @param  list<SelfConstComparisonCandidate>  $candidates
     * @param  array<string, string>  $rawSourcesByPath
     * @return array{
     *     result: G3CandidateVerificationResult,
     *     raw_json: string,
     *     request_binding: string,
     *     candidate_map: list<array{
     *         index: int,
     *         source_candidate: SelfConstComparisonCandidate,
     *         match_kind: string,
     *         assignment_byte_position: ?array{
     *             start_line: int,
     *             end_line: int,
     *             start_offset: int,
     *             end_offset: int,
     *         },
     *         comparison_byte_position: array{
     *             start_line: int,
     *             end_line: int,
     *             start_offset: int,
     *             end_offset: int,
     *         },
     *         g7_file: string,
     *         g7_start_line: int,
     *         g7_end_line: int,
     *         g7_quote: string,
     *         g7_node_ids: list<string>,
     *         g7_description: string,
     *     }>,
     * }
     */
    public function verify(
        array $candidates,
        array $rawSourcesByPath,
        TrustedVerificationContext $context,
        ?G3CandidateReferenceValidator $validator = null,
    ): array {
        $adapted = $this->adapt($candidates, $rawSourcesByPath, $context);
        $validator ??= new G3CandidateReferenceValidator;

        $result = $validator->validate(
            $adapted['raw_json'],
            $context,
            $adapted['request_binding'],
        );

        return [
            'result' => $result,
            'raw_json' => $adapted['raw_json'],
            'request_binding' => $adapted['request_binding'],
            'candidate_map' => $adapted['candidate_map'],
        ];
    }

    private function assertSnapshotMatches(
        SelfConstComparisonCandidate $candidate,
        SnapshotId $contextSnapshot,
    ): void {
        if ($candidate->snapshot === null) {
            throw new InvalidArgumentException("Candidate in '{$candidate->file}' is missing SnapshotId and cannot be bound to the trusted context.");
        }

        if (! $candidate->snapshot->equals($contextSnapshot)) {
            throw new InvalidArgumentException("Candidate snapshot does not match trusted context snapshot for '{$candidate->file}'.");
        }
    }

    private function assertByteOffsetsMatchSource(
        SelfConstComparisonCandidate $candidate,
        string $rawSource,
    ): void {
        $sourceLength = strlen($rawSource);
        if ($candidate->endOffset > $sourceLength) {
            throw new InvalidArgumentException("Candidate byte range {$candidate->startOffset}..{$candidate->endOffset} exceeds source length for '{$candidate->file}'.");
        }

        $slice = substr($rawSource, $candidate->startOffset, $candidate->endOffset - $candidate->startOffset);
        $pattern = '/\Aself::'.preg_quote($candidate->constantName, '/').'\z/i';
        if (preg_match($pattern, $slice) !== 1) {
            throw new InvalidArgumentException("Candidate byte slice does not match 'self::{$candidate->constantName}' in '{$candidate->file}'.");
        }

        [$rangeStart, $rangeEnd] = self::lineByteSpan($rawSource, $candidate->startLine, $candidate->endLine);
        if ($candidate->startOffset < $rangeStart || $candidate->endOffset > $rangeEnd) {
            throw new InvalidArgumentException("Candidate byte range {$candidate->startOffset}..{$candidate->endOffset} does not fall within lines {$candidate->startLine}..{$candidate->endLine} of '{$candidate->file}'.");
        }
    }

    private function assertLocalVarHopByteOffsetsMatchSource(
        SelfConstComparisonCandidate $candidate,
        string $rawSource,
        string $viaVariable,
        int $assignStartOffset,
        int $assignEndOffset,
        int $assignStartLine,
        int $assignEndLine,
    ): void {
        $sourceLength = strlen($rawSource);
        if ($assignEndOffset > $sourceLength) {
            throw new InvalidArgumentException("Assignment byte range {$assignStartOffset}..{$assignEndOffset} exceeds source length for '{$candidate->file}'.");
        }

        if ($candidate->endOffset > $sourceLength) {
            throw new InvalidArgumentException("Comparison byte range {$candidate->startOffset}..{$candidate->endOffset} exceeds source length for '{$candidate->file}'.");
        }

        if ($assignEndOffset > $candidate->startOffset) {
            throw new InvalidArgumentException("Assignment byte range {$assignStartOffset}..{$assignEndOffset} must precede comparison byte range {$candidate->startOffset}..{$candidate->endOffset} in '{$candidate->file}'.");
        }

        $assignSlice = substr($rawSource, $assignStartOffset, $assignEndOffset - $assignStartOffset);
        $constPattern = '/\Aself::'.preg_quote($candidate->constantName, '/').'\z/i';
        if (preg_match($constPattern, $assignSlice) !== 1) {
            throw new InvalidArgumentException("Assignment byte slice does not match 'self::{$candidate->constantName}' in '{$candidate->file}'.");
        }

        [$assignLineStart, $assignLineEnd] = self::lineByteSpan($rawSource, $assignStartLine, $assignEndLine);
        if ($assignStartOffset < $assignLineStart || $assignEndOffset > $assignLineEnd) {
            throw new InvalidArgumentException("Assignment byte range {$assignStartOffset}..{$assignEndOffset} does not fall within lines {$assignStartLine}..{$assignEndLine} of '{$candidate->file}'.");
        }

        $comparisonSlice = substr($rawSource, $candidate->startOffset, $candidate->endOffset - $candidate->startOffset);
        if ($comparisonSlice !== $viaVariable) {
            throw new InvalidArgumentException("Comparison byte slice does not match '{$viaVariable}' in '{$candidate->file}'.");
        }

        [$compLineStart, $compLineEnd] = self::lineByteSpan($rawSource, $candidate->startLine, $candidate->endLine);
        if ($candidate->startOffset < $compLineStart || $candidate->endOffset > $compLineEnd) {
            throw new InvalidArgumentException("Comparison byte range {$candidate->startOffset}..{$candidate->endOffset} does not fall within lines {$candidate->startLine}..{$candidate->endLine} of '{$candidate->file}'.");
        }
    }

    /**
     * @return list<string>
     */
    private function resolveContainingNodeIds(
        SelfConstComparisonCandidate $candidate,
        TrustedVerificationContext $context,
        int $evidenceStartLine,
        int $evidenceEndLine,
    ): array {
        $nodeId = $candidate->enclosingScope;
        if ($nodeId === null) {
            throw new InvalidArgumentException("Candidate in '{$candidate->file}' has no enclosing scope node id.");
        }

        if ($candidate->matchKind === 'local_var_hop' && ! str_starts_with($nodeId, 'method:')) {
            throw new InvalidArgumentException("Variable-hop candidate in '{$candidate->file}' must belong to a method scope, got '{$nodeId}'.");
        }

        $node = $context->nodesById['n:'.$nodeId] ?? null;
        if ($node === null) {
            throw new InvalidArgumentException("Enclosing scope node '{$nodeId}' does not exist in trusted GraphResult.");
        }

        $source = $node->source;
        if (
            $source === null
            || $source->path !== $candidate->file
            || $source->startLine > $evidenceStartLine
            || $source->endLine < $evidenceEndLine
            || ($source->contentSha256 !== null && ! hash_equals($source->contentSha256, $candidate->contentSha256))
        ) {
            throw new InvalidArgumentException("Enclosing scope node '{$nodeId}' does not contain {$candidate->file}:{$evidenceStartLine}-{$evidenceEndLine}.");
        }

        return [$nodeId];
    }

    /**
     * Index raw-byte SHA-256 digests from the trusted manifest keyed by logical file path.
     *
     * @return array<string, string>
     */
    private static function indexManifestSha256ByPath(TrustedVerificationContext $context): array
    {
        $byPath = [];
        foreach ($context->manifest->files as $entry) {
            if (array_key_exists($entry->logicalPath, $byPath)) {
                throw new InvalidArgumentException("Trusted manifest contains duplicate entries for '{$entry->logicalPath}'.");
            }

            $byPath[$entry->logicalPath] = $entry->contentSha256;
        }

        return $byPath;
    }

    /**
     * Split raw source bytes into logical lines matching existing G7 fixture rules.
     *
     * @return list<string>
     */
    private static function splitLines(string $rawBytes): array
    {
        $text = str_starts_with($rawBytes, "\xEF\xBB\xBF") ? substr($rawBytes, 3) : $rawBytes;
        $lines = preg_split("/\r\n|\n|\r/", $text);
        if ($lines === false) {
            throw new InvalidArgumentException('Failed to split source bytes into lines.');
        }

        if ($lines !== [] && end($lines) === '') {
            array_pop($lines);
        }

        return $lines;
    }

    /**
     * Compute `[inclusiveStartByte, exclusiveEndByte]` spanning 1-based lines `$startLine..$endLine`.
     *
     * @return array{0: int, 1: int}
     */
    private static function lineByteSpan(string $rawSource, int $startLine, int $endLine): array
    {
        $lineStarts = [1 => 0];
        $lineEnds = [];
        $lineNumber = 1;

        if (preg_match_all('/\r\n|\n|\r/', $rawSource, $matches, PREG_OFFSET_CAPTURE) !== false) {
            foreach ($matches[0] as $match) {
                $eolText = $match[0];
                $eolOffset = $match[1];
                $lineEnds[$lineNumber] = $eolOffset;
                $lineNumber++;
                $lineStarts[$lineNumber] = $eolOffset + strlen($eolText);
            }
        }

        $lineEnds[$lineNumber] = strlen($rawSource);

        return [
            $lineStarts[$startLine] ?? 0,
            $lineEnds[$endLine] ?? strlen($rawSource),
        ];
    }
}
