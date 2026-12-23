<?php

declare(strict_types=1);

namespace App\MosaicCode\Candidate;

use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\SnapshotId;
use InvalidArgumentException;

/**
 * Unified, domain-agnostic review candidate representing value origins and comparison uses:
 * - `direct`: direct `self::CONSTANT` operand in a comparison expression
 * - `local_var_hop`: `$var = self::CONSTANT;` followed by a comparison using `$var`
 * - `config_hop`: `$this->prop['key']` or `config('file.key')` / `Config::get('file.key')` (inline or 1-hop var)
 * - `literal_direct`: direct numeric / time / date literal operand in a comparison expression
 *
 * Always represents a developer-review candidate with `evidence_status = 'insufficient'`
 * when derived purely from static code structure — never confirms tentative vs formal spec.
 */
final readonly class ComparisonCandidate
{
    public const VALID_MATCH_KINDS = [
        'direct',
        'local_var_hop',
        'config_hop',
        'literal_direct',
        'calc_direct',
        'calc_var_hop',
        'calc_config_hop',
        'calc_literal',
    ];

    public string $file;

    public string $operator;

    public string $side;

    public string $contentSha256;

    public bool $isCandidateOnly;

    public bool $confirmedKari;

    public string $evidenceStatus;

    /**
     * @param  array{file: string, start_line: int, end_line: int, start_offset: int, end_offset: int}|null  $originLocation
     * @param  array{file: string, start_line: int, end_line: int, start_offset: int, end_offset: int}|null  $viaLocation
     */
    public function __construct(
        string $file,
        public int $startOffset,
        public int $endOffset,
        public int $startLine,
        public int $endLine,
        public string $matchKind,
        public string $originKind,
        public string $originSymbol,
        public ?string $originValue,
        public string $originStatus,
        public ?array $originLocation,
        public ?string $originContentSha256,
        public ?string $viaVariable,
        public ?array $viaLocation,
        string $operator,
        string $side,
        public string $comparisonExpression,
        public ?string $enclosingScope,
        public ?SnapshotId $snapshot,
        string $contentSha256,
        public string $uncertaintyReason,
        public ?string $constantName = null,
    ) {
        $this->file = GraphInput::relativePath($file, 'file');
        $this->operator = GraphInput::nonBlankString($operator, 'operator');

        if (! in_array($matchKind, self::VALID_MATCH_KINDS, true)) {
            throw new InvalidArgumentException("Invalid matchKind '{$matchKind}'.");
        }

        if ($startOffset < 0 || $endOffset <= $startOffset) {
            throw new InvalidArgumentException('Offsets must satisfy 0 <= startOffset < endOffset.');
        }

        if ($startLine < 1 || $endLine < $startLine) {
            throw new InvalidArgumentException('Lines must satisfy 1 <= startLine <= endLine.');
        }

        if ($side !== 'left' && $side !== 'right') {
            throw new InvalidArgumentException("side must be 'left' or 'right'.");
        }

        $this->side = $side;
        $this->contentSha256 = GraphInput::sha256Hex($contentSha256, 'contentSha256');
        $this->isCandidateOnly = true;
        $this->confirmedKari = false;
        $this->evidenceStatus = 'insufficient';
    }

    /**
     * Build a unique deduplication key preserving exact operand span and origin kind.
     */
    public function occurrenceKey(): string
    {
        return sprintf(
            '%s:%d:%d:%s:%s:%s:%s',
            $this->file,
            $this->startOffset,
            $this->endOffset,
            $this->matchKind,
            $this->originSymbol,
            $this->operator,
            $this->side,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'file' => $this->file,
            'start_line' => $this->startLine,
            'end_line' => $this->endLine,
            'start_offset' => $this->startOffset,
            'end_offset' => $this->endOffset,
            'match_kind' => $this->matchKind,
            'origin' => [
                'kind' => $this->originKind,
                'symbol' => $this->originSymbol,
                'value' => $this->originValue,
                'status' => $this->originStatus,
                'location' => $this->originLocation,
                'content_sha256' => $this->originContentSha256,
            ],
            'via' => $this->viaVariable !== null ? [
                'variable' => $this->viaVariable,
                'location' => $this->viaLocation,
            ] : null,
            'comparison' => [
                'operator' => $this->operator,
                'side' => $this->side,
                'expression' => $this->comparisonExpression,
            ],
            'enclosing_scope' => $this->enclosingScope,
            'target_version' => $this->snapshot?->revision,
            'content_sha256' => $this->contentSha256,
            'constant_name' => $this->constantName,
            'status' => 'review_candidate',
            'evidence_status' => $this->evidenceStatus,
            'uncertainty_reason' => $this->uncertaintyReason,
            'is_candidate_only' => true,
            'confirmed_kari' => false,
        ];
    }
}
