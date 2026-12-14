<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Extractor;

use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\StructureRef;
use App\MosaicCode\Graph\TypedEdge;

/**
 * Internal mutable Pass-2 scan state shared across recursive AST call traversal (G1-E01-F2).
 *
 * Replaces 24-parameter recursive forwarding so control-flow and invalidation handlers stay concise
 * and auditable without altering any public API or EP-C02-G contracts.
 *
 * @internal
 */
final class CallScanContext
{
    public string $logicalPath = '';

    public string $contentSha256 = '';

    public StructureRef $callerRef;

    public ?string $enclosingClassLower = null;

    public bool $enclosingClassIsFinal = false;

    public string $enclosingNamespace = '';

    public bool $fileTruncated = false;

    /** @var array<string, int> */
    public array $callSiteOrdinals = [];

    /**
     * @param  array<string, array{
     *     fqcn: string,
     *     nodeId: string,
     *     isFinal: bool,
     *     extends: ?string,
     *     methods: array<string, array{
     *         name: string,
     *         nodeId: string,
     *         returnType: ?string,
     *         isFinal: bool,
     *         isPrivate: bool,
     *         params: list<array{name: string, byRef: bool, variadic: bool}>,
     *     }>,
     *     ambiguousMethods: array<string, true>,
     *     properties: array<string, ?string>,
     * }>  $classSymbols
     * @param  array<string, true>  $ambiguousClassSymbols
     * @param  array<string, array<string, true>>  $overriddenMethodsByClass
     * @param  array<string, array{
     *     fqfn: string,
     *     nodeId: string,
     *     returnType: ?string,
     *     params: list<array{name: string, byRef: bool, variadic: bool}>,
     * }>  $functionSymbols
     * @param  array<string, true>  $ambiguousFunctionSymbols
     * @param  array<string, StructureRef>  $refsById
     * @param  list<TypedEdge>  $edges
     * @param  array<string, true>  $usedEdgeIds
     * @param  list<UnresolvedReference>  $unresolvedReferences
     * @param  list<string>  $diagnostics
     */
    public function __construct(
        public readonly SnapshotId $snapshot,
        public readonly ExtractionLimits $limits,
        public readonly array $classSymbols,
        public readonly array $ambiguousClassSymbols,
        public readonly array $overriddenMethodsByClass,
        public readonly array $functionSymbols,
        public readonly array $ambiguousFunctionSymbols,
        public readonly array $refsById,
        public array $edges,
        public array $usedEdgeIds,
        public array $unresolvedReferences,
        public bool $hasUnsupportedStructuralConstruct,
        public bool $truncated,
        public array $diagnostics,
    ) {
        $this->callerRef = new StructureRef($snapshot, 'file:_init_');
    }

    public function enterBinding(
        string $logicalPath,
        string $contentSha256,
        StructureRef $callerRef,
        ?string $enclosingClassLower,
        bool $enclosingClassIsFinal,
        string $enclosingNamespace,
    ): void {
        $this->logicalPath = $logicalPath;
        $this->contentSha256 = $contentSha256;
        $this->callerRef = $callerRef;
        $this->enclosingClassLower = $enclosingClassLower;
        $this->enclosingClassIsFinal = $enclosingClassIsFinal;
        $this->enclosingNamespace = $enclosingNamespace;
    }
}
