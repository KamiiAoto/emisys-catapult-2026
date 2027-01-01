<?php

declare(strict_types=1);

namespace App\MosaicCode\Candidate;

use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\SnapshotId;
use InvalidArgumentException;

/**
 * Review candidate for a `self::CONSTANT` comparison in PHP code:
 * - `direct`: direct `self::CONSTANT` operand in a comparison expression.
 * - `local_var_hop`: `$var = self::CONSTANT;` immediately followed by `return ... <op> $var;`
 *   (or `$var <op> ...`) in the same ClassMethod statement list.
 *
 * Always represents a developer-review candidate, never a confirmed KARI / tentative value.
 */
final readonly class SelfConstComparisonCandidate
{
    public string $file;

    public string $constantName;

    public string $operator;

    public string $side;

    public string $contentSha256;

    public bool $isCandidateOnly;

    public bool $confirmedKari;

    /**
     * @param  int  $startOffset  Zero-based inclusive byte offset of the comparison operand (`self::CONSTANT` for direct, `$var` for local_var_hop).
     * @param  int  $endOffset  Zero-based exclusive byte offset of the comparison operand.
     * @param  int  $startLine  One-based inclusive start line number of the comparison operand.
     * @param  int  $endLine  One-based inclusive end line number of the comparison operand.
     * @param  string  $matchKind  Either `'direct'` or `'local_var_hop'`.
     */
    public function __construct(
        string $file,
        public int $startOffset,
        public int $endOffset,
        public int $startLine,
        public int $endLine,
        string $constantName,
        string $operator,
        string $side,
        public ?string $enclosingScope,
        public ?SnapshotId $snapshot,
        string $contentSha256,
        public string $matchKind = 'direct',
        public ?string $viaVariable = null,
        public ?int $assignmentStartOffset = null,
        public ?int $assignmentEndOffset = null,
        public ?int $assignmentStartLine = null,
        public ?int $assignmentEndLine = null,
    ) {
        $this->file = GraphInput::relativePath($file, 'file');

        if ($startOffset < 0 || $endOffset <= $startOffset) {
            throw new InvalidArgumentException('Offsets must satisfy 0 <= startOffset < endOffset.');
        }

        if ($startLine < 1 || $endLine < $startLine) {
            throw new InvalidArgumentException('Lines must satisfy 1 <= startLine <= endLine.');
        }

        $this->constantName = GraphInput::nonBlankString($constantName, 'constantName');
        $this->operator = GraphInput::nonBlankString($operator, 'operator');

        if ($side !== 'left' && $side !== 'right') {
            throw new InvalidArgumentException("side must be 'left' or 'right'.");
        }

        $this->side = $side;
        $this->contentSha256 = GraphInput::sha256Hex($contentSha256, 'contentSha256');
        $this->isCandidateOnly = true;
        $this->confirmedKari = false;

        if ($matchKind !== 'direct' && $matchKind !== 'local_var_hop') {
            throw new InvalidArgumentException("matchKind must be 'direct' or 'local_var_hop'.");
        }

        if ($matchKind === 'direct') {
            if (
                $viaVariable !== null
                || $assignmentStartOffset !== null
                || $assignmentEndOffset !== null
                || $assignmentStartLine !== null
                || $assignmentEndLine !== null
            ) {
                throw new InvalidArgumentException('Direct candidates must not define variable-hop metadata.');
            }
        } else {
            if ($viaVariable === null || ! str_starts_with($viaVariable, '$') || strlen($viaVariable) < 2) {
                throw new InvalidArgumentException("Variable-hop candidates require viaVariable starting with '$'.");
            }

            if (
                $assignmentStartOffset === null
                || $assignmentEndOffset === null
                || $assignmentStartLine === null
                || $assignmentEndLine === null
            ) {
                throw new InvalidArgumentException('Variable-hop candidates require complete assignment position metadata.');
            }

            if ($assignmentStartOffset < 0 || $assignmentEndOffset <= $assignmentStartOffset) {
                throw new InvalidArgumentException('Assignment offsets must satisfy 0 <= startOffset < endOffset.');
            }

            if ($assignmentStartLine < 1 || $assignmentEndLine < $assignmentStartLine) {
                throw new InvalidArgumentException('Assignment lines must satisfy 1 <= startLine <= endLine.');
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $base = [
            'file' => $this->file,
            'start_offset' => $this->startOffset,
            'end_offset' => $this->endOffset,
            'start_line' => $this->startLine,
            'end_line' => $this->endLine,
            'constant_name' => $this->constantName,
            'operator' => $this->operator,
            'side' => $this->side,
            'enclosing_scope' => $this->enclosingScope,
            'target_version' => $this->snapshot?->revision,
            'content_sha256' => $this->contentSha256,
            'status' => 'review_candidate',
            'is_candidate_only' => true,
            'confirmed_kari' => false,
        ];

        if ($this->matchKind === 'local_var_hop') {
            $base['match_kind'] = 'local_var_hop';
            $base['via_variable'] = $this->viaVariable;
            $base['assignment'] = [
                'file' => $this->file,
                'start_offset' => $this->assignmentStartOffset,
                'end_offset' => $this->assignmentEndOffset,
                'start_line' => $this->assignmentStartLine,
                'end_line' => $this->assignmentEndLine,
            ];
            $base['comparison_use'] = [
                'file' => $this->file,
                'start_offset' => $this->startOffset,
                'end_offset' => $this->endOffset,
                'start_line' => $this->startLine,
                'end_line' => $this->endLine,
            ];
        }

        return $base;
    }
}
