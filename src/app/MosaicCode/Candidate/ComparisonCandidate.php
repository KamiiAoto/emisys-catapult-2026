<?php

declare(strict_types=1);

namespace App\MosaicCode\Candidate;

use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\SnapshotId;
use InvalidArgumentException;
use PhpParser\Error as PhpParserError;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BinaryOp\Mul;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\UnaryPlus;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Case_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Else_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Switch_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;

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
        public ?string $originExpressionFingerprint = null,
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
        if ($originExpressionFingerprint !== null
            && preg_match('/\Aorigin_expression_v(?:1|2):[a-f0-9]{64}\z/D', $originExpressionFingerprint) !== 1) {
            throw new InvalidArgumentException('Invalid originExpressionFingerprint.');
        }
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

    public function literalComparisonShape(): ?string
    {
        return self::storedLiteralComparisonShape(
            $this->comparisonExpression,
            $this->originKind,
            $this->originValue,
            $this->operator,
            $this->side,
        );
    }

    public static function classConstantExpressionFingerprint(Expr $expression): string
    {
        $canonical = self::canonicalNumericOriginExpression($expression);
        if ($canonical !== null) {
            return 'origin_expression_v1:'.hash(
                'sha256',
                json_encode($canonical, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            );
        }

        return 'origin_expression_v2:'.hash(
            'sha256',
            json_encode(self::canonicalExpressionValue($expression, -1, []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        );
    }

    /** @return array<string, string|null> */
    public static function classConstantExpressionFingerprintsByLocation(string $source): array
    {
        try {
            $ast = (new ParserFactory)->createForNewestSupportedVersion()->parse($source);
        } catch (PhpParserError) {
            return [];
        }
        if ($ast === null) {
            return [];
        }

        $visitor = new class extends NodeVisitorAbstract
        {
            private string $namespace = '';

            /** @var list<?string> */
            private array $typeStack = [];

            /** @var array<string, list<array{location: string, fingerprint: ?string}>> */
            private array $byDeclaration = [];

            /** @var array<string, string|null> */
            public array $fingerprintsByLocation = [];

            public function enterNode(Node $node): ?int
            {
                if ($node instanceof Namespace_) {
                    $this->namespace = $node->name?->toString() ?? '';

                    return null;
                }

                if ($node instanceof Class_ || $node instanceof Interface_ || $node instanceof Trait_ || $node instanceof Enum_) {
                    $shortName = $node->name?->toString();
                    $this->typeStack[] = $shortName === null
                        ? null
                        : ($this->namespace !== '' ? $this->namespace.'\\'.$shortName : $shortName);

                    return null;
                }

                if ($node instanceof ClassConst && $this->typeStack !== []) {
                    $classFqn = $this->typeStack[count($this->typeStack) - 1];
                    if ($classFqn !== null) {
                        foreach ($node->consts as $constant) {
                            $start = $constant->getStartFilePos();
                            $end = $constant->getEndFilePos();
                            if ($start < 0 || $end < $start) {
                                continue;
                            }

                            $declarationKey = $classFqn.'::'.$constant->name->toString();
                            $this->byDeclaration[$declarationKey][] = [
                                'location' => $start.':'.($end + 1),
                                'fingerprint' => ComparisonCandidate::classConstantExpressionFingerprint($constant->value),
                            ];
                        }
                    }
                }

                return null;
            }

            public function leaveNode(Node $node): ?int
            {
                if ($node instanceof Namespace_) {
                    $this->namespace = '';
                } elseif ($node instanceof Class_ || $node instanceof Interface_ || $node instanceof Trait_ || $node instanceof Enum_) {
                    array_pop($this->typeStack);
                }

                return null;
            }

            public function finish(): void
            {
                foreach ($this->byDeclaration as $declarations) {
                    $fingerprint = count($declarations) === 1 ? $declarations[0]['fingerprint'] : null;
                    foreach ($declarations as $declaration) {
                        $this->fingerprintsByLocation[$declaration['location']] = $fingerprint;
                    }
                }
            }
        };

        $traverser = new NodeTraverser;
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);
        $visitor->finish();

        return $visitor->fingerprintsByLocation;
    }

    /** @return array<string, mixed>|null */
    private static function canonicalNumericOriginExpression(Expr $expression): ?array
    {
        if ($expression instanceof Int_) {
            return ['kind' => 'int', 'value' => (string) $expression->value];
        }

        if ($expression instanceof Float_) {
            if (! is_finite($expression->value)) {
                return null;
            }

            return [
                'kind' => 'float',
                'value' => json_encode($expression->value, JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
            ];
        }

        if ($expression instanceof UnaryMinus || $expression instanceof UnaryPlus) {
            if (! $expression->expr instanceof Int_ && ! $expression->expr instanceof Float_) {
                return null;
            }

            $operand = self::canonicalNumericOriginExpression($expression->expr);

            return $operand !== null ? ['node' => $expression->getType(), 'operand' => $operand] : null;
        }

        if ($expression instanceof Mul) {
            $left = self::canonicalNumericOriginExpression($expression->left);
            $right = self::canonicalNumericOriginExpression($expression->right);
            if ($left === null || $right === null) {
                return null;
            }

            return ['node' => $expression->getType(), 'left' => $left, 'right' => $right];
        }

        return null;
    }

    /**
     * @param  list<ComparisonCandidate>  $candidates
     * @return array<int, string|null>
     */
    public static function literalControlFlowFingerprints(string $source, array $candidates): array
    {
        $fingerprints = [];
        $literalCandidates = [];
        foreach ($candidates as $index => $candidate) {
            if ($candidate->matchKind === 'literal_direct') {
                $fingerprints[$index] = null;
                $literalCandidates[$index] = $candidate;
            }
        }
        if ($literalCandidates === []) {
            return $fingerprints;
        }

        try {
            $statements = (new ParserFactory)->createForNewestSupportedVersion()->parse($source);
        } catch (PhpParserError) {
            return $fingerprints;
        }
        if ($statements === null) {
            return $fingerprints;
        }

        $parents = [];
        $recordParents = static function (
            mixed $value,
            ?Node $parent = null,
            ?string $field = null,
            int|string|null $key = null,
        ) use (&$recordParents, &$parents): void {
            if ($value instanceof Node) {
                $parents[spl_object_id($value)] = ['parent' => $parent, 'field' => $field, 'key' => $key];
                foreach ($value->getSubNodeNames() as $name) {
                    $recordParents($value->$name, $value, $name);
                }

                return;
            }
            if (is_array($value)) {
                foreach ($value as $itemKey => $item) {
                    $recordParents($item, $parent, $field, $itemKey);
                }
            }
        };
        $recordParents($statements);

        $finder = new NodeFinder;
        $comparisons = $finder->findInstanceOf($statements, BinaryOp::class);
        foreach ($literalCandidates as $index => $candidate) {
            if ($candidate->literalComparisonShape() === null) {
                continue;
            }

            $matchingComparisons = [];
            foreach ($comparisons as $comparison) {
                if ($comparison->getOperatorSigil() !== $candidate->operator) {
                    continue;
                }
                $literal = $candidate->side === 'left' ? $comparison->left : $comparison->right;
                if ($literal->getStartFilePos() !== $candidate->startOffset
                    || $literal->getEndFilePos() + 1 !== $candidate->endOffset) {
                    continue;
                }
                $descriptor = self::literalDescriptor($literal, $candidate->originKind, (string) $candidate->originValue);
                if ($descriptor !== null) {
                    $matchingComparisons[] = ['comparison' => $comparison, 'literal' => $literal, 'descriptor' => $descriptor];
                }
            }
            if (count($matchingComparisons) !== 1) {
                continue;
            }

            $match = $matchingComparisons[0];
            $scopeNode = null;
            $scopeSpan = -1;
            $scopeNodes = array_merge(
                $finder->findInstanceOf($statements, Function_::class),
                $finder->findInstanceOf($statements, ClassMethod::class),
            );
            foreach ($scopeNodes as $scope) {
                $scopeStart = $scope->getStartFilePos();
                $scopeEnd = $scope->getEndFilePos();
                $scopeLength = $scopeEnd - $scopeStart;
                if ($scopeStart <= $candidate->startOffset && $scopeEnd >= $candidate->endOffset && $scopeLength > $scopeSpan) {
                    $scopeNode = $scope;
                    $scopeSpan = $scopeLength;
                }
            }

            $targetStatement = $match['comparison'];
            while (! $targetStatement instanceof Stmt) {
                $parent = $parents[spl_object_id($targetStatement)]['parent'] ?? null;
                if (! $parent instanceof Node) {
                    break;
                }
                $targetStatement = $parent;
            }
            if (! $targetStatement instanceof Stmt) {
                continue;
            }

            $shape = [
                'target_statement' => self::canonicalControlFlowValue(
                    $targetStatement,
                    spl_object_id($match['literal']),
                    $match['descriptor'],
                ),
                'outer_branches' => self::literalControlFlowPath(
                    $targetStatement,
                    $scopeNode,
                    $parents,
                    spl_object_id($match['literal']),
                    $match['descriptor'],
                ),
            ];
            $fingerprints[$index] = hash(
                'sha256',
                json_encode($shape, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            );
        }

        return $fingerprints;
    }

    /**
     * @param  array<int, array{parent: Node|null, field: string|null, key: int|string|null}>  $parents
     * @return list<array<string, mixed>>
     */
    private static function literalControlFlowPath(
        Stmt $targetStatement,
        ?Node $scopeNode,
        array $parents,
        int $literalObjectId,
        array $descriptor,
    ): array {
        $path = [];
        $node = $targetStatement;
        while (true) {
            $parentInfo = $parents[spl_object_id($node)] ?? null;
            $parent = $parentInfo['parent'] ?? null;
            if (! $parent instanceof Node) {
                break;
            }
            $field = $parentInfo['field'] ?? null;
            $key = $parentInfo['key'] ?? null;

            if ($parent instanceof If_) {
                if ($field === 'stmts') {
                    $path[] = [
                        'kind' => 'if_branch',
                        'condition' => self::canonicalControlFlowValue($parent->cond, $literalObjectId, $descriptor),
                    ];
                } elseif ($field === 'elseifs' && $node instanceof ElseIf_) {
                    $conditions = [self::canonicalControlFlowValue($parent->cond, $literalObjectId, $descriptor)];
                    foreach ($parent->elseifs as $elseif) {
                        $conditions[] = self::canonicalControlFlowValue($elseif->cond, $literalObjectId, $descriptor);
                        if ($elseif === $node) {
                            break;
                        }
                    }
                    $path[] = ['kind' => 'elseif_branch', 'conditions' => $conditions, 'index' => $key];
                } elseif ($field === 'else' && $node instanceof Else_) {
                    $conditions = [self::canonicalControlFlowValue($parent->cond, $literalObjectId, $descriptor)];
                    foreach ($parent->elseifs as $elseif) {
                        $conditions[] = self::canonicalControlFlowValue($elseif->cond, $literalObjectId, $descriptor);
                    }
                    $path[] = ['kind' => 'else_branch', 'conditions' => $conditions];
                }
            } elseif ($parent instanceof ElseIf_ && $field === 'stmts') {
                $path[] = [
                    'kind' => 'elseif_body',
                    'condition' => self::canonicalControlFlowValue($parent->cond, $literalObjectId, $descriptor),
                ];
            } elseif ($parent instanceof Else_ && $field === 'stmts') {
                $path[] = ['kind' => 'else_body'];
            } elseif ($parent instanceof Switch_ && $field === 'cases' && $node instanceof Case_) {
                $path[] = [
                    'kind' => 'switch_case',
                    'switch' => self::canonicalControlFlowValue($parent->cond, $literalObjectId, $descriptor),
                    'case' => $node->cond !== null
                        ? self::canonicalControlFlowValue($node->cond, $literalObjectId, $descriptor)
                        : null,
                    'index' => $key,
                ];
            }

            $node = $parent;
            if ($scopeNode !== null && $node === $scopeNode) {
                break;
            }
        }

        return array_reverse($path);
    }

    private static function canonicalControlFlowValue(
        mixed $value,
        int $literalObjectId,
        array $descriptor,
        ?int $exceptionMessageObjectId = null,
    ): mixed {
        if ($value instanceof Node) {
            if (spl_object_id($value) === $literalObjectId) {
                return ['literal' => $descriptor];
            }
            if ($exceptionMessageObjectId !== null && spl_object_id($value) === $exceptionMessageObjectId) {
                return ['exception_message' => 'string'];
            }

            if ($value instanceof Throw_ && $value->expr instanceof New_) {
                $firstArgument = $value->expr->args[0] ?? null;
                if ($firstArgument instanceof Arg && $firstArgument->value instanceof String_) {
                    $exceptionMessageObjectId = spl_object_id($firstArgument->value);
                }
            }

            $subNodes = [];
            foreach ($value->getSubNodeNames() as $name) {
                $subNodes[$name] = self::canonicalControlFlowValue(
                    $value->$name,
                    $literalObjectId,
                    $descriptor,
                    $exceptionMessageObjectId,
                );
            }

            return ['node' => $value->getType(), 'subnodes' => $subNodes];
        }

        if (is_array($value)) {
            $items = [];
            foreach ($value as $key => $item) {
                $items[$key] = self::canonicalControlFlowValue($item, $literalObjectId, $descriptor, $exceptionMessageObjectId);
            }

            return $items;
        }

        if (is_string($value) && preg_match('//u', $value) !== 1) {
            return ['binary_base64' => base64_encode($value)];
        }

        return is_scalar($value) || $value === null ? $value : get_debug_type($value);
    }

    public static function storedLiteralComparisonShape(
        ?string $comparisonExpression,
        ?string $originKind,
        ?string $originValue,
        ?string $operator,
        ?string $side,
    ): ?string {
        if ($comparisonExpression === null || $originKind === null || $originValue === null
            || $operator === null || ! in_array($side, ['left', 'right'], true)) {
            return null;
        }

        try {
            $statements = (new ParserFactory)->createForNewestSupportedVersion()
                ->parse('<?php return '.$comparisonExpression.';');
        } catch (PhpParserError) {
            return null;
        }

        if (count($statements ?? []) !== 1) {
            return null;
        }
        $expression = $statements[0] ?? null;
        $comparison = $expression instanceof Return_ ? $expression->expr : null;
        if (! $comparison instanceof BinaryOp || $comparison->getOperatorSigil() !== $operator) {
            return null;
        }

        $literal = $side === 'left' ? $comparison->left : $comparison->right;
        $descriptor = self::literalDescriptor($literal, $originKind, $originValue);
        if ($descriptor === null) {
            return null;
        }

        $shape = self::canonicalExpressionValue($comparison, spl_object_id($literal), $descriptor);

        return hash('sha256', json_encode($shape, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** @return array{kind: string, type: string, sign: string, quote_kind: int|null}|null */
    private static function literalDescriptor(Node $literal, string $kind, string $value): ?array
    {
        $type = null;
        $sign = '';
        $actualValue = null;
        $quoteKind = null;

        if ($literal instanceof Int_) {
            $type = 'int';
            $actualValue = (string) $literal->value;
        } elseif ($literal instanceof Float_) {
            $type = 'float';
            $actualValue = (string) $literal->value;
        } elseif (($literal instanceof UnaryMinus || $literal instanceof UnaryPlus)
            && ($literal->expr instanceof Int_ || $literal->expr instanceof Float_)) {
            $type = $literal->expr instanceof Int_ ? 'int' : 'float';
            $sign = $literal instanceof UnaryMinus ? '-' : '+';
            $actualValue = $sign.(string) $literal->expr->value;
        } elseif ($literal instanceof String_) {
            $type = 'string';
            $actualValue = $literal->value;
            $kindAttribute = $literal->getAttribute('kind');
            if (is_int($kindAttribute)) {
                $quoteKind = $kindAttribute;
            }
        }

        if ($type === null || $actualValue !== $value
            || ($type === 'string' && ! in_array($kind, ['time_literal', 'date_literal'], true))
            || ($type !== 'string' && $kind !== 'numeric_literal')) {
            return null;
        }

        return ['kind' => $kind, 'type' => $type, 'sign' => $sign, 'quote_kind' => $quoteKind];
    }

    private static function canonicalExpressionValue(mixed $value, int $literalObjectId, array $descriptor): mixed
    {
        if ($value instanceof Node) {
            if (spl_object_id($value) === $literalObjectId) {
                return ['literal' => $descriptor];
            }

            $subNodes = [];
            foreach ($value->getSubNodeNames() as $name) {
                $subNodes[$name] = self::canonicalExpressionValue($value->$name, $literalObjectId, $descriptor);
            }

            return ['node' => $value->getType(), 'subnodes' => $subNodes];
        }

        if (is_array($value)) {
            $items = [];
            foreach ($value as $key => $item) {
                $items[$key] = self::canonicalExpressionValue($item, $literalObjectId, $descriptor);
            }

            return $items;
        }

        if (is_string($value) && preg_match('//u', $value) !== 1) {
            return ['binary_base64' => base64_encode($value)];
        }

        return is_scalar($value) || $value === null ? $value : get_debug_type($value);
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
