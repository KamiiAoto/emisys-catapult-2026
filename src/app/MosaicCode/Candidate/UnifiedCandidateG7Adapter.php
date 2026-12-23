<?php

declare(strict_types=1);

namespace App\MosaicCode\Candidate;

use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Verification\G3CandidateReferenceValidator;
use App\MosaicCode\Verification\G3CandidateVerificationResult;
use App\MosaicCode\Verification\TrustedVerificationContext;
use InvalidArgumentException;

/**
 * Adapter mapping unified `ComparisonCandidate` entries (`direct`, `local_var_hop`,
 * `config_hop`, `literal_direct`) to the unchanged provisional G7 `G3CandidateReferenceValidator`.
 *
 * - Keeps G7 schemas and validators strictly untouched.
 * - Verifies exact byte slices, source SHA-256, line bounds, snapshot binding, and node containment.
 * - For 1-hop variable/config assignments, validates both the intermediate assignment span and
 *   comparison operand span inside the same method, sending the full multiline quote to G7.
 * - For cross-file config origins, G7 verifies the PHP comparison/assignment span while the
 *   origin config file metadata is preserved alongside without falsely claiming G7 proved config semantics.
 */
final class UnifiedCandidateG7Adapter
{
    /**
     * @param  list<ComparisonCandidate>  $candidates
     * @param  array<string, string>  $rawSourcesByPath
     * @return array{
     *     raw_json: string,
     *     request_binding: string,
     *     candidate_map: list<array{
     *         index: int,
     *         source_candidate: ComparisonCandidate,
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
            $rawSha = hash('sha256', $rawSource);
            if (! hash_equals($candidate->contentSha256, $rawSha)) {
                throw new InvalidArgumentException("Source SHA-256 mismatch for '{$candidate->file}'.");
            }
            if (! hash_equals($manifestSha256ByPath[$candidate->file], $rawSha)) {
                throw new InvalidArgumentException("Raw source SHA-256 does not match trusted manifest for '{$candidate->file}'.");
            }

            $contextLines = $context->sourceLinesByPath[$candidate->file];
            if (self::splitLines($rawSource) !== $contextLines) {
                throw new InvalidArgumentException("Provided raw source lines do not match trusted context lines for '{$candidate->file}'.");
            }

            $lineCount = count($contextLines);
            if ($candidate->startLine < 1 || $candidate->endLine < $candidate->startLine || $candidate->endLine > $lineCount) {
                throw new InvalidArgumentException("Candidate line range {$candidate->startLine}..{$candidate->endLine} is out of bounds for '{$candidate->file}'.");
            }

            $this->assertSpanWithinLines($rawSource, $candidate->startOffset, $candidate->endOffset, $candidate->startLine, $candidate->endLine, $candidate->file, 'comparison');

            $g7StartLine = $candidate->startLine;
            $g7EndLine = $candidate->endLine;

            if ($candidate->viaVariable !== null && $candidate->viaLocation !== null) {
                $viaLoc = $candidate->viaLocation;
                if ($viaLoc['file'] !== $candidate->file) {
                    throw new InvalidArgumentException("Via assignment must be in the same file '{$candidate->file}'.");
                }
                if ($viaLoc['start_line'] < 1 || $viaLoc['end_line'] < $viaLoc['start_line'] || $viaLoc['end_line'] > $candidate->startLine) {
                    throw new InvalidArgumentException("Via assignment lines must precede or share comparison start line in '{$candidate->file}'.");
                }
                if ($viaLoc['end_offset'] > $candidate->startOffset) {
                    throw new InvalidArgumentException("Via assignment byte range must precede comparison byte range in '{$candidate->file}'.");
                }
                $this->assertSpanWithinLines($rawSource, $viaLoc['start_offset'], $viaLoc['end_offset'], $viaLoc['start_line'], $viaLoc['end_line'], $candidate->file, 'via assignment');

                $useSlice = substr($rawSource, $candidate->startOffset, $candidate->endOffset - $candidate->startOffset);
                if ($useSlice !== $candidate->viaVariable) {
                    throw new InvalidArgumentException("Comparison byte slice does not match '{$candidate->viaVariable}' in '{$candidate->file}'.");
                }

                $g7StartLine = $viaLoc['start_line'];
                $g7EndLine = $candidate->endLine;
            } elseif ($candidate->matchKind === 'direct') {
                $slice = substr($rawSource, $candidate->startOffset, $candidate->endOffset - $candidate->startOffset);
                if ($candidate->constantName === null || preg_match('/\Aself::'.preg_quote($candidate->constantName, '/').'\z/i', $slice) !== 1) {
                    throw new InvalidArgumentException("Direct candidate byte slice does not match '{$candidate->originSymbol}' in '{$candidate->file}'.");
                }
            }

            $nodeIds = $this->resolveContainingNodeIds($candidate, $context, $g7StartLine, $g7EndLine);
            $quote = implode("\n", array_slice($contextLines, $g7StartLine - 1, $g7EndLine - $g7StartLine + 1));

            $description = sprintf(
                '[%s] 由来 %s（状態: %s）を比較演算子 %s の%s辺で使用する確認候補（位置 %d..%d）。位置・引用・版の参照検証のみであり、仕様の確定や根拠の妥当性は未保証。',
                $candidate->matchKind,
                $candidate->originSymbol,
                $candidate->originStatus,
                $candidate->operator,
                $candidate->side === 'left' ? '左' : '右',
                $candidate->startOffset,
                $candidate->endOffset,
            );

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
     * @param  list<ComparisonCandidate>  $candidates
     * @param  array<string, string>  $rawSourcesByPath
     * @return array{
     *     result: G3CandidateVerificationResult,
     *     raw_json: string,
     *     request_binding: string,
     *     candidate_map: list<array{
     *         index: int,
     *         source_candidate: ComparisonCandidate,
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

    private function assertSnapshotMatches(ComparisonCandidate $candidate, SnapshotId $contextSnapshot): void
    {
        if ($candidate->snapshot === null) {
            throw new InvalidArgumentException("Candidate in '{$candidate->file}' is missing SnapshotId.");
        }
        if (! $candidate->snapshot->equals($contextSnapshot)) {
            throw new InvalidArgumentException("Candidate snapshot does not match trusted context snapshot for '{$candidate->file}'.");
        }
    }

    private function assertSpanWithinLines(
        string $rawSource,
        int $startOffset,
        int $endOffset,
        int $startLine,
        int $endLine,
        string $file,
        string $label,
    ): void {
        if ($endOffset > strlen($rawSource)) {
            throw new InvalidArgumentException("Candidate {$label} byte range {$startOffset}..{$endOffset} exceeds source length for '{$file}'.");
        }

        [$rangeStart, $rangeEnd] = self::lineByteSpan($rawSource, $startLine, $endLine);
        if ($startOffset < $rangeStart || $endOffset > $rangeEnd) {
            throw new InvalidArgumentException("Candidate {$label} byte range {$startOffset}..{$endOffset} does not fall within lines {$startLine}..{$endLine} of '{$file}'.");
        }
    }

    /**
     * @return list<string>
     */
    private function resolveContainingNodeIds(
        ComparisonCandidate $candidate,
        TrustedVerificationContext $context,
        int $evidenceStartLine,
        int $evidenceEndLine,
    ): array {
        $nodeId = $candidate->enclosingScope;
        if ($nodeId === null) {
            throw new InvalidArgumentException("Candidate in '{$candidate->file}' has no enclosing scope node id.");
        }
        if ($candidate->viaVariable !== null && ! str_starts_with($nodeId, 'method:')) {
            throw new InvalidArgumentException("Variable/config hop candidate in '{$candidate->file}' must belong to a method scope, got '{$nodeId}'.");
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
