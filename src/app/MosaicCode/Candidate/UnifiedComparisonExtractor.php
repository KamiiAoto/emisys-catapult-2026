<?php

declare(strict_types=1);

namespace App\MosaicCode\Candidate;

use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\SnapshotId;
use PhpParser\Error as PhpParserError;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BinaryOp\Equal;
use PhpParser\Node\Expr\BinaryOp\Greater;
use PhpParser\Node\Expr\BinaryOp\GreaterOrEqual;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BinaryOp\NotEqual;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use PhpParser\Node\Expr\BinaryOp\Smaller;
use PhpParser\Node\Expr\BinaryOp\SmallerOrEqual;
use PhpParser\Node\Expr\BinaryOp\Spaceship;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\UnaryMinus;
use PhpParser\Node\Expr\UnaryPlus;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use RuntimeException;

/**
 * Domain-agnostic unified candidate extractor covering four PHP comparison structures:
 * 1. `direct` (`self::CONST`) — reused directly from `SelfConstComparisonExtractor` (#201)
 * 2. `local_var_hop` (`$v = self::CONST;` → comparison) — reused from `emisys-g3-var-hop-proto`
 *    plus adjacent `if (<cmp>)` support under the same safety guards
 * 3. `config_hop` (`$this->prop['key']`, `config('file.key')`, `Config::get('file.key')`, inline or 1-hop var)
 * 4. `literal_direct` (numeric non-zero, ordering vs 0, clock time strings, ISO date strings)
 *
 * Does NOT memorize variable names, business names, or values. Every output stays a
 * `review_candidate` with `evidence_status = 'insufficient'` and `confirmed_kari = false`.
 */
final class UnifiedComparisonExtractor
{
    private readonly Parser $parser;

    private readonly SelfConstComparisonExtractor $selfConstExtractor;

    public function __construct(
        ?Parser $parser = null,
        ?SelfConstComparisonExtractor $selfConstExtractor = null,
    ) {
        $this->parser = $parser ?? (new ParserFactory)->createForNewestSupportedVersion();
        $this->selfConstExtractor = $selfConstExtractor ?? new SelfConstComparisonExtractor($this->parser);
    }

    /**
     * @param  array<string, string>  $configSourcesByPath
     * @return list<ComparisonCandidate>
     */
    public function extractFromSource(
        string $filePath,
        string $source,
        ?SnapshotId $snapshot = null,
        array $configSourcesByPath = [],
        ?ConfigValueCatalog $catalog = null,
    ): array {
        $normalizedPath = GraphInput::relativePath($filePath, 'filePath');
        $contentSha256 = hash('sha256', $source);
        $catalog ??= ConfigValueCatalog::fromSources($configSourcesByPath, $this->parser);

        // 1 & 2. Reuse existing #201 + var-hop-proto extractor verbatim.
        $baseCandidates = $this->selfConstExtractor->extractFromSource($normalizedPath, $source, $snapshot);

        try {
            $ast = $this->parser->parse($source);
        } catch (PhpParserError $e) {
            throw new RuntimeException("Failed to parse '{$normalizedPath}': {$e->getMessage()}", 0, $e);
        }

        if ($ast === null) {
            throw new RuntimeException("Parser returned null AST for '{$normalizedPath}'.");
        }

        $visitor = new class($normalizedPath, $source, $snapshot, $contentSha256, $catalog) extends NodeVisitorAbstract
        {
            private string $namespace = '';

            /** @var list<array{kind: string, fqn: ?string}> */
            private array $typeStack = [];

            /** @var list<string> */
            private array $callableStack = [];

            /**
             * Map of `<classFqn>::<CONST>` => scalar preview & declaration location.
             *
             * @var array<string, array{value: ?string, expression_fingerprint: ?string, location: array{file: string, start_line: int, end_line: int, start_offset: int, end_offset: int}}>
             */
            public array $constDeclarations = [];

            /** @var array<string, true> */
            public array $ambiguousConstDeclarations = [];

            /** @var list<ComparisonCandidate> */
            public array $candidates = [];

            /** @var array<string, string> */
            public array $comparisonExprByOperandSpan = [];

            public function __construct(
                private readonly string $filePath,
                private readonly string $source,
                private readonly ?SnapshotId $snapshot,
                private readonly string $contentSha256,
                private readonly ConfigValueCatalog $catalog,
            ) {}

            public function enterNode(Node $node): ?int
            {
                if ($node instanceof Namespace_) {
                    $this->namespace = $node->name !== null ? $node->name->toString() : '';

                    return null;
                }

                if ($node instanceof Class_ || $node instanceof Interface_ || $node instanceof Trait_ || $node instanceof Enum_) {
                    $kind = match (true) {
                        $node instanceof Class_ => 'class',
                        $node instanceof Interface_ => 'interface',
                        $node instanceof Trait_ => 'trait',
                        default => 'enum',
                    };
                    $shortName = $node->name?->toString();
                    $fqn = $shortName === null
                        ? null
                        : ($this->namespace !== '' ? $this->namespace.'\\'.$shortName : $shortName);
                    $this->typeStack[] = ['kind' => $kind, 'fqn' => $fqn];

                    return null;
                }

                if ($node instanceof ClassConst) {
                    $enclosingType = $this->typeStack !== [] ? $this->typeStack[count($this->typeStack) - 1] : null;
                    if ($enclosingType !== null && $enclosingType['fqn'] !== null) {
                        foreach ($node->consts as $const) {
                            $start = $const->getStartFilePos();
                            $end = $const->getEndFilePos();
                            if ($start < 0 || $end < $start) {
                                continue;
                            }
                            $key = $enclosingType['fqn'].'::'.$const->name->toString();
                            if (array_key_exists($key, $this->constDeclarations)) {
                                $this->ambiguousConstDeclarations[$key] = true;
                            }
                            $this->constDeclarations[$key] = [
                                'value' => $this->scalarPreview($const->value),
                                'expression_fingerprint' => isset($this->ambiguousConstDeclarations[$key])
                                    ? null
                                    : ComparisonCandidate::classConstantExpressionFingerprint($const->value),
                                'location' => [
                                    'file' => $this->filePath,
                                    'start_line' => max(1, $const->getStartLine()),
                                    'end_line' => max(1, $const->getEndLine()),
                                    'start_offset' => $start,
                                    'end_offset' => $end + 1,
                                ],
                            ];
                        }
                    }

                    return null;
                }

                if ($node instanceof ClassMethod) {
                    $enclosingType = $this->typeStack !== [] ? $this->typeStack[count($this->typeStack) - 1] : null;
                    $methodName = $node->name->toString();
                    $this->callableStack[] = ($enclosingType !== null && $enclosingType['fqn'] !== null)
                        ? "method:{$enclosingType['fqn']}::{$methodName}"
                        : "method:<anonymous>::{$methodName}";

                    if ($node->stmts !== null) {
                        $this->scanAdjacentMethodHops($node->stmts);
                    }

                    return null;
                }

                if ($node instanceof Function_) {
                    $fnName = $node->name->toString();
                    $fqfn = $this->namespace !== '' ? $this->namespace.'\\'.$fnName : $fnName;
                    $this->callableStack[] = "function:{$fqfn}";

                    return null;
                }

                if ($this->isComparisonOp($node)) {
                    $operator = $node->getOperatorSigil();
                    $exprText = $this->sliceNode($node);
                    if ($exprText !== '') {
                        foreach ([$node->left, $node->right] as $operand) {
                            $span = $this->nodeSpan($operand);
                            if ($span !== null) {
                                $this->comparisonExprByOperandSpan[$span['start_offset'].':'.$span['end_offset']] = $exprText;
                            }
                        }
                    }
                    $this->maybeRecordConfigInline($node->left, $operator, 'left', $exprText);
                    $this->maybeRecordConfigInline($node->right, $operator, 'right', $exprText);
                    $this->maybeRecordLiteral($node->left, $operator, 'left', $exprText);
                    $this->maybeRecordLiteral($node->right, $operator, 'right', $exprText);
                }

                return null;
            }

            public function leaveNode(Node $node): ?int
            {
                if ($node instanceof Namespace_) {
                    $this->namespace = '';
                } elseif ($node instanceof Class_ || $node instanceof Interface_ || $node instanceof Trait_ || $node instanceof Enum_) {
                    array_pop($this->typeStack);
                } elseif ($node instanceof ClassMethod || $node instanceof Function_) {
                    array_pop($this->callableStack);
                }

                return null;
            }

            /**
             * Detect strictly adjacent 1-hop assignments followed immediately by `return <cmp>;` or `if (<cmp>)`:
             * - `$var = self::CONST;` (for `if (<cmp>)`, complementing var-hop-proto's `return <cmp>;`)
             * - `$var = $this->prop['literal_key'];` / `$var = config('a.b');` / `$var = Config::get('a.b');`
             *
             * @param  array<Stmt>  $stmts
             */
            private function scanAdjacentMethodHops(array $stmts): void
            {
                $count = count($stmts);
                for ($i = 0; $i + 1 < $count; $i++) {
                    $current = $stmts[$i];
                    $next = $stmts[$i + 1];

                    if (! $current instanceof Expression || ! $current->expr instanceof Assign) {
                        continue;
                    }
                    $assign = $current->expr;
                    if (! $assign->var instanceof Variable || ! is_string($assign->var->name)) {
                        continue;
                    }
                    $assignedVarName = $assign->var->name;

                    $cmp = null;
                    if ($next instanceof Stmt\Return_ && $next->expr !== null && $this->isComparisonOp($next->expr)) {
                        $cmp = $next->expr;
                    } elseif ($next instanceof If_ && $this->isComparisonOp($next->cond)) {
                        $cmp = $next->cond;
                    } elseif ($next instanceof Expression && $next->expr instanceof Assign && $this->isComparisonOp($next->expr->expr)) {
                        // Support split condition: `$cap = self::CONST; $flag = $val >= $cap;`
                        $cmp = $next->expr->expr;
                    }
                    if ($cmp === null) {
                        continue;
                    }

                    $operator = $cmp->getOperatorSigil();
                    $exprText = $this->sliceNode($cmp);

                    // Case A: config value hop (`$var = $this->prop['key'];` / `$var = config('a.b');`)
                    $configRef = $this->extractConfigAccess($assign->expr);
                    if ($configRef !== null) {
                        $this->maybeRecordConfigHop($cmp->left, $cmp->right, $assignedVarName, $assign->expr, $configRef, $operator, 'left', $exprText);
                        $this->maybeRecordConfigHop($cmp->right, $cmp->left, $assignedVarName, $assign->expr, $configRef, $operator, 'right', $exprText);

                        continue;
                    }

                    // Case B: `self::CONST` 1-hop followed immediately by `if (<cmp>)` or `$flag = <cmp>;`
                    if (! ($next instanceof Stmt\Return_) && $this->isSelfConstFetch($assign->expr)) {
                        /** @var ClassConstFetch $constFetch */
                        $constFetch = $assign->expr;
                        $this->maybeRecordVarHopIf($cmp->left, $cmp->right, $assignedVarName, $constFetch, $operator, 'left', $exprText);
                        $this->maybeRecordVarHopIf($cmp->right, $cmp->left, $assignedVarName, $constFetch, $operator, 'right', $exprText);
                    }
                }
            }

            /**
             * @param  array{kind: 'config_array_key'|'config_call', symbol: string, lookup_mode: 'leaf'|'qualified', lookup_key: string}  $configRef
             * @param  'left'|'right'  $side
             */
            private function maybeRecordConfigHop(
                Node $expr,
                Node $peerExpr,
                string $assignedVarName,
                Node $assignRhs,
                array $configRef,
                string $operator,
                string $side,
                string $exprText,
            ): void {
                if (! $expr instanceof Variable || ! is_string($expr->name) || $expr->name !== $assignedVarName) {
                    return;
                }
                if (! $this->isSimpleComparisonPeer($peerExpr, $assignedVarName)) {
                    return;
                }

                $useSpan = $this->nodeSpan($expr);
                $viaSpan = $this->nodeSpan($assignRhs);
                if ($useSpan === null || $viaSpan === null) {
                    return;
                }

                $lookup = $configRef['lookup_mode'] === 'qualified'
                    ? $this->catalog->lookupQualified($configRef['lookup_key'])
                    : $this->catalog->lookupByLeafKey($configRef['lookup_key']);

                $entry = $lookup['entry'];
                $originLocation = $entry !== null ? [
                    'file' => $entry['file'],
                    'start_line' => $entry['start_line'],
                    'end_line' => $entry['end_line'],
                    'start_offset' => $entry['start_offset'],
                    'end_offset' => $entry['end_offset'],
                ] : $viaSpan;

                $this->candidates[] = new ComparisonCandidate(
                    file: $this->filePath,
                    startOffset: $useSpan['start_offset'],
                    endOffset: $useSpan['end_offset'],
                    startLine: $useSpan['start_line'],
                    endLine: $useSpan['end_line'],
                    matchKind: 'config_hop',
                    originKind: $configRef['kind'],
                    originSymbol: $entry['key'] ?? $configRef['symbol'],
                    originValue: $entry['value'] ?? null,
                    originStatus: $lookup['status'],
                    originLocation: $originLocation,
                    originContentSha256: $entry['content_sha256'] ?? $this->contentSha256,
                    viaVariable: '$'.$assignedVarName,
                    viaLocation: $viaSpan,
                    operator: $operator,
                    side: $side,
                    comparisonExpression: $exprText,
                    enclosingScope: $this->currentEnclosingScope(),
                    snapshot: $this->snapshot,
                    contentSha256: $this->contentSha256,
                    uncertaintyReason: $lookup['reason'] ?? 'config_value_semantics_unproven',
                    constantName: null,
                );
            }

            /**
             * @param  'left'|'right'  $side
             */
            private function maybeRecordConfigInline(Node $expr, string $operator, string $side, string $exprText): void
            {
                $configRef = $this->extractConfigAccess($expr);
                if ($configRef === null) {
                    return;
                }
                $useSpan = $this->nodeSpan($expr);
                if ($useSpan === null) {
                    return;
                }

                $lookup = $configRef['lookup_mode'] === 'qualified'
                    ? $this->catalog->lookupQualified($configRef['lookup_key'])
                    : $this->catalog->lookupByLeafKey($configRef['lookup_key']);

                $entry = $lookup['entry'];
                $originLocation = $entry !== null ? [
                    'file' => $entry['file'],
                    'start_line' => $entry['start_line'],
                    'end_line' => $entry['end_line'],
                    'start_offset' => $entry['start_offset'],
                    'end_offset' => $entry['end_offset'],
                ] : $useSpan;

                $this->candidates[] = new ComparisonCandidate(
                    file: $this->filePath,
                    startOffset: $useSpan['start_offset'],
                    endOffset: $useSpan['end_offset'],
                    startLine: $useSpan['start_line'],
                    endLine: $useSpan['end_line'],
                    matchKind: 'config_hop',
                    originKind: $configRef['kind'],
                    originSymbol: $entry['key'] ?? $configRef['symbol'],
                    originValue: $entry['value'] ?? null,
                    originStatus: $lookup['status'],
                    originLocation: $originLocation,
                    originContentSha256: $entry['content_sha256'] ?? $this->contentSha256,
                    viaVariable: null,
                    viaLocation: null,
                    operator: $operator,
                    side: $side,
                    comparisonExpression: $exprText,
                    enclosingScope: $this->currentEnclosingScope(),
                    snapshot: $this->snapshot,
                    contentSha256: $this->contentSha256,
                    uncertaintyReason: $lookup['reason'] ?? 'config_value_semantics_unproven',
                    constantName: null,
                );
            }

            /**
             * @param  'left'|'right'  $side
             */
            private function maybeRecordVarHopIf(
                Node $expr,
                Node $peerExpr,
                string $assignedVarName,
                ClassConstFetch $constFetch,
                string $operator,
                string $side,
                string $exprText,
            ): void {
                if (! $expr instanceof Variable || ! is_string($expr->name) || $expr->name !== $assignedVarName) {
                    return;
                }
                if (! $this->isSimpleComparisonPeer($peerExpr, $assignedVarName)) {
                    return;
                }

                $useSpan = $this->nodeSpan($expr);
                $viaSpan = $this->nodeSpan($constFetch);
                if ($useSpan === null || $viaSpan === null) {
                    return;
                }

                /** @var Identifier $constName */
                $constName = $constFetch->name;

                $this->candidates[] = new ComparisonCandidate(
                    file: $this->filePath,
                    startOffset: $useSpan['start_offset'],
                    endOffset: $useSpan['end_offset'],
                    startLine: $useSpan['start_line'],
                    endLine: $useSpan['end_line'],
                    matchKind: 'local_var_hop',
                    originKind: 'class_const',
                    originSymbol: 'self::'.$constName->toString(),
                    originValue: null,
                    originStatus: 'unresolved',
                    originLocation: $viaSpan,
                    originContentSha256: $this->contentSha256,
                    viaVariable: '$'.$assignedVarName,
                    viaLocation: $viaSpan,
                    operator: $operator,
                    side: $side,
                    comparisonExpression: $exprText,
                    enclosingScope: $this->currentEnclosingScope(),
                    snapshot: $this->snapshot,
                    contentSha256: $this->contentSha256,
                    uncertaintyReason: 'var_correspondence_not_proven_by_g7',
                    constantName: $constName->toString(),
                );
            }

            /**
             * @param  'left'|'right'  $side
             */
            private function maybeRecordLiteral(Node $expr, string $operator, string $side, string $exprText): void
            {
                $literal = $this->classifyComparisonLiteral($expr, $operator);
                if ($literal === null) {
                    return;
                }

                $span = $this->nodeSpan($expr);
                if ($span === null) {
                    return;
                }

                $this->candidates[] = new ComparisonCandidate(
                    file: $this->filePath,
                    startOffset: $span['start_offset'],
                    endOffset: $span['end_offset'],
                    startLine: $span['start_line'],
                    endLine: $span['end_line'],
                    matchKind: 'literal_direct',
                    originKind: $literal['kind'],
                    originSymbol: $literal['value'],
                    originValue: $literal['value'],
                    originStatus: 'literal_inline',
                    originLocation: $span,
                    originContentSha256: $this->contentSha256,
                    viaVariable: null,
                    viaLocation: null,
                    operator: $operator,
                    side: $side,
                    comparisonExpression: $exprText,
                    enclosingScope: $this->currentEnclosingScope(),
                    snapshot: $this->snapshot,
                    contentSha256: $this->contentSha256,
                    uncertaintyReason: 'literal_may_be_technical_or_spec',
                    constantName: null,
                );
            }

            /**
             * @return array{kind: 'numeric_literal'|'time_literal'|'date_literal', value: string}|null
             */
            private function classifyComparisonLiteral(Node $expr, string $operator): ?array
            {
                $isOrdering = in_array($operator, ['<', '<=', '>', '>='], true);

                if ($expr instanceof Int_) {
                    if ($expr->value === 0 && ! $isOrdering) {
                        return null;
                    }

                    return ['kind' => 'numeric_literal', 'value' => (string) $expr->value];
                }

                if ($expr instanceof Float_) {
                    if ($expr->value === 0.0 && ! $isOrdering) {
                        return null;
                    }

                    return ['kind' => 'numeric_literal', 'value' => (string) $expr->value];
                }

                if (($expr instanceof UnaryMinus || $expr instanceof UnaryPlus)
                    && ($expr->expr instanceof Int_ || $expr->expr instanceof Float_)) {
                    $sign = $expr instanceof UnaryMinus ? '-' : '+';

                    return ['kind' => 'numeric_literal', 'value' => $sign.$expr->expr->value];
                }

                if ($expr instanceof String_) {
                    $val = $expr->value;
                    if (preg_match('/\A(?:[01]?\d|2[0-3]):[0-5]\d(?::[0-5]\d)?\z/', $val) === 1) {
                        return ['kind' => 'time_literal', 'value' => $val];
                    }
                    if (preg_match('/\A\d{4}-(?:0[1-9]|1[0-2])-(?:0[1-9]|[12]\d|3[01])(?:[ T]\d{2}:\d{2}(?::\d{2})?)?\z/', $val) === 1) {
                        return ['kind' => 'date_literal', 'value' => $val];
                    }
                }

                return null;
            }

            /**
             * Syntactic recognition of config lookups without memorizing business names:
             * - `$this-><prop>['<literal>']`
             * - `config('<literal>')` / `\config('<literal>')`
             * - `Config::get('<literal>')` / `\Illuminate\Support\Facades\Config::get('<literal>')`
             *
             * @return array{kind: 'config_array_key'|'config_call', symbol: string, lookup_mode: 'leaf'|'qualified', lookup_key: string}|null
             */
            private function extractConfigAccess(Node $expr): ?array
            {
                if ($expr instanceof ArrayDimFetch
                    && $expr->var instanceof PropertyFetch
                    && $expr->var->var instanceof Variable
                    && $expr->var->var->name === 'this'
                    && $expr->var->name instanceof Identifier
                    && $expr->dim instanceof String_
                    && $expr->dim->value !== '') {
                    return [
                        'kind' => 'config_array_key',
                        'symbol' => '$this->'.$expr->var->name->toString()."['".$expr->dim->value."']",
                        'lookup_mode' => 'leaf',
                        'lookup_key' => $expr->dim->value,
                    ];
                }

                if ($expr instanceof FuncCall
                    && $expr->name instanceof Name
                    && strtolower($expr->name->getLast()) === 'config'
                    && ($expr->name->isUnqualified() || $expr->name->isFullyQualified())
                    && count($expr->args) >= 1
                    && $expr->args[0]->value instanceof String_
                    && $expr->args[0]->value->value !== '') {
                    $key = $expr->args[0]->value->value;

                    return [
                        'kind' => 'config_call',
                        'symbol' => "config('{$key}')",
                        'lookup_mode' => 'qualified',
                        'lookup_key' => $key,
                    ];
                }

                if ($expr instanceof StaticCall
                    && $expr->class instanceof Name
                    && strtolower($expr->class->getLast()) === 'config'
                    && $expr->name instanceof Identifier
                    && strtolower($expr->name->toString()) === 'get'
                    && count($expr->args) >= 1
                    && $expr->args[0]->value instanceof String_
                    && $expr->args[0]->value->value !== '') {
                    $key = $expr->args[0]->value->value;

                    return [
                        'kind' => 'config_call',
                        'symbol' => "Config::get('{$key}')",
                        'lookup_mode' => 'qualified',
                        'lookup_key' => $key,
                    ];
                }

                return null;
            }

            /**
             * Reuse the exact safety restrictions from `emisys-g3-var-hop-proto`.
             */
            private function isSimpleComparisonPeer(Node $expr, string $assignedVarName): bool
            {
                if ($expr instanceof Variable) {
                    if (! is_string($expr->name)) {
                        return false;
                    }
                    if ($expr->name === $assignedVarName || $expr->name === 'this') {
                        return false;
                    }

                    return ! in_array($expr->name, [
                        'GLOBALS',
                        '_SERVER',
                        '_GET',
                        '_POST',
                        '_FILES',
                        '_COOKIE',
                        '_SESSION',
                        '_REQUEST',
                        '_ENV',
                    ], true);
                }

                if ($expr instanceof Int_ || $expr instanceof Float_ || $expr instanceof String_) {
                    return true;
                }

                if (($expr instanceof UnaryMinus || $expr instanceof UnaryPlus)
                    && ($expr->expr instanceof Int_ || $expr->expr instanceof Float_)) {
                    return true;
                }

                if ($expr instanceof ConstFetch
                    && ($expr->name->isUnqualified() || $expr->name->isFullyQualified())) {
                    $name = strtolower($expr->name->toString());

                    return $name === 'true' || $name === 'false';
                }

                return false;
            }

            /**
             * @phpstan-assert-if-true BinaryOp $node
             */
            private function isComparisonOp(Node $node): bool
            {
                return $node instanceof Equal
                    || $node instanceof NotEqual
                    || $node instanceof Identical
                    || $node instanceof NotIdentical
                    || $node instanceof Smaller
                    || $node instanceof SmallerOrEqual
                    || $node instanceof Greater
                    || $node instanceof GreaterOrEqual
                    || $node instanceof Spaceship;
            }

            /**
             * @phpstan-assert-if-true ClassConstFetch $node
             */
            private function isSelfConstFetch(Node $node): bool
            {
                return $node instanceof ClassConstFetch
                    && $node->class instanceof Name
                    && strtolower($node->class->toString()) === 'self'
                    && $node->name instanceof Identifier
                    && strtolower($node->name->toString()) !== 'class';
            }

            /**
             * @return array{file: string, start_line: int, end_line: int, start_offset: int, end_offset: int}|null
             */
            private function nodeSpan(Node $node): ?array
            {
                $start = $node->getStartFilePos();
                $end = $node->getEndFilePos();
                if ($start < 0 || $end < $start) {
                    return null;
                }

                return [
                    'file' => $this->filePath,
                    'start_line' => max(1, $node->getStartLine()),
                    'end_line' => max(1, $node->getEndLine()),
                    'start_offset' => $start,
                    'end_offset' => $end + 1,
                ];
            }

            private function sliceNode(Node $node): string
            {
                $start = $node->getStartFilePos();
                $end = $node->getEndFilePos();
                if ($start < 0 || $end < $start) {
                    return '';
                }

                return substr($this->source, $start, $end - $start + 1);
            }

            private function scalarPreview(Expr $expr): ?string
            {
                if ($expr instanceof Int_) {
                    return (string) $expr->value;
                }
                if ($expr instanceof Float_) {
                    return (string) $expr->value;
                }
                if ($expr instanceof String_) {
                    return $expr->value;
                }
                if ($expr instanceof UnaryMinus && ($expr->expr instanceof Int_ || $expr->expr instanceof Float_)) {
                    return '-'.$expr->expr->value;
                }
                if ($expr instanceof UnaryPlus && ($expr->expr instanceof Int_ || $expr->expr instanceof Float_)) {
                    return '+'.$expr->expr->value;
                }
                if ($expr instanceof ConstFetch && ($expr->name->isUnqualified() || $expr->name->isFullyQualified())) {
                    $lower = strtolower($expr->name->toString());
                    if ($lower === 'true' || $lower === 'false' || $lower === 'null') {
                        return $lower;
                    }
                }

                return null;
            }

            private function currentEnclosingScope(): string
            {
                if ($this->callableStack !== []) {
                    return $this->callableStack[count($this->callableStack) - 1];
                }
                if ($this->typeStack !== []) {
                    $type = $this->typeStack[count($this->typeStack) - 1];

                    return $type['fqn'] !== null ? "{$type['kind']}:{$type['fqn']}" : "{$type['kind']}:<anonymous>";
                }

                return "file:{$this->filePath}";
            }
        };

        $traverser = new NodeTraverser;
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        $unified = [];

        // Map reused `SelfConstComparisonCandidate` items into unified `ComparisonCandidate`
        foreach ($baseCandidates as $base) {
            $classFqn = $this->extractClassFqnFromScope($base->enclosingScope);
            $declKey = $classFqn !== null ? $classFqn.'::'.$base->constantName : null;
            $decl = $declKey !== null ? ($visitor->constDeclarations[$declKey] ?? null) : null;

            $isVarHop = $base->matchKind === 'local_var_hop';
            $viaLocation = null;
            if ($isVarHop && $base->assignmentStartOffset !== null && $base->assignmentEndOffset !== null && $base->assignmentStartLine !== null && $base->assignmentEndLine !== null) {
                $viaLocation = [
                    'file' => $base->file,
                    'start_line' => $base->assignmentStartLine,
                    'end_line' => $base->assignmentEndLine,
                    'start_offset' => $base->assignmentStartOffset,
                    'end_offset' => $base->assignmentEndOffset,
                ];
            }

            $originLocation = $decl['location'] ?? ($viaLocation ?? [
                'file' => $base->file,
                'start_line' => $base->startLine,
                'end_line' => $base->endLine,
                'start_offset' => $base->startOffset,
                'end_offset' => $base->endOffset,
            ]);

            $sourceLines = preg_split("/\r\n|\n|\r/", $source);
            $compLine = is_array($sourceLines) ? trim((string) ($sourceLines[$base->startLine - 1] ?? '')) : '';
            $exactExpr = $visitor->comparisonExprByOperandSpan[$base->startOffset.':'.$base->endOffset] ?? $compLine;

            $unified[] = new ComparisonCandidate(
                file: $base->file,
                startOffset: $base->startOffset,
                endOffset: $base->endOffset,
                startLine: $base->startLine,
                endLine: $base->endLine,
                matchKind: $base->matchKind,
                originKind: 'class_const',
                originSymbol: 'self::'.$base->constantName,
                originValue: $decl['value'] ?? null,
                originStatus: $decl !== null ? 'resolved_in_file' : 'unresolved',
                originLocation: $originLocation,
                originContentSha256: $contentSha256,
                viaVariable: $base->viaVariable,
                viaLocation: $viaLocation,
                operator: $base->operator,
                side: $base->side,
                comparisonExpression: $exactExpr,
                enclosingScope: $base->enclosingScope,
                snapshot: $base->snapshot,
                contentSha256: $base->contentSha256,
                uncertaintyReason: $isVarHop ? 'var_correspondence_not_proven_by_g7' : 'static_pattern_only_no_basis_doc',
                constantName: $base->constantName,
                originExpressionFingerprint: $decl['expression_fingerprint'] ?? null,
            );
        }

        // Enrich any `if (<cmp>)` local_var_hop candidates with same-file const declarations
        foreach ($visitor->candidates as $cand) {
            if ($cand->matchKind === 'local_var_hop' && $cand->constantName !== null && $cand->originStatus === 'unresolved') {
                $classFqn = $this->extractClassFqnFromScope($cand->enclosingScope);
                $declKey = $classFqn !== null ? $classFqn.'::'.$cand->constantName : null;
                $decl = $declKey !== null ? ($visitor->constDeclarations[$declKey] ?? null) : null;
                if ($decl !== null) {
                    $cand = new ComparisonCandidate(
                        file: $cand->file,
                        startOffset: $cand->startOffset,
                        endOffset: $cand->endOffset,
                        startLine: $cand->startLine,
                        endLine: $cand->endLine,
                        matchKind: $cand->matchKind,
                        originKind: $cand->originKind,
                        originSymbol: $cand->originSymbol,
                        originValue: $decl['value'],
                        originStatus: 'resolved_in_file',
                        originLocation: $decl['location'],
                        originContentSha256: $cand->contentSha256,
                        viaVariable: $cand->viaVariable,
                        viaLocation: $cand->viaLocation,
                        operator: $cand->operator,
                        side: $cand->side,
                        comparisonExpression: $cand->comparisonExpression,
                        enclosingScope: $cand->enclosingScope,
                        snapshot: $cand->snapshot,
                        contentSha256: $cand->contentSha256,
                        uncertaintyReason: $cand->uncertaintyReason,
                        constantName: $cand->constantName,
                        originExpressionFingerprint: $decl['expression_fingerprint'] ?? null,
                    );
                }
            }
            $unified[] = $cand;
        }

        // Deduplicate strictly by occurrence key while preserving distinct operators/offsets on the same line.
        $byKey = [];
        foreach ($unified as $cand) {
            $byKey[$cand->occurrenceKey()] = $cand;
        }
        $result = array_values($byKey);
        usort(
            $result,
            static fn (ComparisonCandidate $a, ComparisonCandidate $b): int => [
                $a->startOffset,
                $a->endOffset,
                $a->matchKind,
                $a->originSymbol,
                $a->operator,
                $a->side,
            ] <=> [
                $b->startOffset,
                $b->endOffset,
                $b->matchKind,
                $b->originSymbol,
                $b->operator,
                $b->side,
            ],
        );

        return $result;
    }

    private function extractClassFqnFromScope(?string $scope): ?string
    {
        if ($scope === null) {
            return null;
        }
        if (str_starts_with($scope, 'method:')) {
            $rest = substr($scope, strlen('method:'));
            $pos = strpos($rest, '::');

            return $pos !== false ? substr($rest, 0, $pos) : null;
        }
        if (str_starts_with($scope, 'class:')) {
            return substr($scope, strlen('class:'));
        }

        return null;
    }
}
