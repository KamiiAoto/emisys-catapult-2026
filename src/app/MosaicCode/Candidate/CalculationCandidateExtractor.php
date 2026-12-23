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
use PhpParser\Node\Expr\BinaryOp\Div;
use PhpParser\Node\Expr\BinaryOp\Minus;
use PhpParser\Node\Expr\BinaryOp\Mod;
use PhpParser\Node\Expr\BinaryOp\Mul;
use PhpParser\Node\Expr\BinaryOp\Plus;
use PhpParser\Node\Expr\ClassConstFetch;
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
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use RuntimeException;

/**
 * 計算式（`*` / `/` / `+` / `-`）で使われる定数・変数経由・設定値・数値リテラルの由来と
 * 使用位置を AST から抽出し、既存の `ComparisonCandidate` / G7 参照検証契約へ接続する。
 *
 * - 変数名・業務名・数値（例: 60, 1000）を暗記しない。
 * - 自明な恒等値（0, 1, -1）や `for` ループ増分は除外する。
 * - 抽出した候補はすべて未確定（evidence_status='insufficient', confirmed_kari=false）。
 */
final class CalculationCandidateExtractor
{
    private readonly Parser $parser;

    public function __construct(?Parser $parser = null)
    {
        $this->parser = $parser ?? (new ParserFactory)->createForNewestSupportedVersion();
    }

    /**
     * @return list<ComparisonCandidate>
     */
    public function extractFromSource(
        string $filePath,
        string $source,
        ?SnapshotId $snapshot = null,
        ?ConfigValueCatalog $catalog = null,
    ): array {
        $normalizedPath = GraphInput::relativePath($filePath, 'filePath');
        $contentSha256 = hash('sha256', $source);
        $catalog ??= ConfigValueCatalog::fromSources([], $this->parser);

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

            /** @var array<int, true> */
            private array $forHeaderNodeIds = [];

            /**
             * @var array<string, array{value: ?string, location: array{file: string, start_line: int, end_line: int, start_offset: int, end_offset: int}}>
             */
            private array $constDeclarations = [];

            /**
             * Current method's simple 1-hop scalar/const/config assignments (invalidated on reassignment).
             *
             * @var array<string, array{
             *   origin_kind: string,
             *   origin_symbol: string,
             *   origin_value: ?string,
             *   origin_status: string,
             *   origin_location: array{file: string, start_line: int, end_line: int, start_offset: int, end_offset: int},
             *   via_location: array{file: string, start_line: int, end_line: int, start_offset: int, end_offset: int},
             *   constant_name: ?string,
             *   invalidated: bool
             * }>
             */
            private array $localBindings = [];

            /** @var list<ComparisonCandidate> */
            public array $candidates = [];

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
                            $span = $this->nodeSpan($const);
                            if ($span === null) {
                                continue;
                            }
                            $key = $enclosingType['fqn'].'::'.$const->name->toString();
                            $this->constDeclarations[$key] = [
                                'value' => $this->scalarPreview($const->value),
                                'location' => $span,
                            ];
                        }
                    }

                    return null;
                }

                if ($node instanceof ClassMethod) {
                    $enclosingType = $this->typeStack !== [] ? $this->typeStack[count($this->typeStack) - 1] : null;
                    $fqn = $enclosingType['fqn'] ?? null;
                    $this->callableStack[] = $fqn !== null
                        ? "method:{$fqn}::".$node->name->toString()
                        : 'method:'.$node->name->toString();
                    $this->localBindings = [];
                    $this->collectTopLevelBindings($node->stmts ?? []);

                    return null;
                }

                if ($node instanceof Function_) {
                    $fnName = $node->name->toString();
                    $fqfn = $this->namespace !== '' ? $this->namespace.'\\'.$fnName : $fnName;
                    $this->callableStack[] = "function:{$fqfn}";
                    $this->localBindings = [];
                    $this->collectTopLevelBindings($node->stmts);

                    return null;
                }

                if ($node instanceof For_) {
                    $sub = new NodeFinder;
                    foreach (array_merge($node->init, $node->cond, $node->loop) as $hdr) {
                        $this->forHeaderNodeIds[spl_object_id($hdr)] = true;
                        foreach ($sub->findInstanceOf($hdr, BinaryOp::class) as $b) {
                            $this->forHeaderNodeIds[spl_object_id($b)] = true;
                        }
                    }

                    return null;
                }

                if (! isset($this->forHeaderNodeIds[spl_object_id($node)]) && $node instanceof BinaryOp && $this->isCalcOp($node) && $this->callableStack !== []) {
                    $operator = $node->getOperatorSigil();
                    $exprText = $this->sliceNode($node);
                    $this->maybeRecordOperand($node->left, $operator, 'left', $exprText);
                    $this->maybeRecordOperand($node->right, $operator, 'right', $exprText);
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
                    $this->localBindings = [];
                }

                return null;
            }

            /**
             * @param  array<Stmt>  $stmts
             */
            private function collectTopLevelBindings(array $stmts): void
            {
                $enclosingType = $this->typeStack !== [] ? $this->typeStack[count($this->typeStack) - 1] : null;
                $classFqn = $enclosingType['fqn'] ?? null;

                foreach ($stmts as $stmt) {
                    if (! $stmt instanceof Expression || ! $stmt->expr instanceof Assign) {
                        continue;
                    }
                    $assign = $stmt->expr;
                    if (! $assign->var instanceof Variable || ! is_string($assign->var->name)) {
                        continue;
                    }
                    $varName = $assign->var->name;
                    if (isset($this->localBindings[$varName])) {
                        // Invalidate on reassignment to avoid stale/ambiguous origin tracking
                        $this->localBindings[$varName]['invalidated'] = true;

                        continue;
                    }

                    $viaSpan = $this->nodeSpan($assign);
                    if ($viaSpan === null) {
                        continue;
                    }

                    $rhs = $assign->expr;
                    $literal = $this->numericLiteralInfo($rhs, allowTrivial: false);
                    if ($literal !== null) {
                        $this->localBindings[$varName] = [
                            'origin_kind' => $literal['kind'],
                            'origin_symbol' => '$'.$varName,
                            'origin_value' => $literal['value'],
                            'origin_status' => 'resolved_in_file',
                            'origin_location' => $viaSpan,
                            'via_location' => $viaSpan,
                            'constant_name' => null,
                            'invalidated' => false,
                        ];

                        continue;
                    }

                    if ($rhs instanceof ClassConstFetch
                        && $rhs->class instanceof Name
                        && in_array(strtolower($rhs->class->toString()), ['self', 'static'], true)
                        && $rhs->name instanceof Identifier) {
                        $constName = $rhs->name->toString();
                        $declKey = $classFqn !== null ? $classFqn.'::'.$constName : null;
                        $decl = $declKey !== null ? ($this->constDeclarations[$declKey] ?? null) : null;
                        $this->localBindings[$varName] = [
                            'origin_kind' => 'class_const',
                            'origin_symbol' => 'self::'.$constName,
                            'origin_value' => $decl['value'] ?? null,
                            'origin_status' => $decl !== null ? 'resolved_in_file' : 'unresolved',
                            'origin_location' => $decl['location'] ?? $viaSpan,
                            'via_location' => $viaSpan,
                            'constant_name' => $constName,
                            'invalidated' => false,
                        ];

                        continue;
                    }

                    $configRef = $this->extractConfigAccess($rhs);
                    if ($configRef !== null) {
                        $lookup = $configRef['lookup_mode'] === 'qualified'
                            ? $this->catalog->lookupQualified($configRef['lookup_key'])
                            : $this->catalog->lookupByLeafKey($configRef['lookup_key']);
                        $entry = $lookup['entry'];
                        $this->localBindings[$varName] = [
                            'origin_kind' => $configRef['kind'],
                            'origin_symbol' => $configRef['symbol'],
                            'origin_value' => $entry !== null ? $entry['value'] : null,
                            'origin_status' => $entry !== null ? 'resolved_in_config' : 'unresolved',
                            'origin_location' => $entry !== null ? [
                                'file' => $entry['file'],
                                'start_line' => $entry['start_line'],
                                'end_line' => $entry['end_line'],
                                'start_offset' => $entry['start_offset'],
                                'end_offset' => $entry['end_offset'],
                            ] : $viaSpan,
                            'via_location' => $viaSpan,
                            'constant_name' => null,
                            'invalidated' => false,
                        ];
                    }
                }
            }

            /**
             * @param  'left'|'right'  $side
             */
            private function maybeRecordOperand(Expr $operand, string $operator, string $side, string $exprText): void
            {
                $span = $this->nodeSpan($operand);
                if ($span === null) {
                    return;
                }
                $scope = $this->callableStack[count($this->callableStack) - 1];

                // 1. Direct class constant (`self::CONST`)
                if ($operand instanceof ClassConstFetch
                    && $operand->class instanceof Name
                    && in_array(strtolower($operand->class->toString()), ['self', 'static'], true)
                    && $operand->name instanceof Identifier) {
                    $constName = $operand->name->toString();
                    $enclosingType = $this->typeStack !== [] ? $this->typeStack[count($this->typeStack) - 1] : null;
                    $classFqn = $enclosingType['fqn'] ?? null;
                    $declKey = $classFqn !== null ? $classFqn.'::'.$constName : null;
                    $decl = $declKey !== null ? ($this->constDeclarations[$declKey] ?? null) : null;

                    $this->candidates[] = new ComparisonCandidate(
                        file: $this->filePath,
                        startOffset: $span['start_offset'],
                        endOffset: $span['end_offset'],
                        startLine: $span['start_line'],
                        endLine: $span['end_line'],
                        matchKind: 'calc_direct',
                        originKind: 'class_const',
                        originSymbol: 'self::'.$constName,
                        originValue: $decl['value'] ?? null,
                        originStatus: $decl !== null ? 'resolved_in_file' : 'unresolved',
                        originLocation: $decl['location'] ?? $span,
                        originContentSha256: $this->contentSha256,
                        viaVariable: null,
                        viaLocation: null,
                        operator: $operator,
                        side: $side,
                        comparisonExpression: $exprText,
                        enclosingScope: $scope,
                        snapshot: $this->snapshot,
                        contentSha256: $this->contentSha256,
                        uncertaintyReason: 'static_calc_pattern_no_basis_doc',
                        constantName: $constName,
                    );

                    return;
                }

                // 2. 1-hop tracked local variable (`$yenPerHour = 1000; ... * $yenPerHour`)
                if ($operand instanceof Variable && is_string($operand->name)) {
                    $binding = $this->localBindings[$operand->name] ?? null;
                    if ($binding === null || $binding['invalidated']) {
                        return;
                    }
                    // G7 adapter requires via assignment span strictly preceding use span & inside method scope
                    if ($binding['via_location']['end_offset'] > $span['start_offset'] || ! str_starts_with($scope, 'method:')) {
                        return;
                    }
                    $this->candidates[] = new ComparisonCandidate(
                        file: $this->filePath,
                        startOffset: $span['start_offset'],
                        endOffset: $span['end_offset'],
                        startLine: $span['start_line'],
                        endLine: $span['end_line'],
                        matchKind: 'calc_var_hop',
                        originKind: $binding['origin_kind'],
                        originSymbol: $binding['origin_symbol'],
                        originValue: $binding['origin_value'],
                        originStatus: $binding['origin_status'],
                        originLocation: $binding['origin_location'],
                        originContentSha256: $this->contentSha256,
                        viaVariable: '$'.$operand->name,
                        viaLocation: $binding['via_location'],
                        operator: $operator,
                        side: $side,
                        comparisonExpression: $exprText,
                        enclosingScope: $scope,
                        snapshot: $this->snapshot,
                        contentSha256: $this->contentSha256,
                        uncertaintyReason: 'static_calc_pattern_no_basis_doc',
                        constantName: $binding['constant_name'],
                    );

                    return;
                }

                // 3. Inline config access
                $configRef = $this->extractConfigAccess($operand);
                if ($configRef !== null) {
                    $lookup = $configRef['lookup_mode'] === 'qualified'
                        ? $this->catalog->lookupQualified($configRef['lookup_key'])
                        : $this->catalog->lookupByLeafKey($configRef['lookup_key']);
                    $entry = $lookup['entry'];
                    $this->candidates[] = new ComparisonCandidate(
                        file: $this->filePath,
                        startOffset: $span['start_offset'],
                        endOffset: $span['end_offset'],
                        startLine: $span['start_line'],
                        endLine: $span['end_line'],
                        matchKind: 'calc_config_hop',
                        originKind: $configRef['kind'],
                        originSymbol: $configRef['symbol'],
                        originValue: $entry !== null ? $entry['value'] : null,
                        originStatus: $entry !== null ? 'resolved_in_config' : 'unresolved',
                        originLocation: $entry !== null ? [
                            'file' => $entry['file'],
                            'start_line' => $entry['start_line'],
                            'end_line' => $entry['end_line'],
                            'start_offset' => $entry['start_offset'],
                            'end_offset' => $entry['end_offset'],
                        ] : $span,
                        originContentSha256: $entry !== null ? $entry['content_sha256'] : $this->contentSha256,
                        viaVariable: null,
                        viaLocation: null,
                        operator: $operator,
                        side: $side,
                        comparisonExpression: $exprText,
                        enclosingScope: $scope,
                        snapshot: $this->snapshot,
                        contentSha256: $this->contentSha256,
                        uncertaintyReason: $entry !== null ? 'config_value_semantics_unconfirmed' : 'config_origin_unresolved',
                        constantName: null,
                    );

                    return;
                }

                // 4. Non-trivial numeric literal (e.g. `60`, `3600`, `1.1`)
                $literal = $this->numericLiteralInfo($operand, allowTrivial: false);
                if ($literal !== null) {
                    $this->candidates[] = new ComparisonCandidate(
                        file: $this->filePath,
                        startOffset: $span['start_offset'],
                        endOffset: $span['end_offset'],
                        startLine: $span['start_line'],
                        endLine: $span['end_line'],
                        matchKind: 'calc_literal',
                        originKind: $literal['kind'],
                        originSymbol: $literal['value'],
                        originValue: $literal['value'],
                        originStatus: 'inline_literal',
                        originLocation: $span,
                        originContentSha256: $this->contentSha256,
                        viaVariable: null,
                        viaLocation: null,
                        operator: $operator,
                        side: $side,
                        comparisonExpression: $exprText,
                        enclosingScope: $scope,
                        snapshot: $this->snapshot,
                        contentSha256: $this->contentSha256,
                        uncertaintyReason: 'inline_literal_role_unconfirmed',
                        constantName: null,
                    );
                }
            }

            private function isCalcOp(Node $node): bool
            {
                return $node instanceof Mul
                    || $node instanceof Div
                    || $node instanceof Mod
                    || $node instanceof Plus
                    || $node instanceof Minus;
            }

            /**
             * @return array{kind: 'literal_int'|'literal_decimal', value: string}|null
             */
            private function numericLiteralInfo(Expr $expr, bool $allowTrivial): ?array
            {
                $sign = '';
                while ($expr instanceof UnaryPlus || $expr instanceof UnaryMinus) {
                    if ($expr instanceof UnaryMinus) {
                        $sign = $sign === '-' ? '' : '-';
                    }
                    $expr = $expr->expr;
                }

                if ($expr instanceof Int_) {
                    $val = $sign.(string) $expr->value;
                    if (! $allowTrivial && in_array($expr->value, [0, 1], true)) {
                        return null;
                    }

                    return ['kind' => 'literal_int', 'value' => $val];
                }
                if ($expr instanceof Float_) {
                    $val = $sign.(string) $expr->value;
                    if (! $allowTrivial && ($expr->value === 0.0 || $expr->value === 1.0)) {
                        return null;
                    }

                    return ['kind' => 'literal_decimal', 'value' => $val];
                }

                return null;
            }

            /**
             * @return array{kind: 'config_array_key'|'config_call', symbol: string, lookup_mode: 'leaf'|'qualified', lookup_key: string}|null
             */
            private function extractConfigAccess(Expr $expr): ?array
            {
                if ($expr instanceof ArrayDimFetch
                    && $expr->var instanceof PropertyFetch
                    && $expr->var->var instanceof Variable
                    && $expr->var->var->name === 'this'
                    && $expr->var->name instanceof Identifier
                    && $expr->dim instanceof String_) {
                    $prop = $expr->var->name->toString();
                    $key = $expr->dim->value;

                    return [
                        'kind' => 'config_array_key',
                        'symbol' => '$this->'.$prop."['".$key."']",
                        'lookup_mode' => 'leaf',
                        'lookup_key' => $key,
                    ];
                }

                if ($expr instanceof FuncCall && $expr->name instanceof Name && strtolower($expr->name->toString()) === 'config') {
                    $arg = $expr->args[0]->value ?? null;
                    if ($arg instanceof String_ && $arg->value !== '') {
                        return [
                            'kind' => 'config_call',
                            'symbol' => "config('".$arg->value."')",
                            'lookup_mode' => 'qualified',
                            'lookup_key' => $arg->value,
                        ];
                    }
                }

                if ($expr instanceof StaticCall
                    && $expr->class instanceof Name
                    && strtolower($expr->class->getLast()) === 'config'
                    && $expr->name instanceof Identifier
                    && strtolower($expr->name->toString()) === 'get') {
                    $arg = $expr->args[0]->value ?? null;
                    if ($arg instanceof String_ && $arg->value !== '') {
                        return [
                            'kind' => 'config_call',
                            'symbol' => "Config::get('".$arg->value."')",
                            'lookup_mode' => 'qualified',
                            'lookup_key' => $arg->value,
                        ];
                    }
                }

                return null;
            }

            private function scalarPreview(Expr $expr): ?string
            {
                $lit = $this->numericLiteralInfo($expr, allowTrivial: true);
                if ($lit !== null) {
                    return $lit['value'];
                }
                if ($expr instanceof String_) {
                    return $expr->value;
                }

                return null;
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

                return trim(substr($this->source, $start, $end - $start + 1));
            }
        };

        $traverser = new NodeTraverser;
        $traverser->addVisitor($visitor);
        $traverser->traverse($ast);

        return $visitor->candidates;
    }
}
