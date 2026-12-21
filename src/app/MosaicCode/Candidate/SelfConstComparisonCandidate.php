<?php

declare(strict_types=1);

namespace App\MosaicCode\Candidate;

use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\SnapshotId;
use InvalidArgumentException;

/**
 * Review candidate for a direct `self::CONSTANT` operand in a PHP comparison expression.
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
     * @param  int  $startOffset  Zero-based inclusive byte offset of `self::CONSTANT`.
     * @param  int  $endOffset  Zero-based exclusive byte offset of `self::CONSTANT`.
     * @param  int  $startLine  One-based inclusive start line number.
     * @param  int  $endLine  One-based inclusive end line number.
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
    }

    /**
     * @return array{
     *     file: string,
     *     start_offset: int,
     *     end_offset: int,
     *     start_line: int,
     *     end_line: int,
     *     constant_name: string,
     *     operator: string,
     *     side: string,
     *     enclosing_scope: ?string,
     *     target_version: ?string,
     *     content_sha256: string,
     *     status: 'review_candidate',
     *     is_candidate_only: true,
     *     confirmed_kari: false,
     * }
     */
    public function toArray(): array
    {
        return [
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
    }
}
