<?php

declare(strict_types=1);

namespace App\MosaicCode\Precedents;

use App\MosaicCode\Candidate\ComparisonCandidate;
use PhpParser\Error as PhpParserError;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\BinaryOp\Mod;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\Cast;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Throw_ as ThrowExpr;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Break_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Continue_;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\While_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * 実際の PHP 原文 AST を解析し、比較方向の反転・変数経由・条件の分割・単純なメソッド呼出し
 * などの表現差を吸収した共通構造特徴（および未解析関係の明示リスト）を抽出する。
 *
 * - 評価例に合わせた業務名・具体値・個別ルールは持たない。
 * - 静的解析で追えない関係（外部オブジェクトのメソッド本体、未接続の bool 変数、
 *   再代入、呼出元効果不明の述語メソッドなど）は unresolved_relations に明示する。
 */
final class StructuralContextAnalyzer
{
    private readonly Parser $parser;

    private readonly NodeFinder $finder;

    /**
     * @var array<string, float>
     */
    private const WEIGHTS = [
        'cmp_dir:' => 1.8,
        'value_shape:' => 0.7,
        'origin_kind:' => 0.5,
        'match_kind:' => 0.25,
        'peer_shape:count_call' => 2.2,
        'peer_shape:clock_extract' => 2.4,
        'peer_shape:datetime_offset' => 1.8,
        'peer_shape:duration_call' => 2.0,
        'peer_shape:modulo_operand' => 2.5,
        'peer_shape:method_call' => 0.6,
        'peer_shape:var_or_prop' => 0.3,
        'expr_has_modulo' => 2.6,
        'expr_has_modulo_zero' => 2.6,
        'cond_split_via_bool_var' => 0.6,
        'cond_in_if' => 0.4,
        'cond_is_helper_predicate' => 0.6,
        'flow_compound_condition' => 0.5,
        'flow_in_loop' => 2.5,
        'flow_has_sleep_call' => 2.6,
        'effect_appends_list' => 2.1,
        'effect_guard_return' => 2.2,
        'effect_throws' => 1.9,
        'effect_loop_exit' => 1.6,
        'effect_sets_flag' => 0.9,
        'calc_op:' => 1.5,
        'calc_is_divisor' => 2.2,
        'calc_is_dividend' => 1.0,
        'calc_is_multiplier' => 1.5,
        'calc_is_additive_offset' => 1.3,
        'calc_is_rounding_result' => 1.8,
        'calc_is_decimal_factor' => 2.6,
        'calc_peer_is_duration' => 2.2,
        'calc_peer_is_count' => 1.6,
        'calc_peer_is_var_or_prop' => 0.9,
        'calc_is_div_by_duration' => 3.0,
        'calc_is_mul_after_div_duration' => 3.0,
        'calc_is_mul_decimal_factor' => 2.8,
        'calc_in_return' => 0.5,
        'calc_has_numeric_return_type' => 0.4,
        'mod_is_divisor' => 2.2,
        'mod_in_divisibility_check' => 2.4,
        'mod_in_validation_branch' => 2.9,
        'mod_in_periodic_action' => 2.9,
        'mod_in_value_expr' => 0.8,
    ];

    public function __construct(?Parser $parser = null)
    {
        $this->parser = $parser ?? (new ParserFactory)->createForNewestSupportedVersion();
        $this->finder = new NodeFinder;
    }

    /**
     * @param  list<ComparisonCandidate>  $candidates
     * @return array<int, array{features: array<string, float>, unresolved_relations: list<string>, canonical_form: string}>
     */
    public function analyzeSource(string $source, array $candidates): array
    {
        if ($candidates === []) {
            return [];
        }

        try {
            $ast = $this->parser->parse($source);
        } catch (PhpParserError) {
            $fallback = [];
            foreach ($candidates as $idx => $cand) {
                $fallback[$idx] = [
                    'features' => $this->minimalFeatures($cand),
                    'unresolved_relations' => ['ast_parse_failed'],
                    'canonical_form' => 'unresolved_ast',
                ];
            }

            return $fallback;
        }

        if ($ast === null) {
            return [];
        }

        // Index same-class methods (1-hop intra-class helper inspection)
        /** @var array<string, ClassMethod> $classMethods */
        $classMethods = [];
        foreach ($this->finder->findInstanceOf($ast, Class_::class) as $class) {
            foreach ($class->getMethods() as $method) {
                $classMethods[$method->name->toString()] = $method;
            }
        }

        // Build parent map for upward control-flow traversal
        $parentVisitor = new class extends NodeVisitorAbstract
        {
            /** @var list<Node> */
            private array $stack = [];

            /** @var array<int, Node> */
            public array $parents = [];

            public function enterNode(Node $node): ?int
            {
                if ($this->stack !== []) {
                    $this->parents[spl_object_id($node)] = $this->stack[count($this->stack) - 1];
                }
                $this->stack[] = $node;

                return null;
            }

            public function leaveNode(Node $node): ?int
            {
                array_pop($this->stack);

                return null;
            }
        };
        $traverser = new NodeTraverser;
        $traverser->addVisitor($parentVisitor);
        $traverser->traverse($ast);
        $parents = $parentVisitor->parents;

        $comparisons = $this->finder->findInstanceOf($ast, BinaryOp::class);

        $results = [];
        foreach ($candidates as $idx => $cand) {
            $results[$idx] = $this->analyzeCandidate($cand, $comparisons, $parents, $classMethods);
        }

        return $results;
    }

    /**
     * @param  list<BinaryOp>  $comparisons
     * @param  array<int, Node>  $parents
     * @param  array<string, ClassMethod>  $classMethods
     * @return array{features: array<string, float>, unresolved_relations: list<string>, canonical_form: string}
     */
    private function analyzeCandidate(
        ComparisonCandidate $cand,
        array $comparisons,
        array $parents,
        array $classMethods,
    ): array {
        $features = [];
        $unresolved = [];

        $this->add($features, 'origin_kind:'.$cand->originKind);
        $this->add($features, 'match_kind:'.$cand->matchKind);
        $this->add($features, 'value_shape:'.$this->valueShape($cand->originValue));

        if ($cand->originStatus === 'unresolved') {
            $unresolved[] = 'origin_unresolved';
        }

        // Branch 1: Arithmetic calculation candidate (`*` / `/` / `+` / `-` / `%`)
        if (str_starts_with($cand->matchKind, 'calc_') || in_array($cand->operator, ['*', '/', '+', '-', '%'], true)) {
            return $this->analyzeCalculationCandidate($cand, $comparisons, $parents, $classMethods, $features, $unresolved);
        }

        $cmpNode = $this->findCoveringComparison($cand, $comparisons);
        $negated = false;
        if ($cmpNode !== null) {
            $parent = $parents[spl_object_id($cmpNode)] ?? null;
            if ($parent instanceof BooleanNot) {
                $negated = true;
            }
        }

        // Canonical comparison direction (invariant to LHS/RHS reversal!)
        $isMod = $cand->operator === '%' || str_contains($cand->comparisonExpression, '%');
        if ($cmpNode !== null && ($cmpNode->left instanceof Mod || $cmpNode->right instanceof Mod)) {
            $isMod = true;
        }
        $canonDir = $this->canonicalDirection($cand->operator, $cand->side, $isMod, $negated);
        $this->add($features, 'cmp_dir:'.$canonDir);

        if ($isMod) {
            $this->add($features, 'expr_has_modulo');
            if (preg_match('/(?:===|!==|==|!=)\s*0\b/', $cand->comparisonExpression) === 1
                || preg_match('/\b0\s*(?:===|!==|==|!=)/', $cand->comparisonExpression) === 1) {
                $this->add($features, 'expr_has_modulo_zero');
            }
        }

        // Peer operand AST inspection (including 1-hop intra-class helper methods)
        if ($cmpNode !== null) {
            $peer = $cand->side === 'left' ? $cmpNode->right : $cmpNode->left;
            $this->analyzePeerOperand($peer, $classMethods, $features, $unresolved);

            // Walk parent chain for control flow, split bool vars, loops, and branch effects
            $this->analyzeControlFlow($cmpNode, $parents, $features, $unresolved);
        } else {
            $unresolved[] = 'comparison_ast_node_not_found';
        }

        $unresolved = array_values(array_unique($unresolved));
        ksort($features, SORT_STRING);

        $canonicalParts = ["cmp_dir:{$canonDir}"];
        foreach (['peer_shape:count_call', 'peer_shape:clock_extract', 'peer_shape:datetime_offset', 'peer_shape:duration_call', 'expr_has_modulo', 'flow_in_loop', 'flow_has_sleep_call', 'effect_appends_list', 'effect_guard_return', 'effect_throws', 'effect_sets_flag'] as $key) {
            if (isset($features[$key])) {
                $canonicalParts[] = $key;
            }
        }
        $canonicalParts[] = 'value_shape:'.$this->valueShape($cand->originValue);

        return [
            'features' => $features,
            'unresolved_relations' => $unresolved,
            'canonical_form' => implode(' | ', array_slice($canonicalParts, 0, 5)),
        ];
    }

    /**
     * 計算式（`*` / `/` / `+` / `-`）ノードの AST 構造特徴を抽出する。
     * 同じ `60` でも「duration の除算 (`minutes() / 60`) → 換算係数」と
     * 「単価・倍率としての乗算 (`$qty * 60` / `(d / k) * $rate`)」を構造で区別する。
     *
     * @param  list<BinaryOp>  $binaryOps
     * @param  array<int, Node>  $parents
     * @param  array<string, ClassMethod>  $classMethods
     * @param  array<string, float>  $features
     * @param  list<string>  $unresolved
     * @return array{features: array<string, float>, unresolved_relations: list<string>, canonical_form: string}
     */
    private function analyzeCalculationCandidate(
        ComparisonCandidate $cand,
        array $binaryOps,
        array $parents,
        array $classMethods,
        array &$features,
        array &$unresolved,
    ): array {
        $opKey = match ($cand->operator) {
            '*' => 'mul',
            '/' => 'div',
            '%' => 'mod',
            '+' => 'add',
            '-' => 'sub',
            default => 'other',
        };
        $this->add($features, "calc_op:{$opKey}");

        if ($opKey === 'mod') {
            return $this->analyzeModuloCandidate($cand, $binaryOps, $parents, $classMethods, $features, $unresolved);
        }

        $valueShape = $this->valueShape($cand->originValue);
        if ($valueShape === 'decimal') {
            $this->add($features, 'calc_is_decimal_factor');
        }

        if ($opKey === 'div') {
            $this->add($features, $cand->side === 'right' ? 'calc_is_divisor' : 'calc_is_dividend');
        } elseif ($opKey === 'mul') {
            $this->add($features, 'calc_is_multiplier');
            if ($valueShape === 'decimal') {
                $this->add($features, 'calc_is_mul_decimal_factor');
            }
        } elseif ($opKey === 'add' || $opKey === 'sub') {
            $this->add($features, 'calc_is_additive_offset');
        }

        $calcNode = $this->findCoveringComparison($cand, $binaryOps);
        if ($calcNode !== null) {
            $peer = $cand->side === 'left' ? $calcNode->right : $calcNode->left;
            $peerHasDuration = $this->subtreeContainsDurationCall($peer, $classMethods);
            $peerHasCount = $this->subtreeContainsCountCall($peer, $classMethods);
            $peerHasDiv = $peer instanceof BinaryOp\Div
                || $this->finder->findInstanceOf($peer, BinaryOp\Div::class) !== [];

            if ($peerHasDuration) {
                $this->add($features, 'calc_peer_is_duration');
            }
            if ($peerHasCount) {
                $this->add($features, 'calc_peer_is_count');
            }
            if ($peer instanceof Variable || $peer instanceof Expr\PropertyFetch) {
                $this->add($features, 'calc_peer_is_var_or_prop');
            }

            // Key structural disambiguators (value- & business-name-agnostic!)
            if ($opKey === 'div' && $cand->side === 'right' && $peerHasDuration) {
                $this->add($features, 'calc_is_div_by_duration');
            }
            if ($opKey === 'mul' && $peerHasDiv && $peerHasDuration) {
                $this->add($features, 'calc_is_mul_after_div_duration');
            }

            // Detect unresolved external method calls in peer operand
            foreach ($this->finder->findInstanceOf($peer, MethodCall::class) as $mc) {
                if (! $mc->name instanceof Identifier) {
                    $unresolved[] = 'dynamic_call_unresolved';

                    continue;
                }
                $mName = strtolower($mc->name->toString());
                $isKnownDuration = in_array($mName, ['minutes', 'hours', 'seconds', 'days', 'diff', 'gettimestamp'], true);
                $isThisCall = $mc->var instanceof Variable && $mc->var->name === 'this' && isset($classMethods[$mc->name->toString()]);
                if (! $isKnownDuration && ! $isThisCall) {
                    $unresolved[] = 'peer_method_body_unresolved';
                }
            }

            // Walk upward for rounding (`ceil`/`floor`/`round`), `return`, and method return type
            $curr = $calcNode;
            while (isset($parents[spl_object_id($curr)])) {
                $p = $parents[spl_object_id($curr)];
                if ($p instanceof FuncCall && $p->name instanceof Name
                    && in_array(strtolower($p->name->getLast()), ['ceil', 'floor', 'round'], true)) {
                    $this->add($features, 'calc_is_rounding_result');
                } elseif ($p instanceof Return_) {
                    $this->add($features, 'calc_in_return');
                } elseif ($p instanceof ClassMethod || $p instanceof Function_) {
                    if ($p->returnType instanceof Identifier
                        && in_array(strtolower($p->returnType->toString()), ['int', 'float'], true)) {
                        $this->add($features, 'calc_has_numeric_return_type');
                    }
                    break;
                }
                $curr = $p;
            }
        } else {
            $unresolved[] = 'comparison_ast_node_not_found';
        }

        $unresolved = array_values(array_unique($unresolved));
        ksort($features, SORT_STRING);

        $canonicalParts = ["calc_op:{$opKey}"];
        foreach ([
            'calc_is_div_by_duration',
            'calc_is_mul_after_div_duration',
            'calc_is_mul_decimal_factor',
            'calc_is_divisor',
            'calc_is_multiplier',
            'calc_peer_is_duration',
            'calc_is_rounding_result',
        ] as $k) {
            if (isset($features[$k])) {
                $canonicalParts[] = $k;
            }
        }
        $canonicalParts[] = "value_shape:{$valueShape}";

        return [
            'features' => $features,
            'unresolved_relations' => $unresolved,
            'canonical_form' => implode(' | ', array_slice($canonicalParts, 0, 5)),
        ];
    }

    /**
     * `%`（剰余・刻み幅・周期処理）ノードの AST 構造特徴を抽出する。
     * - 検証分岐（$errors[] = / throw）内の割り切れ判定 → 業務上の刻み・単位（step_unit）寄り
     * - ループ内の周期処理（sleep/usleep/continue/break/早期リターン） → 技術的ガード（technical_guard）寄り
     * - 単純代入・バケット計算のみ／分岐効果不明 → unknown を維持
     *
     * @param  list<BinaryOp>  $binaryOps
     * @param  array<int, Node>  $parents
     * @param  array<string, ClassMethod>  $classMethods
     * @param  array<string, float>  $features
     * @param  list<string>  $unresolved
     * @return array{features: array<string, float>, unresolved_relations: list<string>, canonical_form: string}
     */
    private function analyzeModuloCandidate(
        ComparisonCandidate $cand,
        array $binaryOps,
        array $parents,
        array $classMethods,
        array &$features,
        array &$unresolved,
    ): array {
        $valueShape = $this->valueShape($cand->originValue);
        $this->add($features, 'expr_has_modulo');
        if ($cand->side === 'right') {
            $this->add($features, 'mod_is_divisor');
        }

        $modNode = $this->findCoveringComparison($cand, $binaryOps);
        if ($modNode !== null) {
            $peer = $cand->side === 'left' ? $modNode->right : $modNode->left;
            if ($this->subtreeContainsDurationCall($peer, $classMethods)) {
                $this->add($features, 'calc_peer_is_duration');
            }
            if ($this->subtreeContainsCountCall($peer, $classMethods)) {
                $this->add($features, 'calc_peer_is_count');
            }

            $parent = $parents[spl_object_id($modNode)] ?? null;
            if ($parent instanceof BinaryOp\Identical
                || $parent instanceof BinaryOp\NotIdentical
                || $parent instanceof BinaryOp\Equal
                || $parent instanceof BinaryOp\NotEqual) {
                $other = $parent->left === $modNode ? $parent->right : $parent->left;
                if ($other instanceof Node\Scalar\Int_ && $other->value === 0) {
                    $this->add($features, 'mod_in_divisibility_check');
                    $this->add($features, 'expr_has_modulo_zero');
                }
            }

            $enclosingIf = null;
            $inLoop = false;
            $loopNode = null;
            $inReturn = false;
            $inAssign = false;
            $curr = $modNode;
            while (isset($parents[spl_object_id($curr)])) {
                $p = $parents[spl_object_id($curr)];
                if ($p instanceof If_ && $enclosingIf === null) {
                    $enclosingIf = $p;
                } elseif ($p instanceof While_ || $p instanceof Do_ || $p instanceof For_ || $p instanceof Foreach_) {
                    $inLoop = true;
                    $loopNode ??= $p;
                } elseif ($p instanceof Return_) {
                    $inReturn = true;
                } elseif ($p instanceof Assign) {
                    $inAssign = true;
                } elseif ($p instanceof ClassMethod || $p instanceof Function_) {
                    break;
                }
                $curr = $p;
            }

            if ($inLoop) {
                $this->add($features, 'flow_in_loop');
                if ($this->containsSleepCall($loopNode->stmts)) {
                    $this->add($features, 'flow_has_sleep_call');
                }
            }

            if ($enclosingIf !== null) {
                $this->add($features, 'cond_in_if');
                $this->analyzeBranchEffect($enclosingIf->stmts, $features);

                if (isset($features['effect_appends_list']) || isset($features['effect_throws'])) {
                    $this->add($features, 'mod_in_validation_branch');
                } elseif ($inLoop && (
                    isset($features['effect_loop_exit'])
                    || isset($features['effect_guard_return'])
                    || isset($features['flow_has_sleep_call'])
                )) {
                    $this->add($features, 'mod_in_periodic_action');
                }
            } elseif ($inReturn || $inAssign) {
                $this->add($features, 'mod_in_value_expr');
            }
        } else {
            $unresolved[] = 'comparison_ast_node_not_found';
        }

        $unresolved = array_values(array_unique($unresolved));
        ksort($features, SORT_STRING);

        $canonicalParts = ['calc_op:mod'];
        foreach ([
            'mod_in_validation_branch',
            'mod_in_periodic_action',
            'mod_in_divisibility_check',
            'flow_in_loop',
            'effect_appends_list',
            'effect_throws',
            'effect_sets_flag',
            'mod_in_value_expr',
        ] as $k) {
            if (isset($features[$k])) {
                $canonicalParts[] = $k;
            }
        }
        $canonicalParts[] = "value_shape:{$valueShape}";

        return [
            'features' => $features,
            'unresolved_relations' => $unresolved,
            'canonical_form' => implode(' | ', array_slice($canonicalParts, 0, 5)),
        ];
    }

    /**
     * @param  array<string, ClassMethod>  $classMethods
     */
    private function subtreeContainsDurationCall(Node $node, array $classMethods): bool
    {
        foreach ($this->finder->findInstanceOf($node, MethodCall::class) as $mc) {
            if (! $mc->name instanceof Identifier) {
                continue;
            }
            $name = strtolower($mc->name->toString());
            if (in_array($name, ['minutes', 'hours', 'seconds', 'days', 'diff', 'gettimestamp'], true)) {
                return true;
            }
            if ($mc->var instanceof Variable && $mc->var->name === 'this' && isset($classMethods[$mc->name->toString()])) {
                $body = $classMethods[$mc->name->toString()]->stmts ?? [];
                foreach ($this->finder->findInstanceOf($body, MethodCall::class) as $inner) {
                    if ($inner->name instanceof Identifier && in_array(strtolower($inner->name->toString()), ['minutes', 'hours', 'seconds', 'days', 'diff', 'gettimestamp'], true)) {
                        return true;
                    }
                }
            }
        }
        foreach ($this->finder->findInstanceOf($node, FuncCall::class) as $fc) {
            if ($fc->name instanceof Name && in_array(strtolower($fc->name->getLast()), ['time', 'microtime'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, ClassMethod>  $classMethods
     */
    private function subtreeContainsCountCall(Node $node, array $classMethods): bool
    {
        foreach ($this->finder->findInstanceOf($node, FuncCall::class) as $fc) {
            if ($fc->name instanceof Name && in_array(strtolower($fc->name->getLast()), ['count', 'sizeof', 'strlen', 'mb_strlen'], true)) {
                return true;
            }
        }
        foreach ($this->finder->findInstanceOf($node, MethodCall::class) as $mc) {
            if ($mc->name instanceof Identifier && $mc->var instanceof Variable && $mc->var->name === 'this' && isset($classMethods[$mc->name->toString()])) {
                $body = $classMethods[$mc->name->toString()]->stmts ?? [];
                foreach ($this->finder->findInstanceOf($body, FuncCall::class) as $inner) {
                    if ($inner->name instanceof Name && in_array(strtolower($inner->name->getLast()), ['count', 'sizeof', 'strlen', 'mb_strlen'], true)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, ClassMethod>  $classMethods
     * @param  array<string, float>  $features
     * @param  list<string>  $unresolved
     */
    private function analyzePeerOperand(
        Expr $peer,
        array $classMethods,
        array &$features,
        array &$unresolved,
    ): void {
        while ($peer instanceof Cast) {
            $peer = $peer->expr;
        }

        if ($peer instanceof Mod) {
            $this->add($features, 'peer_shape:modulo_operand');
            $this->analyzePeerOperand($peer->left, $classMethods, $features, $unresolved);

            return;
        }

        if ($peer instanceof FuncCall) {
            if (! $peer->name instanceof Name) {
                $unresolved[] = 'dynamic_call_unresolved';

                return;
            }
            $fn = strtolower($peer->name->getLast());
            if (in_array($fn, ['count', 'sizeof', 'strlen', 'mb_strlen', 'array_count_values'], true)) {
                $this->add($features, 'peer_shape:count_call');
            } elseif (in_array($fn, ['time', 'microtime'], true)) {
                $this->add($features, 'peer_shape:duration_call');
            } else {
                $this->add($features, 'peer_shape:method_call');
                $unresolved[] = 'peer_method_body_unresolved';
            }

            return;
        }

        if ($peer instanceof MethodCall || $peer instanceof NullsafeMethodCall || $peer instanceof StaticCall) {
            $this->add($features, 'peer_shape:method_call');
            if (! $peer->name instanceof Identifier) {
                $unresolved[] = 'dynamic_call_unresolved';

                return;
            }
            $methodName = $peer->name->toString();
            $lower = strtolower($methodName);

            // Standard PHP DateTime/Clock shape cues (domain-agnostic!)
            if ($lower === 'format') {
                $fmtArg = $peer->args[0]->value ?? null;
                if ($fmtArg instanceof String_ && preg_match('/\A(?:G|H|i|H:i|H:i:s|G:i)\z/', $fmtArg->value) === 1) {
                    $this->add($features, 'peer_shape:clock_extract');

                    return;
                }
            }
            if (in_array($lower, ['modify', 'add', 'sub', 'adddays', 'subdays', 'addhours', 'subhours', 'addminutes', 'subminutes'], true)) {
                $this->add($features, 'peer_shape:datetime_offset');

                return;
            }
            if (in_array($lower, ['diff', 'gettimestamp', 'minutes', 'hours', 'seconds', 'days'], true)) {
                $this->add($features, 'peer_shape:duration_call');

                return;
            }

            // 1-hop intra-class helper inspection (`$this->activeCount()`)
            $isThisCall = $peer instanceof MethodCall && $peer->var instanceof Variable && $peer->var->name === 'this';
            $isSelfCall = $peer instanceof StaticCall && $peer->class instanceof Name && in_array(strtolower($peer->class->toString()), ['self', 'static'], true);
            if (($isThisCall || $isSelfCall) && isset($classMethods[$methodName])) {
                $this->inspectHelperMethodBody($classMethods[$methodName], $features, $unresolved);

                return;
            }

            // External object / unknown callee body cannot be statically resolved in this file
            $unresolved[] = 'peer_method_body_unresolved';

            return;
        }

        if ($peer instanceof Variable || $peer instanceof Expr\PropertyFetch || $peer instanceof ArrayDimFetch) {
            $this->add($features, 'peer_shape:var_or_prop');
        }
    }

    /**
     * 1-hop intra-class helper method body inspection (domain-agnostic syntax only).
     *
     * @param  array<string, float>  $features
     * @param  list<string>  $unresolved
     */
    private function inspectHelperMethodBody(ClassMethod $method, array &$features, array &$unresolved): void
    {
        $stmts = $method->stmts ?? [];
        if ($stmts === []) {
            $unresolved[] = 'peer_method_body_unresolved';

            return;
        }
        $foundCount = false;
        $foundClock = false;
        $foundDuration = false;

        foreach ($this->finder->findInstanceOf($stmts, FuncCall::class) as $call) {
            if ($call->name instanceof Name && in_array(strtolower($call->name->getLast()), ['count', 'sizeof', 'strlen', 'mb_strlen'], true)) {
                $foundCount = true;
            }
        }
        foreach ($this->finder->findInstanceOf($stmts, MethodCall::class) as $call) {
            if ($call->name instanceof Identifier) {
                $name = strtolower($call->name->toString());
                if ($name === 'format') {
                    $arg = $call->args[0]->value ?? null;
                    if ($arg instanceof String_ && preg_match('/\A(?:G|H|i|H:i|H:i:s|G:i)\z/', $arg->value) === 1) {
                        $foundClock = true;
                    }
                } elseif (in_array($name, ['diff', 'gettimestamp', 'minutes', 'hours', 'seconds', 'days'], true)) {
                    $foundDuration = true;
                }
            }
        }

        if ($foundCount) {
            $this->add($features, 'peer_shape:count_call');
        }
        if ($foundClock) {
            $this->add($features, 'peer_shape:clock_extract');
        }
        if ($foundDuration) {
            $this->add($features, 'peer_shape:duration_call');
        }
        if (! $foundCount && ! $foundClock && ! $foundDuration) {
            $unresolved[] = 'peer_method_body_unresolved';
        }
    }

    /**
     * Walk AST parent chain from comparison node to extract:
     * - loops & sleep calls
     * - compound boolean conditions (`&&` / `||`)
     * - split boolean variable (`$over = $x >= self::X; if ($over) { ... }`)
     * - branch effects (`$arr[] = ...`, `return false|null`, `throw`, `break`/`continue`, scalar flag set)
     *
     * @param  array<int, Node>  $parents
     * @param  array<string, float>  $features
     * @param  list<string>  $unresolved
     */
    private function analyzeControlFlow(
        BinaryOp $cmpNode,
        array $parents,
        array &$features,
        array &$unresolved,
    ): void {
        $enclosingIf = null;
        $enclosingMethod = null;
        $enclosingAssign = null;
        $inLoop = false;
        $inReturn = false;
        $compound = false;
        $loopNode = null;

        $curr = $cmpNode;
        while (isset($parents[spl_object_id($curr)])) {
            $p = $parents[spl_object_id($curr)];
            if ($p instanceof BooleanAnd || $p instanceof BooleanOr || $p instanceof LogicalAnd || $p instanceof LogicalOr) {
                $compound = true;
            } elseif ($p instanceof If_ && $enclosingIf === null) {
                $enclosingIf = $p;
            } elseif ($p instanceof Assign && $enclosingAssign === null) {
                $enclosingAssign = $p;
            } elseif ($p instanceof Return_) {
                $inReturn = true;
            } elseif ($p instanceof While_ || $p instanceof Do_ || $p instanceof For_ || $p instanceof Foreach_) {
                $inLoop = true;
                $loopNode ??= $p;
            } elseif ($p instanceof ClassMethod || $p instanceof Function_) {
                $enclosingMethod = $p;
                break;
            }
            $curr = $p;
        }

        if ($compound) {
            $this->add($features, 'flow_compound_condition');
        }
        if ($inLoop) {
            $this->add($features, 'flow_in_loop');
            if ($this->containsSleepCall($loopNode->stmts)) {
                $this->add($features, 'flow_has_sleep_call');
            }
        }

        // Case 1: Condition split via local boolean variable (`$flag = <cmp>; ... if ($flag) { ... }`)
        if ($enclosingIf === null && $enclosingAssign !== null && $enclosingAssign->var instanceof Variable && is_string($enclosingAssign->var->name) && $enclosingMethod !== null) {
            $flagName = $enclosingAssign->var->name;
            $this->add($features, 'cond_split_via_bool_var');
            $consumer = $this->findBoolVarIfConsumer($enclosingMethod, $enclosingAssign, $flagName, $unresolved);
            if ($consumer !== null) {
                $enclosingIf = $consumer;
            } else {
                $unresolved[] = 'bool_var_consumer_not_found';
            }
        }

        if ($enclosingIf !== null) {
            $this->add($features, 'cond_in_if');
            $this->analyzeBranchEffect($enclosingIf->stmts, $features);

            return;
        }

        if ($inReturn) {
            $this->add($features, 'cond_is_helper_predicate');
            $unresolved[] = 'helper_caller_effect_unresolved';
        }
    }

    /**
     * @param  list<string>  $unresolved
     */
    private function findBoolVarIfConsumer(
        ClassMethod|Function_ $method,
        Assign $assignNode,
        string $flagName,
        array &$unresolved,
    ): ?If_ {
        $stmts = $method->stmts ?? [];
        $assignLine = $assignNode->getStartLine();

        foreach ($stmts as $stmt) {
            if ($stmt->getStartLine() <= $assignLine) {
                continue;
            }
            if ($stmt instanceof Stmt\Expression && $stmt->expr instanceof Assign
                && $stmt->expr->var instanceof Variable && $stmt->expr->var->name === $flagName) {
                $unresolved[] = 'bool_var_reassigned';

                return null;
            }
            if ($stmt instanceof If_) {
                foreach ($this->finder->findInstanceOf($stmt->cond, Variable::class) as $v) {
                    if ($v->name === $flagName) {
                        return $stmt;
                    }
                }
            }
        }

        return null;
    }

    /**
     * @param  array<Stmt>  $stmts
     * @param  array<string, float>  $features
     */
    private function analyzeBranchEffect(array $stmts, array &$features): void
    {
        $hasSpecific = false;

        // Error / validation list append: `$arr[] = ...`
        foreach ($this->finder->findInstanceOf($stmts, Assign::class) as $assign) {
            if ($assign->var instanceof ArrayDimFetch && $assign->var->dim === null) {
                $this->add($features, 'effect_appends_list');
                $hasSpecific = true;
                break;
            }
        }

        // Guard early return: `return false;` / `return null;` / `return true;`
        foreach ($this->finder->findInstanceOf($stmts, Return_::class) as $ret) {
            if ($ret->expr instanceof Expr\ConstFetch) {
                $name = strtolower($ret->expr->name->toString());
                if (in_array($name, ['false', 'null', 'true'], true)) {
                    $this->add($features, 'effect_guard_return');
                    $hasSpecific = true;
                    break;
                }
            }
        }

        // Exception throw (nikic/php-parser v5 represents throw as Expr\Throw_)
        if ($this->finder->findInstanceOf($stmts, ThrowExpr::class) !== []) {
            $this->add($features, 'effect_throws');
            $hasSpecific = true;
        }

        // Loop exit
        if ($this->finder->findInstanceOf($stmts, Break_::class) !== []
            || $this->finder->findInstanceOf($stmts, Continue_::class) !== []) {
            $this->add($features, 'effect_loop_exit');
            $hasSpecific = true;
        }

        if ($this->containsSleepCall($stmts)) {
            $this->add($features, 'flow_has_sleep_call');
        }

        // Weak/generic flag assignment only
        if (! $hasSpecific && $this->finder->findInstanceOf($stmts, Assign::class) !== []) {
            $this->add($features, 'effect_sets_flag');
        }
    }

    /**
     * @param  array<Stmt>  $stmts
     */
    private function containsSleepCall(array $stmts): bool
    {
        foreach ($this->finder->findInstanceOf($stmts, FuncCall::class) as $call) {
            if ($call->name instanceof Name && in_array(strtolower($call->name->getLast()), ['sleep', 'usleep', 'time_nanosleep'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<BinaryOp>  $comparisons
     */
    private function findCoveringComparison(ComparisonCandidate $cand, array $comparisons): ?BinaryOp
    {
        $best = null;
        $bestSpan = PHP_INT_MAX;
        foreach ($comparisons as $cmp) {
            $start = $cmp->getStartFilePos();
            $end = $cmp->getEndFilePos() + 1;
            if ($start <= $cand->startOffset && $end >= $cand->endOffset) {
                $span = $end - $start;
                if ($span < $bestSpan) {
                    $best = $cmp;
                    $bestSpan = $span;
                }
            }
        }

        return $best;
    }

    /**
     * Normalize comparison direction so reversed expressions share the EXACT same canonical key:
     * - `$x >= T` (side=right, op='>=')  ===  `T <= $x` (side=left, op='<=')  => `at_or_above_threshold`
     * - `$x > T`  (side=right, op='>')   ===  `T < $x`  (side=left, op='<')   => `above_threshold`
     * - `$x < T`  (side=right, op='<')   ===  `T > $x`  (side=left, op='>')   => `below_threshold`
     * - `$x <= T` (side=right, op='<=')  ===  `T >= $x` (side=left, op='>=')  => `at_or_below_threshold`
     */
    private function canonicalDirection(string $operator, string $side, bool $isMod, bool $negated): string
    {
        if ($isMod) {
            return 'modulo_check';
        }
        $op = trim($operator);
        if ($side === 'left') {
            $op = match ($op) {
                '<' => '>',
                '<=' => '>=',
                '>' => '<',
                '>=' => '<=',
                default => $op,
            };
        }
        if ($negated) {
            $op = match ($op) {
                '<' => '>=',
                '<=' => '>',
                '>' => '<=',
                '>=' => '<',
                '===' => '!==',
                '!==' => '===',
                '==' => '!=',
                '!=' => '==',
                default => $op,
            };
        }

        return match ($op) {
            '>=' => 'at_or_above_threshold',
            '>' => 'above_threshold',
            '<=' => 'at_or_below_threshold',
            '<' => 'below_threshold',
            '===', '==' => 'equal_to_threshold',
            '!==', '!=' => 'not_equal_to_threshold',
            default => 'other',
        };
    }

    /**
     * @return array<string, float>
     */
    private function minimalFeatures(ComparisonCandidate $cand): array
    {
        $features = [];
        $this->add($features, 'origin_kind:'.$cand->originKind);
        $this->add($features, 'match_kind:'.$cand->matchKind);
        $this->add($features, 'value_shape:'.$this->valueShape($cand->originValue));
        $this->add($features, 'cmp_dir:'.$this->canonicalDirection($cand->operator, $cand->side, $cand->operator === '%', false));
        ksort($features, SORT_STRING);

        return $features;
    }

    /**
     * @param  array<string, float>  $features
     */
    private function add(array &$features, string $key): void
    {
        foreach (self::WEIGHTS as $prefix => $weight) {
            if ($key === $prefix || (str_ends_with($prefix, ':') && str_starts_with($key, $prefix))) {
                $features[$key] = $weight;

                return;
            }
        }
        $features[$key] = 1.0;
    }

    private function valueShape(mixed $value): string
    {
        if ($value === null || $value === '') {
            return 'unknown';
        }
        $str = trim((string) $value);
        if (preg_match('/\A\d{1,2}:\d{2}(?::\d{2})?\z/', $str) === 1) {
            return 'clock_time';
        }
        if (preg_match('/\A\d{4}-\d{2}-\d{2}/', $str) === 1) {
            return 'iso_date';
        }
        if ($str === '0' || $str === '0.0') {
            return 'zero';
        }
        if (preg_match('/\A-[1-9]\d*\z/', $str) === 1) {
            return 'negative_int';
        }
        if (preg_match('/\A\d+\z/', $str) === 1) {
            return 'positive_int';
        }
        if (preg_match('/\A-?\d+\.\d+\z/', $str) === 1) {
            return 'decimal';
        }

        return 'other';
    }
}
