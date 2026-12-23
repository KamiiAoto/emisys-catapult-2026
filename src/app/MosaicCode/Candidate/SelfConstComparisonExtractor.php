<?php

declare(strict_types=1);

namespace App\MosaicCode\Candidate;

use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\SnapshotId;
use PhpParser\Error as PhpParserError;
use PhpParser\Node;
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
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use RuntimeException;

/**
 * Minimal G3 candidate extractor for direct `self::CONSTANT` comparisons in PHP code.
 *
 * Accepts only the source file path, raw PHP source, and an optional SnapshotId.
 * Does not accept KARI markers or ground-truth locations, and does not resolve
 * constant declarations, track variables, or confirm tentative specifications.
 */
final class SelfConstComparisonExtractor
{
    private readonly Parser $parser;

    public function __construct(?Parser $parser = null)
    {
        $this->parser = $parser ?? (new ParserFactory)->createForNewestSupportedVersion();
    }

    /**
     * Extract review candidates where `self::CONSTANT` appears directly on the left
     * or right side of a comparison operator (`==`, `!=`, `===`, `!==`, `<`, `<=`,
     * `>`, `>=`, `<=>`).
     *
     * @return list<SelfConstComparisonCandidate>
     */
    public function extractFromSource(
        string $filePath,
        string $source,
        ?SnapshotId $snapshot = null,
    ): array {
        $normalizedPath = GraphInput::relativePath($filePath, 'filePath');
        $contentSha256 = hash('sha256', $source);

        try {
            $ast = $this->parser->parse($source);
        } catch (PhpParserError $e) {
            throw new RuntimeException("Failed to parse '{$normalizedPath}': {$e->getMessage()}", 0, $e);
        }

        if ($ast === null) {
            throw new RuntimeException("Parser returned null AST for '{$normalizedPath}'.");
        }

        $visitor = new class($normalizedPath, $snapshot, $contentSha256) extends NodeVisitorAbstract
        {
            private string $namespace = '';

            /** @var list<array{kind: string, fqn: ?string}> */
            private array $typeStack = [];

            /** @var list<string> */
            private array $callableStack = [];

            /** @var list<SelfConstComparisonCandidate> */
            public array $candidates = [];

            public function __construct(
                private readonly string $filePath,
                private readonly ?SnapshotId $snapshot,
                private readonly string $contentSha256,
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

                if ($node instanceof ClassMethod) {
                    $enclosingType = $this->typeStack !== [] ? $this->typeStack[count($this->typeStack) - 1] : null;
                    $methodName = $node->name->toString();
                    $this->callableStack[] = ($enclosingType !== null && $enclosingType['fqn'] !== null)
                        ? "method:{$enclosingType['fqn']}::{$methodName}"
                        : "method:<anonymous>::{$methodName}";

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
                    $this->maybeRecord($node->left, $operator, 'left');
                    $this->maybeRecord($node->right, $operator, 'right');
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
                if (! $node instanceof ClassConstFetch) {
                    return false;
                }

                if (! $node->class instanceof Name || strtolower($node->class->toString()) !== 'self') {
                    return false;
                }

                if (! $node->name instanceof Identifier) {
                    return false;
                }

                return strtolower($node->name->toString()) !== 'class';
            }

            /**
             * @param  'left'|'right'  $side
             */
            private function maybeRecord(Node $expr, string $operator, string $side): void
            {
                if (! $this->isSelfConstFetch($expr)) {
                    return;
                }

                $startOffset = $expr->getStartFilePos();
                $endFilePos = $expr->getEndFilePos();
                if ($startOffset < 0 || $endFilePos < $startOffset) {
                    return;
                }

                /** @var Identifier $constName */
                $constName = $expr->name;

                $this->candidates[] = new SelfConstComparisonCandidate(
                    file: $this->filePath,
                    startOffset: $startOffset,
                    endOffset: $endFilePos + 1,
                    startLine: max(1, $expr->getStartLine()),
                    endLine: max(1, $expr->getEndLine()),
                    constantName: $constName->toString(),
                    operator: $operator,
                    side: $side,
                    enclosingScope: $this->currentEnclosingScope(),
                    snapshot: $this->snapshot,
                    contentSha256: $this->contentSha256,
                );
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

        $candidates = $visitor->candidates;
        usort(
            $candidates,
            static fn (SelfConstComparisonCandidate $a, SelfConstComparisonCandidate $b): int => [
                $a->startOffset,
                $a->endOffset,
                $a->constantName,
                $a->operator,
                $a->side,
            ] <=> [
                $b->startOffset,
                $b->endOffset,
                $b->constantName,
                $b->operator,
                $b->side,
            ],
        );

        return $candidates;
    }
}
