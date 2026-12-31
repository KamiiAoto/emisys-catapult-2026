<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph\Extractor;

use App\MosaicCode\Graph\AnalysisTargetManifest;
use App\MosaicCode\Graph\CoverageClaim;
use App\MosaicCode\Graph\CoverageReport;
use App\MosaicCode\Graph\FileAnalysisStatus;
use App\MosaicCode\Graph\FileCoverageRecord;
use App\MosaicCode\Graph\GraphInput;
use App\MosaicCode\Graph\GraphResult;
use App\MosaicCode\Graph\GraphScopeValidator;
use App\MosaicCode\Graph\ManifestFileEntry;
use App\MosaicCode\Graph\PathIdentityStatus;
use App\MosaicCode\Graph\RelationCoverageRecord;
use App\MosaicCode\Graph\RelationCoverageStatus;
use App\MosaicCode\Graph\RelationType;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Graph\SourceRange;
use App\MosaicCode\Graph\StructureNode;
use App\MosaicCode\Graph\StructureRef;
use App\MosaicCode\Graph\StructureType;
use App\MosaicCode\Graph\TargetScopeStatus;
use App\MosaicCode\Graph\TypedEdge;
use PhpParser\Error as PhpParserError;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\VariadicPlaceholder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard as StandardPrettyPrinter;

/**
 * Conservative static PHP structure & call-graph extractor built on nikic/php-parser (v5).
 *
 * Pre-agreement implementation following the G0 PR #55 proposal (remediated in G1-E01-F1/F2):
 * - Structures: FILE, CLASS, FUNCTION, METHOD
 * - Relations: CONTAINS (parent -> direct child), CALLS (conservatively resolved static calls only)
 * - Conservative static resolution & invalidation contract:
 *   - Reassignment to unknown types, compound/reference assignments, unset, loops, and try/catch
 *     conservatively invalidate affected variable types.
 *   - Variables entering an unresolved reference alias (`$a = &$x`, `use (&$x)`, `foreach ($a as &$x)`)
 *     are tainted in `$aliasedVars` and are never restored to a confirmed type by simple reassignment.
 *   - Function/method/constructor calls invalidate variable arguments corresponding to `byRef`
 *     parameters (including named args and unpacking), and conservatively invalidate bare variable
 *     arguments passed to unknown/external/dynamic/ambiguous callables.
 *   - Conditional branches (`if`/`elseif`/`else`, `switch` including sequential `case` condition
 *     side effects, `match`, ternary, short-circuit) isolate branch environments and intersect types
 *     while unioning `$aliasedVars`.
 *   - `static::` (Late Static Binding) resolves ONLY when uniqueness is guaranteed (`final` enclosing
 *     class, or non-private `final` method); `private` alone is NEVER sufficient because subclasses
 *     may declare a public/protected method of the same name.
 *   - Directory enumeration failures consistently set `truncated = true` across `CoverageReport`,
 *     `PhpGraphExtractionResult`, JSON `coverage.truncated`, and CLI exit codes.
 */
final class PhpProjectGraphExtractor
{
    private readonly Parser $parser;

    private readonly StandardPrettyPrinter $printer;

    private readonly DirectorySourceLoader $loader;

    private readonly GraphScopeValidator $scopeValidator;

    public function __construct(
        ?Parser $parser = null,
        ?DirectorySourceLoader $loader = null,
        ?GraphScopeValidator $scopeValidator = null,
    ) {
        $this->parser = $parser ?? (new ParserFactory)->createForNewestSupportedVersion();
        $this->printer = new StandardPrettyPrinter;
        $this->loader = $loader ?? new DirectorySourceLoader;
        $this->scopeValidator = $scopeValidator ?? new GraphScopeValidator;
    }

    public function extractFromDirectory(
        string $allowedBaseRoot,
        string $relativePath,
        SnapshotId $snapshot,
        ExtractionLimits $limits = new ExtractionLimits,
    ): PhpGraphExtractionResult {
        $loaded = $this->loader->load($allowedBaseRoot, $relativePath, $limits);

        return $this->extractFromSources(
            snapshot: $snapshot,
            rawFilesByRelativePath: $loaded['files'],
            limits: $limits,
            initialTruncated: $loaded['truncated'],
            initialDiagnostics: $loaded['diagnostics'],
            pathIdentityStatus: PathIdentityStatus::LogicalFixtureOnly,
            rejectedEntries: $loaded['rejectedEntries'],
            enumerationFailed: $loaded['enumerationFailed'],
        );
    }

    /**
     * Extract a typed structure graph directly from in-memory raw source bytes keyed by
     * relative logical path (e.g. `app/ReservationRules.php`).
     *
     * @param  array<string, string>  $rawFilesByRelativePath
     * @param  list<string>  $initialDiagnostics
     * @param  list<array{logicalPath: string, reason: string, pathIdentityStatus: PathIdentityStatus}>  $rejectedEntries
     */
    public function extractFromSources(
        SnapshotId $snapshot,
        array $rawFilesByRelativePath,
        ExtractionLimits $limits = new ExtractionLimits,
        bool $initialTruncated = false,
        array $initialDiagnostics = [],
        PathIdentityStatus $pathIdentityStatus = PathIdentityStatus::LogicalFixtureOnly,
        array $rejectedEntries = [],
        bool $enumerationFailed = false,
        bool $sample = false,
        bool $allowNestedAppPhp = false,
    ): PhpGraphExtractionResult {
        ksort($rawFilesByRelativePath, SORT_STRING);

        $truncated = $initialTruncated;
        $diagnostics = $initialDiagnostics;

        // 1. Independently fix AnalysisTargetManifest BEFORE parsing any PHP AST.
        /** @var array<string, array{kind: 'loaded', raw: string}|array{kind: 'rejected', reason: string, pathIdentityStatus: PathIdentityStatus}> $combinedByPath */
        $combinedByPath = [];
        foreach ($rawFilesByRelativePath as $logicalPath => $rawBytes) {
            $normalizedPath = GraphInput::relativePath($logicalPath, 'logicalPath');
            $combinedByPath[$normalizedPath] = ['kind' => 'loaded', 'raw' => $rawBytes];
        }
        foreach ($rejectedEntries as $rejected) {
            $normalizedPath = GraphInput::relativePath($rejected['logicalPath'], 'logicalPath');
            if (! isset($combinedByPath[$normalizedPath])) {
                $combinedByPath[$normalizedPath] = [
                    'kind' => 'rejected',
                    'reason' => $rejected['reason'],
                    'pathIdentityStatus' => $rejected['pathIdentityStatus'],
                ];
            }
        }
        ksort($combinedByPath, SORT_STRING);

        /** @var list<ManifestFileEntry> $manifestEntries */
        $manifestEntries = [];
        /** @var array<string, ManifestFileEntry> $manifestByPath */
        $manifestByPath = [];
        /** @var array<string, string> $inScopeRawFiles */
        $inScopeRawFiles = [];
        /** @var array<string, string> $excludedReasons */
        $excludedReasons = [];
        /** @var array<string, string> $rejectedInScopeReasons */
        $rejectedInScopeReasons = [];
        $inScopeTotalCount = 0;

        $emptySha256 = hash('sha256', '');

        foreach ($combinedByPath as $normalizedPath => $sourceItem) {
            $limits->checkpoint();
            $exclusionReason = self::nonPhpExclusionReason($normalizedPath);
            if ($sample && $exclusionReason === null) {
                $appPattern = $allowNestedAppPhp ? '~\Aapp/.+\.php\z~' : '~\Aapp/[^/]*\.php\z~';
                if (! preg_match($appPattern, $normalizedPath)) {
                    $exclusionReason = 'outside_app_php';
                }
            }

            if ($sourceItem['kind'] === 'rejected') {
                if ($exclusionReason !== null) {
                    $entry = new ManifestFileEntry(
                        snapshot: $snapshot,
                        logicalPath: $normalizedPath,
                        contentSha256: $emptySha256,
                        lineCount: 0,
                        scopeStatus: TargetScopeStatus::ExcludedOutOfScope,
                        exclusionReason: $sourceItem['reason'],
                        pathIdentityStatus: $sourceItem['pathIdentityStatus'],
                    );
                    $excludedReasons[$normalizedPath] = $sourceItem['reason'];
                } else {
                    $entry = new ManifestFileEntry(
                        snapshot: $snapshot,
                        logicalPath: $normalizedPath,
                        contentSha256: $emptySha256,
                        lineCount: 0,
                        scopeStatus: TargetScopeStatus::InScope,
                        exclusionReason: null,
                        pathIdentityStatus: $sourceItem['pathIdentityStatus'],
                    );
                    $rejectedInScopeReasons[$normalizedPath] = $sourceItem['reason'];
                    $inScopeTotalCount++;
                }
            } elseif ($exclusionReason !== null) {
                $entry = ManifestFileEntry::fromRawContent(
                    snapshot: $snapshot,
                    logicalPath: $normalizedPath,
                    rawBytes: $sourceItem['raw'],
                    scopeStatus: TargetScopeStatus::ExcludedOutOfScope,
                    exclusionReason: $exclusionReason,
                    pathIdentityStatus: $pathIdentityStatus,
                );
                $excludedReasons[$normalizedPath] = $exclusionReason;
            } else {
                $entry = ManifestFileEntry::fromRawContent(
                    snapshot: $snapshot,
                    logicalPath: $normalizedPath,
                    rawBytes: $sourceItem['raw'],
                    scopeStatus: TargetScopeStatus::InScope,
                    exclusionReason: null,
                    pathIdentityStatus: $pathIdentityStatus,
                );
                $inScopeRawFiles[$normalizedPath] = $sourceItem['raw'];
                $inScopeTotalCount++;
            }

            $manifestEntries[] = $entry;
            $manifestByPath[$normalizedPath] = $entry;
        }

        $manifest = new AnalysisTargetManifest(
            snapshot: $snapshot,
            files: $manifestEntries,
            declaredStructureTypes: [
                StructureType::File,
                StructureType::ClassDefinition,
                StructureType::FunctionDefinition,
                StructureType::Method,
            ],
            declaredRelationTypes: [
                RelationType::Contains,
                RelationType::Calls,
            ],
            externallyAuthenticated: false,
        );
        $manifestSha256 = self::computeManifestSha256($manifestEntries);

        // 2. Pass 1: Parse each InScope PHP file, build nodes, CONTAINS edges, and symbol tables.
        /** @var list<StructureNode> $nodes */
        $nodes = [];
        /** @var array<string, StructureRef> $refsById */
        $refsById = [];
        /** @var array<string, ExtractedNodeMetadata> $nodeMetadataById */
        $nodeMetadataById = [];
        /** @var list<TypedEdge> $edges */
        $edges = [];
        /** @var array<string, true> $usedEdgeIds */
        $usedEdgeIds = [];

        /**
         * @var array<string, array{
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
         * }> $classSymbols
         */
        $classSymbols = [];
        /** @var array<string, list<string>> $classDeclarationsByLower */
        $classDeclarationsByLower = [];
        /** @var array<string, true> $ambiguousClassSymbols */
        $ambiguousClassSymbols = [];

        /**
         * @var array<string, array{
         *     fqfn: string,
         *     nodeId: string,
         *     returnType: ?string,
         *     params: list<array{name: string, byRef: bool, variadic: bool}>,
         * }> $functionSymbols
         */
        $functionSymbols = [];
        /** @var array<string, list<string>> $functionDeclarationsByLower */
        $functionDeclarationsByLower = [];
        /** @var array<string, true> $ambiguousFunctionSymbols */
        $ambiguousFunctionSymbols = [];

        /** @var list<UnresolvedReference> $unresolvedReferences */
        $unresolvedReferences = [];
        $hasUnsupportedStructuralConstruct = false;

        /**
         * @var list<array{
         *     path: string,
         *     contentSha256: string,
         *     fileNodeId: string,
         *     callableBindings: list<array{
         *         callerNodeId: string,
         *         enclosingClassLower: ?string,
         *         enclosingClassIsFinal: bool,
         *         enclosingNamespace: string,
         *         paramTypes: array<string, string>,
         *         stmts: list<Stmt>,
         *     }>,
         * }> $parsedUnits
         */
        $parsedUnits = [];

        /** @var array<string, FileCoverageRecord> $fileCoverageByPath */
        $fileCoverageByPath = [];
        /** @var array<string, true> $midFileTruncatedPaths */
        $midFileTruncatedPaths = [];
        $parsedCount = 0;
        $failedCount = 0;

        foreach ($manifestEntries as $entry) {
            if ($entry->scopeStatus === TargetScopeStatus::ExcludedOutOfScope) {
                $fileCoverageByPath[$entry->logicalPath] = new FileCoverageRecord(
                    snapshot: $snapshot,
                    logicalPath: $entry->logicalPath,
                    contentSha256: $entry->contentSha256,
                    status: FileAnalysisStatus::Excluded,
                    diagnosticReason: $excludedReasons[$entry->logicalPath],
                );
            } elseif (isset($rejectedInScopeReasons[$entry->logicalPath])) {
                $fileCoverageByPath[$entry->logicalPath] = new FileCoverageRecord(
                    snapshot: $snapshot,
                    logicalPath: $entry->logicalPath,
                    contentSha256: $entry->contentSha256,
                    status: FileAnalysisStatus::Failed,
                    diagnosticReason: $rejectedInScopeReasons[$entry->logicalPath],
                );
                $failedCount++;
            }
        }

        foreach ($inScopeRawFiles as $logicalPath => $rawBytes) {
            $entry = $manifestByPath[$logicalPath];

            $limits->checkpoint();
            if ($sample && ($rawBytes === '' || ! mb_check_encoding($rawBytes, 'UTF-8'))) {
                $reason = $rawBytes === '' ? 'empty_file_no_source_range' : 'invalid_utf8';
                $failedCount++;
                $diagnostics[] = "{$logicalPath}: {$reason}";
                $fileCoverageByPath[$logicalPath] = new FileCoverageRecord($snapshot, $logicalPath, $entry->contentSha256, FileAnalysisStatus::Failed, $reason);

                continue;
            }

            if ($rawBytes === '') {
                $fileNodeId = "file:{$logicalPath}";
                if (count($nodes) >= $limits->maxNodes) {
                    $truncated = true;
                    $diagnostics[] = "Node limit ({$limits->maxNodes}) reached at '{$logicalPath}'.";
                    $fileCoverageByPath[$logicalPath] = new FileCoverageRecord(
                        snapshot: $snapshot,
                        logicalPath: $logicalPath,
                        contentSha256: $entry->contentSha256,
                        status: FileAnalysisStatus::Unanalyzed,
                        diagnosticReason: 'node_limit_reached',
                    );

                    continue;
                }

                $fileRef = new StructureRef($snapshot, $fileNodeId);
                $nodes[] = new StructureNode($fileRef, StructureType::File, null);
                $refsById[$fileNodeId] = $fileRef;
                $nodeMetadataById[$fileNodeId] = new ExtractedNodeMetadata($fileNodeId, $logicalPath);
                $fileCoverageByPath[$logicalPath] = new FileCoverageRecord(
                    snapshot: $snapshot,
                    logicalPath: $logicalPath,
                    contentSha256: $entry->contentSha256,
                    status: FileAnalysisStatus::Parsed,
                );
                $parsedCount++;

                continue;
            }

            try {
                $ast = $this->parser->parse($rawBytes);
            } catch (PhpParserError $e) {
                $failedCount++;
                $diagnostics[] = "Parse error in '{$logicalPath}': {$e->getMessage()}";
                $fileCoverageByPath[$logicalPath] = new FileCoverageRecord(
                    snapshot: $snapshot,
                    logicalPath: $logicalPath,
                    contentSha256: $entry->contentSha256,
                    status: FileAnalysisStatus::Failed,
                    diagnosticReason: 'syntax_error: '.$e->getMessage(),
                );

                continue;
            }

            if ($ast === null) {
                $failedCount++;
                $diagnostics[] = "Parser returned null AST for '{$logicalPath}'.";
                $fileCoverageByPath[$logicalPath] = new FileCoverageRecord(
                    snapshot: $snapshot,
                    logicalPath: $logicalPath,
                    contentSha256: $entry->contentSha256,
                    status: FileAnalysisStatus::Failed,
                    diagnosticReason: 'parser_returned_null',
                );

                continue;
            }

            try {
                $traverser = new NodeTraverser;
                $traverser->addVisitor(new NameResolver(null, [
                    'preserveOriginalNames' => true,
                    'replaceNodes' => true,
                ]));
                /** @var list<Stmt> $resolvedAst */
                $resolvedAst = array_values(array_filter(
                    $traverser->traverse($ast),
                    static fn (Node $n): bool => $n instanceof Stmt,
                ));
            } catch (PhpParserError $e) {
                $failedCount++;
                $diagnostics[] = "Name resolution failed in '{$logicalPath}': ".$e->getMessage();
                $fileCoverageByPath[$logicalPath] = new FileCoverageRecord($snapshot, $logicalPath, $entry->contentSha256, FileAnalysisStatus::Failed, 'name_resolution_failed');

                continue;
            }

            if (count($nodes) >= $limits->maxNodes) {
                $truncated = true;
                $diagnostics[] = "Node limit ({$limits->maxNodes}) reached at '{$logicalPath}'.";
                $fileCoverageByPath[$logicalPath] = new FileCoverageRecord(
                    snapshot: $snapshot,
                    logicalPath: $logicalPath,
                    contentSha256: $entry->contentSha256,
                    status: FileAnalysisStatus::Unanalyzed,
                    diagnosticReason: 'node_limit_reached',
                );

                continue;
            }

            $fileNodeId = "file:{$logicalPath}";
            $fileRef = new StructureRef($snapshot, $fileNodeId);
            $fileRange = new SourceRange($snapshot, $logicalPath, 1, $entry->lineCount, $entry->contentSha256);
            $nodes[] = new StructureNode($fileRef, StructureType::File, $fileRange);
            $refsById[$fileNodeId] = $fileRef;
            $nodeMetadataById[$fileNodeId] = new ExtractedNodeMetadata($fileNodeId, $logicalPath);

            $callableBindings = [];
            /** @var list<array{namespace: string, stmts: list<Stmt>}> $topLevelBlocks */
            $topLevelBlocks = [];
            $fileTruncated = false;

            $this->collectDeclarations(
                stmts: $resolvedAst,
                currentNamespace: '',
                snapshot: $snapshot,
                logicalPath: $logicalPath,
                entry: $entry,
                fileRef: $fileRef,
                limits: $limits,
                nodes: $nodes,
                refsById: $refsById,
                nodeMetadataById: $nodeMetadataById,
                edges: $edges,
                usedEdgeIds: $usedEdgeIds,
                classSymbols: $classSymbols,
                classDeclarationsByLower: $classDeclarationsByLower,
                ambiguousClassSymbols: $ambiguousClassSymbols,
                functionSymbols: $functionSymbols,
                functionDeclarationsByLower: $functionDeclarationsByLower,
                ambiguousFunctionSymbols: $ambiguousFunctionSymbols,
                callableBindings: $callableBindings,
                topLevelBlocks: $topLevelBlocks,
                unresolvedReferences: $unresolvedReferences,
                hasUnsupportedStructuralConstruct: $hasUnsupportedStructuralConstruct,
                truncated: $truncated,
                fileTruncated: $fileTruncated,
                diagnostics: $diagnostics,
            );

            foreach ($topLevelBlocks as $block) {
                if ($block['stmts'] !== []) {
                    $callableBindings[] = [
                        'callerNodeId' => $fileNodeId,
                        'enclosingClassLower' => null,
                        'enclosingClassIsFinal' => false,
                        'enclosingNamespace' => $block['namespace'],
                        'paramTypes' => [],
                        'stmts' => $block['stmts'],
                    ];
                }
            }

            $parsedUnits[] = [
                'path' => $logicalPath,
                'contentSha256' => $entry->contentSha256,
                'fileNodeId' => $fileNodeId,
                'callableBindings' => $callableBindings,
            ];

            if ($fileTruncated) {
                $midFileTruncatedPaths[$logicalPath] = true;
            }

            $fileCoverageByPath[$logicalPath] = new FileCoverageRecord(
                snapshot: $snapshot,
                logicalPath: $logicalPath,
                contentSha256: $entry->contentSha256,
                status: FileAnalysisStatus::Parsed,
                diagnosticReason: $fileTruncated ? 'extraction_truncated_mid_file' : null,
            );
            $parsedCount++;
        }

        // 3. Pass 2: Conservatively resolve statically determinable CALLS edges & record UnresolvedReferences.
        $overriddenMethodsByClass = self::buildOverriddenMethodsMap($classSymbols, $ambiguousClassSymbols);

        $ctx = new CallScanContext(
            snapshot: $snapshot,
            limits: $limits,
            classSymbols: $classSymbols,
            ambiguousClassSymbols: $ambiguousClassSymbols,
            overriddenMethodsByClass: $overriddenMethodsByClass,
            functionSymbols: $functionSymbols,
            ambiguousFunctionSymbols: $ambiguousFunctionSymbols,
            refsById: $refsById,
            edges: $edges,
            usedEdgeIds: $usedEdgeIds,
            unresolvedReferences: $unresolvedReferences,
            hasUnsupportedStructuralConstruct: $hasUnsupportedStructuralConstruct,
            truncated: $truncated,
            diagnostics: $diagnostics,
        );

        foreach ($parsedUnits as $unit) {
            $limits->checkpoint();
            $ctx->fileTruncated = false;

            foreach ($unit['callableBindings'] as $binding) {
                $callerRef = $refsById[$binding['callerNodeId']] ?? null;
                if ($callerRef === null) {
                    continue;
                }

                $varTypes = $binding['paramTypes'];
                if ($binding['enclosingClassLower'] !== null) {
                    $varTypes['this'] = $binding['enclosingClassLower'];
                }
                /** @var array<string, true> $aliasedVars */
                $aliasedVars = [];

                $ctx->enterBinding(
                    logicalPath: $unit['path'],
                    contentSha256: $unit['contentSha256'],
                    callerRef: $callerRef,
                    enclosingClassLower: $binding['enclosingClassLower'],
                    enclosingClassIsFinal: $binding['enclosingClassIsFinal'],
                    enclosingNamespace: $binding['enclosingNamespace'],
                );

                $this->scanStatementsForCalls($binding['stmts'], $varTypes, $aliasedVars, $ctx);
            }

            if ($ctx->fileTruncated && ! isset($midFileTruncatedPaths[$unit['path']])) {
                $midFileTruncatedPaths[$unit['path']] = true;
                $existingRecord = $fileCoverageByPath[$unit['path']] ?? null;
                if ($existingRecord !== null && $existingRecord->status === FileAnalysisStatus::Parsed) {
                    $fileCoverageByPath[$unit['path']] = new FileCoverageRecord(
                        snapshot: $snapshot,
                        logicalPath: $existingRecord->logicalPath,
                        contentSha256: $existingRecord->contentSha256,
                        status: FileAnalysisStatus::Parsed,
                        diagnosticReason: 'extraction_truncated_mid_file',
                    );
                }
            }
        }

        $edges = $ctx->edges;
        $unresolvedReferences = $ctx->unresolvedReferences;
        $hasUnsupportedStructuralConstruct = $ctx->hasUnsupportedStructuralConstruct;
        $effectiveTruncated = $ctx->truncated || $enumerationFailed;
        $diagnostics = $ctx->diagnostics;

        // 4. Assemble audited GraphResult + honest CoverageReport + DVB GraphVerificationReport.
        $graph = new GraphResult($snapshot, $nodes, $edges);

        /** @var list<FileCoverageRecord> $orderedFileRecords */
        $orderedFileRecords = [];
        foreach ($manifestEntries as $entry) {
            if (isset($fileCoverageByPath[$entry->logicalPath])) {
                $orderedFileRecords[] = $fileCoverageByPath[$entry->logicalPath];
            }
        }

        $unresolvedCount = count($unresolvedReferences);

        if ($inScopeTotalCount === 0) {
            $containsStatus = $enumerationFailed
                ? RelationCoverageStatus::Partial
                : RelationCoverageStatus::CoveredForDeclaredScope;
            $callsStatus = $enumerationFailed
                ? RelationCoverageStatus::Partial
                : RelationCoverageStatus::CoveredForDeclaredScope;
            $claimedStatus = CoverageClaim::Partial;
        } elseif ($failedCount > 0 && $parsedCount === 0) {
            $containsStatus = RelationCoverageStatus::Failed;
            $callsStatus = RelationCoverageStatus::Failed;
            $claimedStatus = CoverageClaim::Failed;
        } else {
            $allInScopeParsed = ($parsedCount === $inScopeTotalCount)
                && ($failedCount === 0)
                && ! $effectiveTruncated;

            $containsStatus = ($allInScopeParsed && ! $hasUnsupportedStructuralConstruct)
                ? RelationCoverageStatus::CoveredForDeclaredScope
                : RelationCoverageStatus::Partial;

            $callsStatus = ($allInScopeParsed && $unresolvedCount === 0 && ! $hasUnsupportedStructuralConstruct)
                ? RelationCoverageStatus::CoveredForDeclaredScope
                : RelationCoverageStatus::Partial;

            $claimedStatus = ($allInScopeParsed && $unresolvedCount === 0 && ! $hasUnsupportedStructuralConstruct)
                ? CoverageClaim::CompleteForDeclaredScope
                : CoverageClaim::Partial;
        }

        $coverageReport = new CoverageReport(
            snapshot: $snapshot,
            fileRecords: $orderedFileRecords,
            relationRecords: [
                new RelationCoverageRecord(
                    snapshot: $snapshot,
                    relationType: RelationType::Contains,
                    status: $containsStatus,
                    unresolvedReferenceCount: $hasUnsupportedStructuralConstruct ? max(1, $unresolvedCount) : 0,
                    truncated: $effectiveTruncated,
                ),
                new RelationCoverageRecord(
                    snapshot: $snapshot,
                    relationType: RelationType::Calls,
                    status: $callsStatus,
                    unresolvedReferenceCount: $unresolvedCount,
                    truncated: $effectiveTruncated,
                ),
            ],
            claimedStatus: $claimedStatus,
            unresolvedReferenceCount: $unresolvedCount,
            truncated: $effectiveTruncated,
        );

        $verificationReport = $this->scopeValidator->validate(
            graph: $graph,
            manifest: $manifest,
            coverageReport: $coverageReport,
        );

        return new PhpGraphExtractionResult(
            snapshot: $snapshot,
            manifestSha256: $manifestSha256,
            graph: $graph,
            manifest: $manifest,
            coverageReport: $coverageReport,
            verificationReport: $verificationReport,
            nodeMetadataById: $nodeMetadataById,
            unresolvedReferences: $unresolvedReferences,
            diagnostics: $diagnostics,
            truncated: $effectiveTruncated,
            enumerationFailed: $enumerationFailed,
        );
    }

    /**
     * @param  list<Stmt>  $stmts
     * @param  list<StructureNode>  $nodes
     * @param  array<string, StructureRef>  $refsById
     * @param  array<string, ExtractedNodeMetadata>  $nodeMetadataById
     * @param  list<TypedEdge>  $edges
     * @param  array<string, true>  $usedEdgeIds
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
     * @param  array<string, list<string>>  $classDeclarationsByLower
     * @param  array<string, true>  $ambiguousClassSymbols
     * @param  array<string, array{
     *     fqfn: string,
     *     nodeId: string,
     *     returnType: ?string,
     *     params: list<array{name: string, byRef: bool, variadic: bool}>,
     * }>  $functionSymbols
     * @param  array<string, list<string>>  $functionDeclarationsByLower
     * @param  array<string, true>  $ambiguousFunctionSymbols
     * @param  list<array{
     *     callerNodeId: string,
     *     enclosingClassLower: ?string,
     *     enclosingClassIsFinal: bool,
     *     enclosingNamespace: string,
     *     paramTypes: array<string, string>,
     *     stmts: list<Stmt>,
     * }>  $callableBindings
     * @param  list<array{namespace: string, stmts: list<Stmt>}>  $topLevelBlocks
     * @param  list<UnresolvedReference>  $unresolvedReferences
     * @param  list<string>  $diagnostics
     */
    private function collectDeclarations(
        array $stmts,
        string $currentNamespace,
        SnapshotId $snapshot,
        string $logicalPath,
        ManifestFileEntry $entry,
        StructureRef $fileRef,
        ExtractionLimits $limits,
        array &$nodes,
        array &$refsById,
        array &$nodeMetadataById,
        array &$edges,
        array &$usedEdgeIds,
        array &$classSymbols,
        array &$classDeclarationsByLower,
        array &$ambiguousClassSymbols,
        array &$functionSymbols,
        array &$functionDeclarationsByLower,
        array &$ambiguousFunctionSymbols,
        array &$callableBindings,
        array &$topLevelBlocks,
        array &$unresolvedReferences,
        bool &$hasUnsupportedStructuralConstruct,
        bool &$truncated,
        bool &$fileTruncated,
        array &$diagnostics,
    ): void {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Namespace_) {
                $nsName = $stmt->name !== null ? $stmt->name->toString() : '';
                $this->collectDeclarations(
                    stmts: $stmt->stmts,
                    currentNamespace: $nsName,
                    snapshot: $snapshot,
                    logicalPath: $logicalPath,
                    entry: $entry,
                    fileRef: $fileRef,
                    limits: $limits,
                    nodes: $nodes,
                    refsById: $refsById,
                    nodeMetadataById: $nodeMetadataById,
                    edges: $edges,
                    usedEdgeIds: $usedEdgeIds,
                    classSymbols: $classSymbols,
                    classDeclarationsByLower: $classDeclarationsByLower,
                    ambiguousClassSymbols: $ambiguousClassSymbols,
                    functionSymbols: $functionSymbols,
                    functionDeclarationsByLower: $functionDeclarationsByLower,
                    ambiguousFunctionSymbols: $ambiguousFunctionSymbols,
                    callableBindings: $callableBindings,
                    topLevelBlocks: $topLevelBlocks,
                    unresolvedReferences: $unresolvedReferences,
                    hasUnsupportedStructuralConstruct: $hasUnsupportedStructuralConstruct,
                    truncated: $truncated,
                    fileTruncated: $fileTruncated,
                    diagnostics: $diagnostics,
                );

                continue;
            }

            if ($stmt instanceof Trait_ || $stmt instanceof Interface_ || $stmt instanceof Enum_) {
                $kind = match (true) {
                    $stmt instanceof Trait_ => 'trait',
                    $stmt instanceof Interface_ => 'interface',
                    default => 'enum',
                };
                $shortName = $stmt->name !== null ? $stmt->name->toString() : '<anonymous>';
                $fqn = $stmt->namespacedName !== null
                    ? ltrim($stmt->namespacedName->toString(), '\\')
                    : ($currentNamespace !== '' ? $currentNamespace.'\\'.$shortName : $shortName);
                $line = max(1, $stmt->getStartLine());
                $endLine = max($line, $stmt->getEndLine());

                $ambiguousClassSymbols[strtolower($fqn)] = true;
                $hasUnsupportedStructuralConstruct = true;
                $unresolvedReferences[] = new UnresolvedReference($logicalPath, $line, "{$kind} {$fqn}", "unsupported_{$kind}_declaration");
                $diagnostics[] = "Unsupported {$kind} declaration '{$fqn}' at '{$logicalPath}:{$line}-{$endLine}' is omitted from the graph; internal calls are not attributed to FILE.";

                continue;
            }

            if ($stmt instanceof Class_ && $stmt->name !== null) {
                $fqcn = $stmt->namespacedName !== null
                    ? ltrim($stmt->namespacedName->toString(), '\\')
                    : ($currentNamespace !== '' ? $currentNamespace.'\\'.$stmt->name->toString() : $stmt->name->toString());
                $classIsFinal = $stmt->isFinal();
                $extendsLower = $stmt->extends instanceof Name
                    ? strtolower(ltrim($stmt->extends->toString(), '\\'))
                    : null;

                $classNodeId = self::uniqueNodeId("class:{$fqcn}", $logicalPath, $stmt->getStartLine(), $refsById);
                $classRange = self::nodeRange($snapshot, $logicalPath, $entry, $stmt);

                if (count($nodes) >= $limits->maxNodes) {
                    $truncated = true;
                    $fileTruncated = true;
                    $diagnostics[] = "Node limit ({$limits->maxNodes}) reached while adding class '{$fqcn}'.";

                    return;
                }

                $classRef = new StructureRef($snapshot, $classNodeId);
                $nodes[] = new StructureNode($classRef, StructureType::ClassDefinition, $classRange);
                $refsById[$classNodeId] = $classRef;
                $nodeMetadataById[$classNodeId] = new ExtractedNodeMetadata($classNodeId, $fqcn);

                $this->addContainsEdge($fileRef, $classRef, $edges, $usedEdgeIds, $limits, $truncated, $fileTruncated, $diagnostics);

                $classKey = strtolower($fqcn);
                $properties = [];
                $methods = [];
                /** @var array<string, true> $ambiguousMethods */
                $ambiguousMethods = [];

                foreach ($stmt->stmts as $member) {
                    if ($member instanceof Stmt\TraitUse) {
                        $line = max(1, $member->getStartLine());
                        $traitNames = array_map(static fn (Name $n): string => ltrim($n->toString(), '\\'), $member->traits);
                        $hasUnsupportedStructuralConstruct = true;
                        $unresolvedReferences[] = new UnresolvedReference($logicalPath, $line, 'use '.implode(', ', $traitNames), 'unsupported_trait_use');
                        $diagnostics[] = "Unsupported trait use in class '{$fqcn}' at '{$logicalPath}:{$line}'.";

                        continue;
                    }

                    if ($member instanceof Property) {
                        $propType = self::resolveTypeToLowerFqcn($member->type, $classKey, $classIsFinal);
                        foreach ($member->props as $prop) {
                            $properties[$prop->name->toString()] = $propType;
                        }
                    }

                    if ($member instanceof ClassMethod) {
                        $methodName = $member->name->toString();
                        $methodLower = strtolower($methodName);
                        $methodQualified = "{$fqcn}::{$methodName}";
                        $methodNodeId = self::uniqueNodeId("method:{$methodQualified}", $logicalPath, $member->getStartLine(), $refsById);
                        $methodRange = self::nodeRange($snapshot, $logicalPath, $entry, $member);

                        if (count($nodes) >= $limits->maxNodes) {
                            $truncated = true;
                            $fileTruncated = true;
                            $diagnostics[] = "Node limit ({$limits->maxNodes}) reached while adding method '{$methodQualified}'.";

                            return;
                        }

                        $methodRef = new StructureRef($snapshot, $methodNodeId);
                        $nodes[] = new StructureNode($methodRef, StructureType::Method, $methodRange);
                        $refsById[$methodNodeId] = $methodRef;
                        $nodeMetadataById[$methodNodeId] = new ExtractedNodeMetadata($methodNodeId, $methodQualified);

                        $this->addContainsEdge($classRef, $methodRef, $edges, $usedEdgeIds, $limits, $truncated, $fileTruncated, $diagnostics);

                        $paramTypes = [];
                        foreach ($member->params as $param) {
                            if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                                $pType = self::resolveTypeToLowerFqcn($param->type, $classKey, $classIsFinal);
                                if ($pType !== null) {
                                    $paramTypes[$param->var->name] = $pType;
                                }
                                if ($param->flags !== 0) {
                                    $properties[$param->var->name] = $pType;
                                }
                            }
                        }

                        if (isset($methods[$methodLower])) {
                            $ambiguousMethods[$methodLower] = true;
                            $diagnostics[] = "Duplicate method declaration '{$methodQualified}' at '{$logicalPath}:{$member->getStartLine()}'; symbol resolution marked ambiguous.";
                        } else {
                            $methods[$methodLower] = [
                                'name' => $methodName,
                                'nodeId' => $methodNodeId,
                                'returnType' => self::resolveTypeToLowerFqcn($member->returnType, $classKey, $classIsFinal),
                                'isFinal' => $member->isFinal(),
                                'isPrivate' => $member->isPrivate(),
                                'params' => self::extractParamSignatures($member->params),
                            ];
                        }

                        if ($member->stmts !== null) {
                            $bodyStmts = array_values($member->stmts);
                            $this->scanForConditionalDeclarations(
                                nodes: $bodyStmts,
                                currentNamespace: $currentNamespace,
                                logicalPath: $logicalPath,
                                ambiguousClassSymbols: $ambiguousClassSymbols,
                                ambiguousFunctionSymbols: $ambiguousFunctionSymbols,
                                unresolvedReferences: $unresolvedReferences,
                                hasUnsupportedStructuralConstruct: $hasUnsupportedStructuralConstruct,
                                diagnostics: $diagnostics,
                            );

                            $callableBindings[] = [
                                'callerNodeId' => $methodNodeId,
                                'enclosingClassLower' => $classKey,
                                'enclosingClassIsFinal' => $classIsFinal,
                                'enclosingNamespace' => $currentNamespace,
                                'paramTypes' => $paramTypes,
                                'stmts' => $bodyStmts,
                            ];
                        }
                    }
                }

                $classDeclarationsByLower[$classKey][] = $classNodeId;
                if (count($classDeclarationsByLower[$classKey]) > 1 || isset($ambiguousClassSymbols[$classKey])) {
                    $ambiguousClassSymbols[$classKey] = true;
                    $diagnostics[] = "Duplicate or ambiguous class declaration '{$fqcn}' at '{$logicalPath}:{$stmt->getStartLine()}'; static call resolution for this class is disabled.";
                } else {
                    $classSymbols[$classKey] = [
                        'fqcn' => $fqcn,
                        'nodeId' => $classNodeId,
                        'isFinal' => $classIsFinal,
                        'extends' => $extendsLower,
                        'methods' => $methods,
                        'ambiguousMethods' => $ambiguousMethods,
                        'properties' => $properties,
                    ];
                }

                continue;
            }

            if ($stmt instanceof Function_) {
                $fqfn = $stmt->namespacedName !== null
                    ? ltrim($stmt->namespacedName->toString(), '\\')
                    : ($currentNamespace !== '' ? $currentNamespace.'\\'.$stmt->name->toString() : $stmt->name->toString());

                $fnNodeId = self::uniqueNodeId("function:{$fqfn}", $logicalPath, $stmt->getStartLine(), $refsById);
                $fnRange = self::nodeRange($snapshot, $logicalPath, $entry, $stmt);

                if (count($nodes) >= $limits->maxNodes) {
                    $truncated = true;
                    $fileTruncated = true;
                    $diagnostics[] = "Node limit ({$limits->maxNodes}) reached while adding function '{$fqfn}'.";

                    return;
                }

                $fnRef = new StructureRef($snapshot, $fnNodeId);
                $nodes[] = new StructureNode($fnRef, StructureType::FunctionDefinition, $fnRange);
                $refsById[$fnNodeId] = $fnRef;
                $nodeMetadataById[$fnNodeId] = new ExtractedNodeMetadata($fnNodeId, $fqfn);

                $this->addContainsEdge($fileRef, $fnRef, $edges, $usedEdgeIds, $limits, $truncated, $fileTruncated, $diagnostics);

                $paramTypes = [];
                foreach ($stmt->params as $param) {
                    if ($param->var instanceof Expr\Variable && is_string($param->var->name)) {
                        $pType = self::resolveTypeToLowerFqcn($param->type, null, false);
                        if ($pType !== null) {
                            $paramTypes[$param->var->name] = $pType;
                        }
                    }
                }

                $fnKey = strtolower($fqfn);
                $functionDeclarationsByLower[$fnKey][] = $fnNodeId;
                if (count($functionDeclarationsByLower[$fnKey]) > 1 || isset($ambiguousFunctionSymbols[$fnKey])) {
                    $ambiguousFunctionSymbols[$fnKey] = true;
                    $diagnostics[] = "Duplicate or ambiguous function declaration '{$fqfn}' at '{$logicalPath}:{$stmt->getStartLine()}'; static call resolution for this function is disabled.";
                } else {
                    $functionSymbols[$fnKey] = [
                        'fqfn' => $fqfn,
                        'nodeId' => $fnNodeId,
                        'returnType' => self::resolveTypeToLowerFqcn($stmt->returnType, null, false),
                        'params' => self::extractParamSignatures($stmt->params),
                    ];
                }

                $bodyStmts = array_values($stmt->stmts);
                $this->scanForConditionalDeclarations(
                    nodes: $bodyStmts,
                    currentNamespace: $currentNamespace,
                    logicalPath: $logicalPath,
                    ambiguousClassSymbols: $ambiguousClassSymbols,
                    ambiguousFunctionSymbols: $ambiguousFunctionSymbols,
                    unresolvedReferences: $unresolvedReferences,
                    hasUnsupportedStructuralConstruct: $hasUnsupportedStructuralConstruct,
                    diagnostics: $diagnostics,
                );

                $callableBindings[] = [
                    'callerNodeId' => $fnNodeId,
                    'enclosingClassLower' => null,
                    'enclosingClassIsFinal' => false,
                    'enclosingNamespace' => $currentNamespace,
                    'paramTypes' => $paramTypes,
                    'stmts' => $bodyStmts,
                ];

                continue;
            }

            if (! $stmt instanceof Stmt\Use_ && ! $stmt instanceof Stmt\GroupUse && ! $stmt instanceof Stmt\Declare_ && ! $stmt instanceof Stmt\Nop) {
                $this->scanForConditionalDeclarations(
                    nodes: [$stmt],
                    currentNamespace: $currentNamespace,
                    logicalPath: $logicalPath,
                    ambiguousClassSymbols: $ambiguousClassSymbols,
                    ambiguousFunctionSymbols: $ambiguousFunctionSymbols,
                    unresolvedReferences: $unresolvedReferences,
                    hasUnsupportedStructuralConstruct: $hasUnsupportedStructuralConstruct,
                    diagnostics: $diagnostics,
                );

                $lastIdx = count($topLevelBlocks) - 1;
                if ($lastIdx >= 0 && $topLevelBlocks[$lastIdx]['namespace'] === $currentNamespace) {
                    $topLevelBlocks[$lastIdx]['stmts'][] = $stmt;
                } else {
                    $topLevelBlocks[] = ['namespace' => $currentNamespace, 'stmts' => [$stmt]];
                }
            }
        }
    }

    /**
     * @param  list<Node>  $nodes
     * @param  array<string, true>  $ambiguousClassSymbols
     * @param  array<string, true>  $ambiguousFunctionSymbols
     * @param  list<UnresolvedReference>  $unresolvedReferences
     * @param  list<string>  $diagnostics
     */
    private function scanForConditionalDeclarations(
        array $nodes,
        string $currentNamespace,
        string $logicalPath,
        array &$ambiguousClassSymbols,
        array &$ambiguousFunctionSymbols,
        array &$unresolvedReferences,
        bool &$hasUnsupportedStructuralConstruct,
        array &$diagnostics,
    ): void {
        foreach ($nodes as $node) {
            if ($node instanceof Class_) {
                if ($node->name !== null) {
                    $fqcn = $node->namespacedName !== null
                        ? ltrim($node->namespacedName->toString(), '\\')
                        : ($currentNamespace !== '' ? $currentNamespace.'\\'.$node->name->toString() : $node->name->toString());
                    $line = max(1, $node->getStartLine());
                    $ambiguousClassSymbols[strtolower($fqcn)] = true;
                    $hasUnsupportedStructuralConstruct = true;
                    $unresolvedReferences[] = new UnresolvedReference($logicalPath, $line, "class {$fqcn}", 'conditional_declaration_unsupported');
                    $diagnostics[] = "Conditional or nested class declaration '{$fqcn}' at '{$logicalPath}:{$line}' cannot be statically guaranteed; symbol marked ambiguous.";
                }

                continue;
            }

            if ($node instanceof Function_) {
                $fqfn = $node->namespacedName !== null
                    ? ltrim($node->namespacedName->toString(), '\\')
                    : ($currentNamespace !== '' ? $currentNamespace.'\\'.$node->name->toString() : $node->name->toString());
                $line = max(1, $node->getStartLine());
                $ambiguousFunctionSymbols[strtolower($fqfn)] = true;
                $hasUnsupportedStructuralConstruct = true;
                $unresolvedReferences[] = new UnresolvedReference($logicalPath, $line, "function {$fqfn}", 'conditional_declaration_unsupported');
                $diagnostics[] = "Conditional or nested function declaration '{$fqfn}' at '{$logicalPath}:{$line}' cannot be statically guaranteed; symbol marked ambiguous.";

                continue;
            }

            if ($node instanceof Trait_ || $node instanceof Interface_ || $node instanceof Enum_) {
                $kind = match (true) {
                    $node instanceof Trait_ => 'trait',
                    $node instanceof Interface_ => 'interface',
                    default => 'enum',
                };
                $shortName = $node->name !== null ? $node->name->toString() : '<anonymous>';
                $fqn = $node->namespacedName !== null
                    ? ltrim($node->namespacedName->toString(), '\\')
                    : ($currentNamespace !== '' ? $currentNamespace.'\\'.$shortName : $shortName);
                $line = max(1, $node->getStartLine());
                $ambiguousClassSymbols[strtolower($fqn)] = true;
                $hasUnsupportedStructuralConstruct = true;
                $unresolvedReferences[] = new UnresolvedReference($logicalPath, $line, "{$kind} {$fqn}", 'conditional_declaration_unsupported');
                $diagnostics[] = "Conditional or nested {$kind} declaration '{$fqn}' at '{$logicalPath}:{$line}' is unsupported.";

                continue;
            }

            if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
                continue;
            }

            $children = self::childNodes($node);
            if ($children !== []) {
                $this->scanForConditionalDeclarations(
                    nodes: $children,
                    currentNamespace: $currentNamespace,
                    logicalPath: $logicalPath,
                    ambiguousClassSymbols: $ambiguousClassSymbols,
                    ambiguousFunctionSymbols: $ambiguousFunctionSymbols,
                    unresolvedReferences: $unresolvedReferences,
                    hasUnsupportedStructuralConstruct: $hasUnsupportedStructuralConstruct,
                    diagnostics: $diagnostics,
                );
            }
        }
    }

    /**
     * @param  list<Stmt>  $stmts
     * @param  array<string, string>  $varTypes
     * @param  array<string, true>  $aliasedVars
     */
    private function scanStatementsForCalls(array $stmts, array &$varTypes, array &$aliasedVars, CallScanContext $ctx): void
    {
        foreach ($stmts as $stmt) {
            $this->scanNodeForCalls($stmt, $varTypes, $aliasedVars, $ctx);
        }
    }

    /**
     * @param  array<string, string>  $varTypes
     * @param  array<string, true>  $aliasedVars
     */
    private function scanNodeForCalls(Node $node, array &$varTypes, array &$aliasedVars, CallScanContext $ctx): void
    {
        $ctx->limits->checkpoint();
        if (
            $node instanceof Class_
            || $node instanceof Function_
            || $node instanceof Trait_
            || $node instanceof Interface_
            || $node instanceof Enum_
        ) {
            return;
        }

        // CE-02 & CE-R2-03: Closures and arrow functions are isolated scopes.
        // Any variable captured by reference (`use (&$x)`) is permanently tainted in `$aliasedVars`
        // so neither current uses nor later simple reassignments can treat it as a confirmed type.
        if ($node instanceof Expr\Closure || $node instanceof Expr\ArrowFunction) {
            if ($node instanceof Expr\Closure) {
                foreach ($node->uses as $use) {
                    if ($use->byRef && is_string($use->var->name) && $use->var->name !== 'this') {
                        $aliasedVars[$use->var->name] = true;
                        unset($varTypes[$use->var->name]);
                    }
                }
            }

            $line = max(1, $node->getStartLine());
            $kind = $node instanceof Expr\ArrowFunction ? 'arrow_function' : 'closure';
            $summary = $node instanceof Expr\ArrowFunction
                ? ($node->static ? 'static fn(...) => ...' : 'fn(...) => ...')
                : ($node->static ? 'static function(...) { ... }' : 'function(...) { ... }');

            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $summary, "unsupported_{$kind}_scope");
            $ctx->diagnostics[] = "Unsupported {$kind} scope at '{$ctx->logicalPath}:{$line}'; internal calls are not attributed to enclosing scope.";

            return;
        }

        // CE-04 & CE-R2-02: `new` expressions (anonymous class vs normal constructor call).
        if ($node instanceof Expr\New_) {
            if ($node->class instanceof Class_) {
                foreach ($node->args as $arg) {
                    $this->scanNodeForCalls($arg, $varTypes, $aliasedVars, $ctx);
                }
                self::invalidateCallArgs($node->args, null, $varTypes);

                $line = max(1, $node->getStartLine());
                $endLine = max($line, $node->getEndLine());
                $ctx->hasUnsupportedStructuralConstruct = true;
                $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, 'new class { ... }', 'unsupported_anonymous_class');
                $ctx->diagnostics[] = "Unsupported anonymous class at '{$ctx->logicalPath}:{$line}-{$endLine}' is omitted from the graph; coverage downgraded to partial.";

                return;
            }

            if ($node->class instanceof Expr) {
                $this->scanNodeForCalls($node->class, $varTypes, $aliasedVars, $ctx);
            }
            foreach ($node->args as $arg) {
                $this->scanNodeForCalls($arg, $varTypes, $aliasedVars, $ctx);
            }
            $ctorParams = $this->resolveConstructorParams($node->class, $ctx);
            self::invalidateCallArgs($node->args, $ctorParams, $varTypes);

            return;
        }

        // CE-01a & CE-R2-03: Simple assignment — evaluate RHS first, then update only if not aliased.
        if ($node instanceof Expr\Assign) {
            $this->scanNodeForCalls($node->expr, $varTypes, $aliasedVars, $ctx);

            if ($node->var instanceof Expr\Variable && is_string($node->var->name)) {
                $varName = $node->var->name;
                $inferred = $this->inferExprType($node->expr, $varTypes, $ctx);
                if ($inferred !== null && ! isset($aliasedVars[$varName])) {
                    $varTypes[$varName] = $inferred;
                } else {
                    unset($varTypes[$varName]);
                }
            } else {
                $this->scanNodeForCalls($node->var, $varTypes, $aliasedVars, $ctx);
                self::invalidateAssignedTargetVars($node->var, $varTypes);
            }

            return;
        }

        // Reference assignment ($a = &$b): taint both sides in `$aliasedVars` and invalidate.
        if ($node instanceof Expr\AssignRef) {
            $this->scanNodeForCalls($node->expr, $varTypes, $aliasedVars, $ctx);
            if (! ($node->var instanceof Expr\Variable && is_string($node->var->name))) {
                $this->scanNodeForCalls($node->var, $varTypes, $aliasedVars, $ctx);
            }
            self::taintAliasedTargetVars($node->var, $varTypes, $aliasedVars);
            self::taintAliasedTargetVars($node->expr, $varTypes, $aliasedVars);

            return;
        }

        // Compound assignment & inc/dec: conservatively invalidate LHS.
        if ($node instanceof Expr\AssignOp) {
            $this->scanNodeForCalls($node->expr, $varTypes, $aliasedVars, $ctx);
            if (! ($node->var instanceof Expr\Variable && is_string($node->var->name))) {
                $this->scanNodeForCalls($node->var, $varTypes, $aliasedVars, $ctx);
            }
            self::invalidateAssignedTargetVars($node->var, $varTypes);

            return;
        }

        if ($node instanceof Expr\PreInc || $node instanceof Expr\PostInc || $node instanceof Expr\PreDec || $node instanceof Expr\PostDec) {
            if (! ($node->var instanceof Expr\Variable && is_string($node->var->name))) {
                $this->scanNodeForCalls($node->var, $varTypes, $aliasedVars, $ctx);
            }
            self::invalidateAssignedTargetVars($node->var, $varTypes);

            return;
        }

        if ($node instanceof Stmt\Unset_) {
            foreach ($node->vars as $v) {
                $this->scanNodeForCalls($v, $varTypes, $aliasedVars, $ctx);
                self::invalidateAssignedTargetVars($v, $varTypes);
            }

            return;
        }

        if ($node instanceof Stmt\Global_) {
            foreach ($node->vars as $v) {
                self::taintAliasedTargetVars($v, $varTypes, $aliasedVars);
            }

            return;
        }

        if ($node instanceof Stmt\Static_) {
            foreach ($node->vars as $sv) {
                if ($sv->default !== null) {
                    $this->scanNodeForCalls($sv->default, $varTypes, $aliasedVars, $ctx);
                }
                if (is_string($sv->var->name)) {
                    unset($varTypes[$sv->var->name]);
                }
            }

            return;
        }

        // CE-01b: `if` / `elseif` / `else` with isolated per-branch environments.
        if ($node instanceof Stmt\If_) {
            $this->scanNodeForCalls($node->cond, $varTypes, $aliasedVars, $ctx);
            $fallthroughEnv = $varTypes;
            $fallthroughAliased = $aliasedVars;
            /** @var list<array<string, string>> $branchEnvs */
            $branchEnvs = [];
            /** @var list<array<string, true>> $branchAliased */
            $branchAliased = [];

            $ifEnv = $fallthroughEnv;
            $ifAliased = $fallthroughAliased;
            $this->scanStatementsForCalls($node->stmts, $ifEnv, $ifAliased, $ctx);
            $branchEnvs[] = $ifEnv;
            $branchAliased[] = $ifAliased;

            foreach ($node->elseifs as $elseif) {
                $this->scanNodeForCalls($elseif->cond, $fallthroughEnv, $fallthroughAliased, $ctx);
                $eiEnv = $fallthroughEnv;
                $eiAliased = $fallthroughAliased;
                $this->scanStatementsForCalls($elseif->stmts, $eiEnv, $eiAliased, $ctx);
                $branchEnvs[] = $eiEnv;
                $branchAliased[] = $eiAliased;
            }

            if ($node->else !== null) {
                $elseEnv = $fallthroughEnv;
                $elseAliased = $fallthroughAliased;
                $this->scanStatementsForCalls($node->else->stmts, $elseEnv, $elseAliased, $ctx);
                $branchEnvs[] = $elseEnv;
                $branchAliased[] = $elseAliased;
            } else {
                $branchEnvs[] = $fallthroughEnv;
                $branchAliased[] = $fallthroughAliased;
            }

            [$varTypes, $aliasedVars] = self::joinBranchEnvs($branchEnvs, $branchAliased);

            return;
        }

        // CE-R2-04: `switch` evaluates `case` conditions sequentially in top-to-bottom order.
        if ($node instanceof Stmt\Switch_) {
            $this->scanNodeForCalls($node->cond, $varTypes, $aliasedVars, $ctx);
            $condEnv = $varTypes;
            $condAliased = $aliasedVars;
            /** @var list<array<string, string>> $branchEnvs */
            $branchEnvs = [];
            /** @var list<array<string, true>> $branchAliased */
            $branchAliased = [];
            /** @var ?array<string, string> $carryEnv */
            $carryEnv = null;
            /** @var ?array<string, true> $carryAliased */
            $carryAliased = null;
            $hasDefault = false;

            foreach ($node->cases as $case) {
                if ($case->cond !== null) {
                    // Sequential case condition evaluation mutates `$condEnv` / `$condAliased`!
                    $this->scanNodeForCalls($case->cond, $condEnv, $condAliased, $ctx);
                } else {
                    $hasDefault = true;
                }

                if ($carryEnv === null || $carryAliased === null) {
                    $caseEnv = $condEnv;
                    $caseAliased = $condAliased;
                } else {
                    [$caseEnv, $caseAliased] = self::joinBranchEnvs([$condEnv, $carryEnv], [$condAliased, $carryAliased]);
                }

                $this->scanStatementsForCalls($case->stmts, $caseEnv, $caseAliased, $ctx);

                if (self::stmtsEndWithBreakOrExit($case->stmts)) {
                    $branchEnvs[] = $caseEnv;
                    $branchAliased[] = $caseAliased;
                    $carryEnv = null;
                    $carryAliased = null;
                } else {
                    $carryEnv = $caseEnv;
                    $carryAliased = $caseAliased;
                }
            }

            if ($carryEnv !== null && $carryAliased !== null) {
                $branchEnvs[] = $carryEnv;
                $branchAliased[] = $carryAliased;
            }
            if (! $hasDefault) {
                $branchEnvs[] = $condEnv;
                $branchAliased[] = $condAliased;
            }

            if ($branchEnvs !== []) {
                [$varTypes, $aliasedVars] = self::joinBranchEnvs($branchEnvs, $branchAliased);
            } else {
                $varTypes = $condEnv;
                $aliasedVars = $condAliased;
            }

            return;
        }

        // Match expression with sequential arm condition evaluation and isolated bodies.
        if ($node instanceof Expr\Match_) {
            $this->scanNodeForCalls($node->cond, $varTypes, $aliasedVars, $ctx);
            $condEnv = $varTypes;
            $condAliased = $aliasedVars;
            /** @var list<array<string, string>> $armEnvs */
            $armEnvs = [];
            /** @var list<array<string, true>> $armAliased */
            $armAliased = [];

            foreach ($node->arms as $arm) {
                if ($arm->conds !== null) {
                    foreach ($arm->conds as $armCond) {
                        $this->scanNodeForCalls($armCond, $condEnv, $condAliased, $ctx);
                    }
                }
                $armEnv = $condEnv;
                $armAl = $condAliased;
                $this->scanNodeForCalls($arm->body, $armEnv, $armAl, $ctx);
                $armEnvs[] = $armEnv;
                $armAliased[] = $armAl;
            }

            if ($armEnvs !== []) {
                [$varTypes, $aliasedVars] = self::joinBranchEnvs($armEnvs, $armAliased);
            } else {
                $varTypes = $condEnv;
                $aliasedVars = $condAliased;
            }

            return;
        }

        // Loops: conservatively invalidate all loop-modified variables before and after scanning.
        if ($node instanceof Stmt\While_ || $node instanceof Stmt\Do_ || $node instanceof Stmt\For_ || $node instanceof Stmt\Foreach_) {
            if ($node instanceof Stmt\For_) {
                foreach ($node->init as $initExpr) {
                    $this->scanNodeForCalls($initExpr, $varTypes, $aliasedVars, $ctx);
                }
            } elseif ($node instanceof Stmt\Foreach_) {
                $this->scanNodeForCalls($node->expr, $varTypes, $aliasedVars, $ctx);
                if ($node->byRef) {
                    self::taintAliasedTargetVars($node->valueVar, $varTypes, $aliasedVars);
                }
            }

            $modifiedVars = self::collectModifiedVarNames([$node]);
            $varTypes = self::unsetVarNames($varTypes, $modifiedVars);
            $loopEnv = $varTypes;
            $loopAliased = $aliasedVars;

            if ($node instanceof Stmt\While_) {
                $this->scanNodeForCalls($node->cond, $loopEnv, $loopAliased, $ctx);
                $this->scanStatementsForCalls($node->stmts, $loopEnv, $loopAliased, $ctx);
            } elseif ($node instanceof Stmt\Do_) {
                $this->scanStatementsForCalls($node->stmts, $loopEnv, $loopAliased, $ctx);
                $this->scanNodeForCalls($node->cond, $loopEnv, $loopAliased, $ctx);
            } elseif ($node instanceof Stmt\For_) {
                foreach ($node->cond as $condExpr) {
                    $this->scanNodeForCalls($condExpr, $loopEnv, $loopAliased, $ctx);
                }
                $this->scanStatementsForCalls($node->stmts, $loopEnv, $loopAliased, $ctx);
                foreach ($node->loop as $loopExpr) {
                    $this->scanNodeForCalls($loopExpr, $loopEnv, $loopAliased, $ctx);
                }
            } else {
                $this->scanStatementsForCalls($node->stmts, $loopEnv, $loopAliased, $ctx);
            }

            $aliasedVars += $loopAliased;
            foreach (array_keys($aliasedVars) as $alName) {
                unset($varTypes[$alName]);
            }

            return;
        }

        // Try / catch / finally with conservative exception-path invalidation.
        if ($node instanceof Stmt\TryCatch) {
            $baseEnv = $varTypes;
            $baseAliased = $aliasedVars;
            $tryModified = self::collectModifiedVarNames($node->stmts);

            $tryEnv = $baseEnv;
            $tryAliased = $baseAliased;
            $this->scanStatementsForCalls($node->stmts, $tryEnv, $tryAliased, $ctx);

            /** @var list<array<string, string>> $branchEnvs */
            $branchEnvs = [$tryEnv];
            /** @var list<array<string, true>> $branchAliased */
            $branchAliased = [$tryAliased];
            /** @var list<string> $allCatchModified */
            $allCatchModified = [];

            foreach ($node->catches as $catch) {
                $catchEnv = self::unsetVarNames($baseEnv, $tryModified);
                $catchAliased = $baseAliased + $tryAliased;
                if ($catch->var instanceof Expr\Variable && is_string($catch->var->name)) {
                    $allCatchModified[] = $catch->var->name;
                    if (count($catch->types) === 1 && ! isset($catchAliased[$catch->var->name])) {
                        $cType = self::resolveTypeToLowerFqcn($catch->types[0], $ctx->enclosingClassLower, $ctx->enclosingClassIsFinal);
                        if ($cType !== null) {
                            $catchEnv[$catch->var->name] = $cType;
                        } else {
                            unset($catchEnv[$catch->var->name]);
                        }
                    } else {
                        unset($catchEnv[$catch->var->name]);
                    }
                }
                $allCatchModified = [...$allCatchModified, ...self::collectModifiedVarNames($catch->stmts)];
                $this->scanStatementsForCalls($catch->stmts, $catchEnv, $catchAliased, $ctx);
                $branchEnvs[] = $catchEnv;
                $branchAliased[] = $catchAliased;
            }

            [$varTypes, $aliasedVars] = self::joinBranchEnvs($branchEnvs, $branchAliased);

            if ($node->finally !== null) {
                $finallyEnv = self::unsetVarNames($varTypes, [...$tryModified, ...$allCatchModified]);
                $finallyAliased = $aliasedVars;
                $this->scanStatementsForCalls($node->finally->stmts, $finallyEnv, $finallyAliased, $ctx);
                $varTypes = $finallyEnv;
                $aliasedVars = $finallyAliased;
            }

            return;
        }

        // Ternary conditional expression.
        if ($node instanceof Expr\Ternary) {
            $this->scanNodeForCalls($node->cond, $varTypes, $aliasedVars, $ctx);
            $ifEnv = $varTypes;
            $ifAliased = $aliasedVars;
            if ($node->if !== null) {
                $this->scanNodeForCalls($node->if, $ifEnv, $ifAliased, $ctx);
            }
            $elseEnv = $varTypes;
            $elseAliased = $aliasedVars;
            $this->scanNodeForCalls($node->else, $elseEnv, $elseAliased, $ctx);
            [$varTypes, $aliasedVars] = self::joinBranchEnvs([$ifEnv, $elseEnv], [$ifAliased, $elseAliased]);

            return;
        }

        // Short-circuit binary operators: RHS may not execute.
        if (
            $node instanceof Expr\BinaryOp\BooleanAnd
            || $node instanceof Expr\BinaryOp\BooleanOr
            || $node instanceof Expr\BinaryOp\LogicalAnd
            || $node instanceof Expr\BinaryOp\LogicalOr
            || $node instanceof Expr\BinaryOp\Coalesce
        ) {
            $this->scanNodeForCalls($node->left, $varTypes, $aliasedVars, $ctx);
            $rightEnv = $varTypes;
            $rightAliased = $aliasedVars;
            $this->scanNodeForCalls($node->right, $rightEnv, $rightAliased, $ctx);
            [$varTypes, $aliasedVars] = self::joinBranchEnvs([$varTypes, $rightEnv], [$aliasedVars, $rightAliased]);

            return;
        }

        // CE-R2-02: Method / Static / Function calls share unified by-ref & unknown-callable argument invalidation.
        if ($node instanceof Expr\MethodCall || $node instanceof Expr\NullsafeMethodCall) {
            $resolvedParams = $this->handleMethodCall($node, $varTypes, $ctx);
            $this->scanNodeForCalls($node->var, $varTypes, $aliasedVars, $ctx);
            if ($node->name instanceof Expr) {
                $this->scanNodeForCalls($node->name, $varTypes, $aliasedVars, $ctx);
            }
            foreach ($node->args as $arg) {
                $this->scanNodeForCalls($arg, $varTypes, $aliasedVars, $ctx);
            }
            self::invalidateCallArgs($node->args, $resolvedParams, $varTypes);

            return;
        }

        if ($node instanceof Expr\StaticCall) {
            $resolvedParams = $this->handleStaticCall($node, $ctx);
            if ($node->class instanceof Expr) {
                $this->scanNodeForCalls($node->class, $varTypes, $aliasedVars, $ctx);
            }
            if ($node->name instanceof Expr) {
                $this->scanNodeForCalls($node->name, $varTypes, $aliasedVars, $ctx);
            }
            foreach ($node->args as $arg) {
                $this->scanNodeForCalls($arg, $varTypes, $aliasedVars, $ctx);
            }
            self::invalidateCallArgs($node->args, $resolvedParams, $varTypes);

            return;
        }

        if ($node instanceof Expr\FuncCall) {
            $resolvedParams = $this->handleFuncCall($node, $ctx);
            if ($node->name instanceof Expr) {
                $this->scanNodeForCalls($node->name, $varTypes, $aliasedVars, $ctx);
            }
            foreach ($node->args as $arg) {
                $this->scanNodeForCalls($arg, $varTypes, $aliasedVars, $ctx);
            }
            self::invalidateCallArgs($node->args, $resolvedParams, $varTypes);

            if ($node->name instanceof Name) {
                $shortName = strtolower($node->name->getLast());
                if ($shortName === 'extract' || $shortName === 'parse_str') {
                    $varTypes = isset($varTypes['this']) ? ['this' => $varTypes['this']] : [];
                }
            }

            return;
        }

        foreach (self::childNodes($node) as $child) {
            $this->scanNodeForCalls($child, $varTypes, $aliasedVars, $ctx);
        }
    }

    /**
     * @param  array<string, string>  $varTypes
     * @return list<array{name: string, byRef: bool, variadic: bool}>|null
     */
    private function handleMethodCall(Expr\MethodCall|Expr\NullsafeMethodCall $call, array $varTypes, CallScanContext $ctx): ?array
    {
        $line = max(1, $call->getStartLine());
        $exprText = $this->formatExpr($call);

        if (! $call->name instanceof Identifier) {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'dynamic_call');

            return null;
        }

        $methodLower = strtolower($call->name->toString());
        $receiverClassLower = $this->inferExprType($call->var, $varTypes, $ctx);

        if ($receiverClassLower === null) {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'untyped_receiver');

            return null;
        }

        if (isset($ctx->ambiguousClassSymbols[$receiverClassLower])) {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'ambiguous_class_symbol');

            return null;
        }

        if (! isset($ctx->classSymbols[$receiverClassLower])) {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'external_builtin_type');

            return null;
        }

        if (isset($ctx->classSymbols[$receiverClassLower]['ambiguousMethods'][$methodLower])) {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'ambiguous_method_symbol');

            return null;
        }

        $targetMethod = $ctx->classSymbols[$receiverClassLower]['methods'][$methodLower] ?? null;
        if ($targetMethod === null) {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'unknown_method_on_class');

            return null;
        }

        $isExactInstantiation = $call->var instanceof Expr\New_
            && $call->var->class instanceof Name
            && strtolower(ltrim($call->var->class->toString(), '\\')) !== 'static';

        if (
            ! $isExactInstantiation
            && ! $targetMethod['isPrivate']
            && isset($ctx->overriddenMethodsByClass[$receiverClassLower][$methodLower])
        ) {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'polymorphic_overridden_method');

            return null;
        }

        $targetRef = $ctx->refsById[$targetMethod['nodeId']] ?? null;
        if ($targetRef === null) {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'target_node_truncated');

            return $targetMethod['params'];
        }

        $this->addCallsEdge(
            $ctx->callerRef,
            $targetRef,
            new SourceRange($ctx->snapshot, $ctx->logicalPath, $line, max($line, $call->getEndLine()), $ctx->contentSha256),
            $ctx,
        );

        return $targetMethod['params'];
    }

    /**
     * @return list<array{name: string, byRef: bool, variadic: bool}>|null
     */
    private function handleStaticCall(Expr\StaticCall $call, CallScanContext $ctx): ?array
    {
        $line = max(1, $call->getStartLine());
        $exprText = $this->formatExpr($call);

        if (! $call->class instanceof Name || ! $call->name instanceof Identifier) {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'dynamic_call');

            return null;
        }

        $methodLower = strtolower($call->name->toString());
        $classRaw = strtolower(ltrim($call->class->toString(), '\\'));

        if ($classRaw === 'self') {
            $targetClassLower = $ctx->enclosingClassLower;
        } elseif ($classRaw === 'static') {
            // CE-R2-01: `private` alone is NEVER sufficient for `static::` uniqueness because a subclass
            // may declare a public/protected method of the same name. Allow static resolution ONLY when
            // the enclosing class is `final` OR the target method is non-private `final`.
            if ($ctx->enclosingClassLower === null || isset($ctx->ambiguousClassSymbols[$ctx->enclosingClassLower])) {
                $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'late_static_binding_ambiguous');

                return null;
            }
            $enclosingInfo = $ctx->classSymbols[$ctx->enclosingClassLower] ?? null;
            $enclosingMethod = $enclosingInfo !== null ? ($enclosingInfo['methods'][$methodLower] ?? null) : null;
            $uniquenessGuaranteed = $enclosingInfo !== null
                && ! isset($enclosingInfo['ambiguousMethods'][$methodLower])
                && $enclosingMethod !== null
                && ($enclosingInfo['isFinal'] || ($enclosingMethod['isFinal'] && ! $enclosingMethod['isPrivate']));

            if (! $uniquenessGuaranteed) {
                $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'late_static_binding_ambiguous');

                return null;
            }
            $targetClassLower = $ctx->enclosingClassLower;
        } elseif ($classRaw === 'parent') {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'parent_static_call_unsupported');

            return null;
        } else {
            $targetClassLower = $classRaw;
        }

        if ($targetClassLower === null) {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'external_or_unknown_class');

            return null;
        }

        if (isset($ctx->ambiguousClassSymbols[$targetClassLower])) {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'ambiguous_class_symbol');

            return null;
        }

        if (! isset($ctx->classSymbols[$targetClassLower])) {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'external_or_unknown_class');

            return null;
        }

        if (isset($ctx->classSymbols[$targetClassLower]['ambiguousMethods'][$methodLower])) {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'ambiguous_method_symbol');

            return null;
        }

        $targetMethod = $ctx->classSymbols[$targetClassLower]['methods'][$methodLower] ?? null;
        if ($targetMethod === null) {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'unknown_method_on_class');

            return null;
        }

        $targetRef = $ctx->refsById[$targetMethod['nodeId']] ?? null;
        if ($targetRef === null) {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'target_node_truncated');

            return $targetMethod['params'];
        }

        $this->addCallsEdge(
            $ctx->callerRef,
            $targetRef,
            new SourceRange($ctx->snapshot, $ctx->logicalPath, $line, max($line, $call->getEndLine()), $ctx->contentSha256),
            $ctx,
        );

        return $targetMethod['params'];
    }

    /**
     * @return list<array{name: string, byRef: bool, variadic: bool}>|null
     */
    private function handleFuncCall(Expr\FuncCall $call, CallScanContext $ctx): ?array
    {
        $line = max(1, $call->getStartLine());
        $exprText = $this->formatExpr($call);

        if (! $call->name instanceof Name) {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'dynamic_call');

            return null;
        }

        $resolution = $this->resolveFunctionSymbol($call->name, $ctx->enclosingNamespace, $ctx->functionSymbols, $ctx->ambiguousFunctionSymbols);
        if ($resolution['status'] === 'ambiguous') {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'ambiguous_function_symbol');

            return null;
        }

        if ($resolution['status'] === 'not_found') {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'external_or_unknown_function');

            return null;
        }

        $targetFn = $resolution['symbol'];
        $targetRef = $ctx->refsById[$targetFn['nodeId']] ?? null;
        if ($targetRef === null) {
            $ctx->unresolvedReferences[] = new UnresolvedReference($ctx->logicalPath, $line, $exprText, 'target_node_truncated');

            return $targetFn['params'];
        }

        $this->addCallsEdge(
            $ctx->callerRef,
            $targetRef,
            new SourceRange($ctx->snapshot, $ctx->logicalPath, $line, max($line, $call->getEndLine()), $ctx->contentSha256),
            $ctx,
        );

        return $targetFn['params'];
    }

    /**
     * @return list<array{name: string, byRef: bool, variadic: bool}>|null
     */
    private function resolveConstructorParams(Node $classNode, CallScanContext $ctx): ?array
    {
        if (! $classNode instanceof Name) {
            return null;
        }

        $raw = strtolower(ltrim($classNode->toString(), '\\'));
        if ($raw === 'self') {
            $clsKey = $ctx->enclosingClassLower;
        } elseif ($raw === 'static') {
            $clsKey = $ctx->enclosingClassIsFinal ? $ctx->enclosingClassLower : null;
        } elseif ($raw === 'parent') {
            return null;
        } else {
            $clsKey = $raw;
        }

        if ($clsKey === null || isset($ctx->ambiguousClassSymbols[$clsKey]) || ! isset($ctx->classSymbols[$clsKey])) {
            return null;
        }

        $info = $ctx->classSymbols[$clsKey];
        if (isset($info['ambiguousMethods']['__construct'])) {
            return null;
        }
        if (isset($info['methods']['__construct'])) {
            return $info['methods']['__construct']['params'];
        }

        return $info['extends'] === null ? [] : null;
    }

    /**
     * @param  array<string, string>  $varTypes
     */
    private function inferExprType(Expr $expr, array $varTypes, CallScanContext $ctx): ?string
    {
        if ($expr instanceof Expr\Variable && is_string($expr->name)) {
            return $varTypes[$expr->name] ?? null;
        }

        if ($expr instanceof Expr\New_ && $expr->class instanceof Name) {
            $raw = strtolower(ltrim($expr->class->toString(), '\\'));
            if ($raw === 'self') {
                return $ctx->enclosingClassLower;
            }
            if ($raw === 'static') {
                return $ctx->enclosingClassIsFinal ? $ctx->enclosingClassLower : null;
            }

            return $raw;
        }

        if (($expr instanceof Expr\PropertyFetch || $expr instanceof Expr\NullsafePropertyFetch) && $expr->name instanceof Identifier) {
            $ownerType = $this->inferExprType($expr->var, $varTypes, $ctx);
            if ($ownerType === null || isset($ctx->ambiguousClassSymbols[$ownerType]) || ! isset($ctx->classSymbols[$ownerType])) {
                return null;
            }

            return $ctx->classSymbols[$ownerType]['properties'][$expr->name->toString()] ?? null;
        }

        if (($expr instanceof Expr\MethodCall || $expr instanceof Expr\NullsafeMethodCall) && $expr->name instanceof Identifier) {
            $ownerType = $this->inferExprType($expr->var, $varTypes, $ctx);
            if ($ownerType === null || isset($ctx->ambiguousClassSymbols[$ownerType])) {
                return null;
            }

            if (isset($ctx->classSymbols[$ownerType])) {
                $mLower = strtolower($expr->name->toString());
                if (isset($ctx->classSymbols[$ownerType]['ambiguousMethods'][$mLower])) {
                    return null;
                }
                $m = $ctx->classSymbols[$ownerType]['methods'][$mLower] ?? null;

                return $m['returnType'] ?? null;
            }

            if ($ownerType === 'datetimeimmutable' || $ownerType === 'datetime') {
                return $ownerType;
            }

            return null;
        }

        if ($expr instanceof Expr\StaticCall && $expr->class instanceof Name && $expr->name instanceof Identifier) {
            $clsRaw = strtolower(ltrim($expr->class->toString(), '\\'));
            $mLower = strtolower($expr->name->toString());

            if ($clsRaw === 'self') {
                $clsKey = $ctx->enclosingClassLower;
            } elseif ($clsRaw === 'static') {
                $clsKey = $ctx->enclosingClassIsFinal ? $ctx->enclosingClassLower : null;
            } elseif ($clsRaw === 'parent') {
                return null;
            } else {
                $clsKey = $clsRaw;
            }

            if (
                $clsKey === null
                || isset($ctx->ambiguousClassSymbols[$clsKey])
                || ! isset($ctx->classSymbols[$clsKey])
                || isset($ctx->classSymbols[$clsKey]['ambiguousMethods'][$mLower])
            ) {
                return null;
            }
            $m = $ctx->classSymbols[$clsKey]['methods'][$mLower] ?? null;

            return $m['returnType'] ?? null;
        }

        if ($expr instanceof Expr\FuncCall && $expr->name instanceof Name) {
            $res = $this->resolveFunctionSymbol($expr->name, $ctx->enclosingNamespace, $ctx->functionSymbols, $ctx->ambiguousFunctionSymbols);

            return $res['status'] === 'resolved' ? ($res['symbol']['returnType'] ?? null) : null;
        }

        return null;
    }

    /**
     * @param  array<string, array{
     *     fqfn: string,
     *     nodeId: string,
     *     returnType: ?string,
     *     params: list<array{name: string, byRef: bool, variadic: bool}>,
     * }>  $functionSymbols
     * @param  array<string, true>  $ambiguousFunctionSymbols
     * @return array{
     *     status: 'resolved',
     *     symbol: array{fqfn: string, nodeId: string, returnType: ?string, params: list<array{name: string, byRef: bool, variadic: bool}>}
     * }|array{status: 'ambiguous'}|array{status: 'not_found'}
     */
    private function resolveFunctionSymbol(
        Name $name,
        string $enclosingNamespace,
        array $functionSymbols,
        array $ambiguousFunctionSymbols,
    ): array {
        if ($name->isFullyQualified()) {
            $resolved = strtolower(ltrim($name->toString(), '\\'));
            if (isset($ambiguousFunctionSymbols[$resolved])) {
                return ['status' => 'ambiguous'];
            }
            if (isset($functionSymbols[$resolved])) {
                return ['status' => 'resolved', 'symbol' => $functionSymbols[$resolved]];
            }

            return ['status' => 'not_found'];
        }

        $shortLower = strtolower(ltrim($name->toString(), '\\'));
        $namespacedAttr = $name->getAttribute('namespacedName');
        $nsCandidate = null;
        if ($namespacedAttr instanceof Name) {
            $nsCandidate = strtolower(ltrim($namespacedAttr->toString(), '\\'));
        } elseif ($enclosingNamespace !== '') {
            $nsCandidate = strtolower($enclosingNamespace.'\\'.$shortLower);
        }

        if ($nsCandidate !== null && $nsCandidate !== $shortLower) {
            if (isset($ambiguousFunctionSymbols[$nsCandidate])) {
                return ['status' => 'ambiguous'];
            }
            if (isset($functionSymbols[$nsCandidate])) {
                return ['status' => 'resolved', 'symbol' => $functionSymbols[$nsCandidate]];
            }
        }

        if (isset($ambiguousFunctionSymbols[$shortLower])) {
            return ['status' => 'ambiguous'];
        }
        if (isset($functionSymbols[$shortLower])) {
            return ['status' => 'resolved', 'symbol' => $functionSymbols[$shortLower]];
        }

        return ['status' => 'not_found'];
    }

    /**
     * Unified argument invalidation for function/method/static/constructor calls (CE-R2-02).
     *
     * - When `$resolvedParams` is null (unknown/external/dynamic/ambiguous callable), every bare
     *   local variable argument is conservatively invalidated.
     * - When `$resolvedParams` is known and contains NO `byRef` parameter, no variable is invalidated.
     * - When `$resolvedParams` contains `byRef` parameter(s), matching positional/named/variadic args
     *   and any args affected by unpacking (`...$args`) are conservatively invalidated.
     *
     * @param  array<Arg|VariadicPlaceholder>  $args
     * @param  list<array{name: string, byRef: bool, variadic: bool}>|null  $resolvedParams
     * @param  array<string, string>  $varTypes
     */
    private static function invalidateCallArgs(array $args, ?array $resolvedParams, array &$varTypes): void
    {
        if ($args === []) {
            return;
        }

        if ($resolvedParams === null) {
            foreach ($args as $arg) {
                if ($arg instanceof Arg) {
                    self::invalidateAssignedTargetVars($arg->value, $varTypes);
                }
            }

            return;
        }

        $hasAnyByRef = false;
        /** @var array<string, bool> $byRefByName */
        $byRefByName = [];
        foreach ($resolvedParams as $p) {
            if ($p['byRef']) {
                $hasAnyByRef = true;
            }
            if ($p['name'] !== '') {
                $byRefByName[$p['name']] = $p['byRef'];
            }
        }

        if (! $hasAnyByRef) {
            return;
        }

        $paramCount = count($resolvedParams);
        $lastParam = $resolvedParams[$paramCount - 1];
        $sawUnpack = false;
        $posIdx = 0;

        foreach ($args as $arg) {
            if (! $arg instanceof Arg) {
                continue;
            }

            if ($arg->unpack) {
                $sawUnpack = true;
                self::invalidateAssignedTargetVars($arg->value, $varTypes);

                continue;
            }

            $mustInvalidate = false;
            if ($arg->name !== null) {
                $argName = $arg->name->toString();
                $mustInvalidate = ! array_key_exists($argName, $byRefByName) || $byRefByName[$argName];
            } elseif ($sawUnpack) {
                $mustInvalidate = true;
            } else {
                if ($posIdx < $paramCount) {
                    $mustInvalidate = $resolvedParams[$posIdx]['byRef'];
                } elseif ($lastParam['variadic']) {
                    $mustInvalidate = $lastParam['byRef'];
                }
                $posIdx++;
            }

            if ($mustInvalidate && $arg->value instanceof Expr\Variable && is_string($arg->value->name) && $arg->value->name !== 'this') {
                unset($varTypes[$arg->value->name]);
            }
        }
    }

    /**
     * @param  list<Param>  $params
     * @return list<array{name: string, byRef: bool, variadic: bool}>
     */
    private static function extractParamSignatures(array $params): array
    {
        $result = [];
        foreach ($params as $param) {
            $name = ($param->var instanceof Expr\Variable && is_string($param->var->name))
                ? $param->var->name
                : '';
            $result[] = [
                'name' => $name,
                'byRef' => $param->byRef,
                'variadic' => $param->variadic,
            ];
        }

        return $result;
    }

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
     * @return array<string, array<string, true>>
     */
    private static function buildOverriddenMethodsMap(array $classSymbols, array $ambiguousClassSymbols): array
    {
        /** @var array<string, array<string, true>> $overridden */
        $overridden = [];

        foreach ($classSymbols as $classKey => $info) {
            if (isset($ambiguousClassSymbols[$classKey]) || $info['extends'] === null) {
                continue;
            }

            $declaredMethods = [];
            foreach ($info['methods'] as $methodLower => $methodInfo) {
                if (! $methodInfo['isPrivate']) {
                    $declaredMethods[] = $methodLower;
                }
            }
            if ($declaredMethods === []) {
                continue;
            }

            $ancestor = $info['extends'];
            /** @var array<string, true> $visited */
            $visited = [$classKey => true];
            while ($ancestor !== null && ! isset($visited[$ancestor])) {
                $visited[$ancestor] = true;
                foreach ($declaredMethods as $mLower) {
                    $overridden[$ancestor][$mLower] = true;
                }
                if (isset($ambiguousClassSymbols[$ancestor]) || ! isset($classSymbols[$ancestor])) {
                    break;
                }
                $ancestor = $classSymbols[$ancestor]['extends'];
            }
        }

        return $overridden;
    }

    /**
     * Join branch environments: intersect `$varTypes` and union `$aliasedVars` (evicting any aliased var).
     *
     * @param  non-empty-list<array<string, string>>  $branchEnvs
     * @param  non-empty-list<array<string, true>>  $branchAliased
     * @return array{0: array<string, string>, 1: array<string, true>}
     */
    private static function joinBranchEnvs(array $branchEnvs, array $branchAliased): array
    {
        $aliased = [];
        foreach ($branchAliased as $al) {
            $aliased += $al;
        }

        $result = $branchEnvs[0];
        $branchCount = count($branchEnvs);
        for ($i = 1; $i < $branchCount; $i++) {
            $next = $branchEnvs[$i];
            foreach ($result as $varName => $type) {
                if (! isset($next[$varName]) || $next[$varName] !== $type) {
                    unset($result[$varName]);
                }
            }
        }

        foreach (array_keys($aliased) as $alName) {
            unset($result[$alName]);
        }

        return [$result, $aliased];
    }

    /**
     * @param  array<string, string>  $varTypes
     * @param  list<string>  $varNames
     * @return array<string, string>
     */
    private static function unsetVarNames(array $varTypes, array $varNames): array
    {
        foreach ($varNames as $name) {
            if ($name === '*') {
                return isset($varTypes['this']) ? ['this' => $varTypes['this']] : [];
            }
            if ($name !== 'this') {
                unset($varTypes[$name]);
            }
        }

        return $varTypes;
    }

    /**
     * @param  array<string, string>  $varTypes
     */
    private static function invalidateAssignedTargetVars(Node $target, array &$varTypes): void
    {
        if ($target instanceof Expr\Variable) {
            if (is_string($target->name)) {
                if ($target->name !== 'this') {
                    unset($varTypes[$target->name]);
                }
            } else {
                $varTypes = isset($varTypes['this']) ? ['this' => $varTypes['this']] : [];
            }

            return;
        }

        if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
            foreach ($target->items as $item) {
                if ($item !== null) {
                    self::invalidateAssignedTargetVars($item->value, $varTypes);
                }
            }
        }
    }

    /**
     * @param  array<string, string>  $varTypes
     * @param  array<string, true>  $aliasedVars
     */
    private static function taintAliasedTargetVars(Node $target, array &$varTypes, array &$aliasedVars): void
    {
        if ($target instanceof Expr\Variable) {
            if (is_string($target->name)) {
                if ($target->name !== 'this') {
                    $aliasedVars[$target->name] = true;
                    unset($varTypes[$target->name]);
                }
            } else {
                foreach (array_keys($varTypes) as $k) {
                    if ($k !== 'this') {
                        $aliasedVars[$k] = true;
                        unset($varTypes[$k]);
                    }
                }
            }

            return;
        }

        if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
            foreach ($target->items as $item) {
                if ($item !== null) {
                    self::taintAliasedTargetVars($item->value, $varTypes, $aliasedVars);
                }
            }
        }
    }

    /**
     * @param  list<Node>  $nodes
     * @return list<string>
     */
    private static function collectModifiedVarNames(array $nodes): array
    {
        /** @var array<string, true> $names */
        $names = [];
        self::walkModifiedVarNames($nodes, $names);

        return array_keys($names);
    }

    /**
     * @param  list<Node>  $nodes
     * @param  array<string, true>  $names
     */
    private static function walkModifiedVarNames(array $nodes, array &$names): void
    {
        foreach ($nodes as $node) {
            if (
                $node instanceof Class_
                || $node instanceof Function_
                || $node instanceof Trait_
                || $node instanceof Interface_
                || $node instanceof Enum_
                || $node instanceof Expr\ArrowFunction
            ) {
                continue;
            }

            if ($node instanceof Expr\Closure) {
                foreach ($node->uses as $use) {
                    if ($use->byRef && is_string($use->var->name)) {
                        $names[$use->var->name] = true;
                    }
                }

                continue;
            }

            if ($node instanceof Expr\Assign || $node instanceof Expr\AssignOp) {
                self::recordTargetVarNames($node->var, $names);
            } elseif ($node instanceof Expr\AssignRef) {
                self::recordTargetVarNames($node->var, $names);
                self::recordTargetVarNames($node->expr, $names);
            } elseif ($node instanceof Expr\PreInc || $node instanceof Expr\PostInc || $node instanceof Expr\PreDec || $node instanceof Expr\PostDec) {
                self::recordTargetVarNames($node->var, $names);
            } elseif ($node instanceof Stmt\Unset_ || $node instanceof Stmt\Global_) {
                foreach ($node->vars as $v) {
                    self::recordTargetVarNames($v, $names);
                }
            } elseif ($node instanceof Stmt\Static_) {
                foreach ($node->vars as $sv) {
                    if (is_string($sv->var->name)) {
                        $names[$sv->var->name] = true;
                    }
                }
            } elseif ($node instanceof Stmt\Foreach_) {
                if ($node->keyVar !== null) {
                    self::recordTargetVarNames($node->keyVar, $names);
                }
                self::recordTargetVarNames($node->valueVar, $names);
            } elseif ($node instanceof Stmt\Catch_ && $node->var instanceof Expr\Variable && is_string($node->var->name)) {
                $names[$node->var->name] = true;
            } elseif (
                $node instanceof Expr\FuncCall
                || $node instanceof Expr\MethodCall
                || $node instanceof Expr\NullsafeMethodCall
                || $node instanceof Expr\StaticCall
                || $node instanceof Expr\New_
            ) {
                if ($node instanceof Expr\FuncCall && $node->name instanceof Name) {
                    $short = strtolower($node->name->getLast());
                    if ($short === 'extract' || $short === 'parse_str') {
                        $names['*'] = true;
                    }
                }
                foreach ($node->args as $arg) {
                    if ($arg instanceof Arg && $arg->value instanceof Expr\Variable && is_string($arg->value->name)) {
                        $names[$arg->value->name] = true;
                    }
                }
            }

            $children = self::childNodes($node);
            if ($children !== []) {
                self::walkModifiedVarNames($children, $names);
            }
        }
    }

    /**
     * @param  array<string, true>  $names
     */
    private static function recordTargetVarNames(Node $target, array &$names): void
    {
        if ($target instanceof Expr\Variable) {
            $names[is_string($target->name) ? $target->name : '*'] = true;

            return;
        }

        if ($target instanceof Expr\List_ || $target instanceof Expr\Array_) {
            foreach ($target->items as $item) {
                if ($item !== null) {
                    self::recordTargetVarNames($item->value, $names);
                }
            }
        }
    }

    /**
     * @return list<Node>
     */
    private static function childNodes(Node $node): array
    {
        $children = [];
        foreach ($node->getSubNodeNames() as $subName) {
            $sub = $node->$subName;
            if ($sub instanceof Node) {
                $children[] = $sub;
            } elseif (is_array($sub)) {
                foreach ($sub as $item) {
                    if ($item instanceof Node) {
                        $children[] = $item;
                    }
                }
            }
        }

        return $children;
    }

    /**
     * @param  list<Stmt>  $stmts
     */
    private static function stmtsEndWithBreakOrExit(array $stmts): bool
    {
        if ($stmts === []) {
            return false;
        }
        $last = $stmts[count($stmts) - 1];

        return $last instanceof Stmt\Break_
            || $last instanceof Stmt\Return_
            || $last instanceof Stmt\Continue_
            || ($last instanceof Stmt\Expression && $last->expr instanceof Expr\Throw_);
    }

    /**
     * @param  list<TypedEdge>  $edges
     * @param  array<string, true>  $usedEdgeIds
     * @param  list<string>  $diagnostics
     */
    private function addContainsEdge(
        StructureRef $parent,
        StructureRef $child,
        array &$edges,
        array &$usedEdgeIds,
        ExtractionLimits $limits,
        bool &$truncated,
        bool &$fileTruncated,
        array &$diagnostics,
    ): void {
        if (count($edges) >= $limits->maxEdges) {
            $truncated = true;
            $fileTruncated = true;
            $diagnostics[] = "Edge limit ({$limits->maxEdges}) reached while adding CONTAINS edge.";

            return;
        }

        $edgeId = "contains:{$parent->nodeId}->{$child->nodeId}";
        $n = 1;
        $finalId = $edgeId;
        while (isset($usedEdgeIds[$finalId])) {
            $n++;
            $finalId = "{$edgeId}#{$n}";
        }
        $usedEdgeIds[$finalId] = true;

        $edges[] = new TypedEdge($finalId, $parent, $child, RelationType::Contains, null);
    }

    private function addCallsEdge(StructureRef $callerRef, StructureRef $targetRef, SourceRange $site, CallScanContext $ctx): void
    {
        if (count($ctx->edges) >= $ctx->limits->maxEdges) {
            $ctx->truncated = true;
            $ctx->fileTruncated = true;
            $ctx->diagnostics[] = "Edge limit ({$ctx->limits->maxEdges}) reached while adding CALLS edge.";

            return;
        }

        $baseKey = "calls:{$callerRef->nodeId}->{$targetRef->nodeId}@{$site->path}:{$site->startLine}:{$site->endLine}";
        $ordinal = ($ctx->callSiteOrdinals[$baseKey] ?? 0) + 1;
        $ctx->callSiteOrdinals[$baseKey] = $ordinal;
        $edgeId = "{$baseKey}#{$ordinal}";
        $ctx->usedEdgeIds[$edgeId] = true;

        $ctx->edges[] = new TypedEdge($edgeId, $callerRef, $targetRef, RelationType::Calls, $site);
    }

    private static function nonPhpExclusionReason(string $logicalPath): ?string
    {
        $lower = strtolower($logicalPath);

        if (str_ends_with($lower, '.blade.php')) {
            return 'non_php_blade_out_of_scope';
        }

        if (str_ends_with($lower, '.php')) {
            return null;
        }

        if (str_ends_with($lower, '.sql')) {
            return 'non_php_sql_out_of_scope';
        }

        if (str_ends_with($lower, '.js') || str_ends_with($lower, '.ts') || str_ends_with($lower, '.vue')) {
            return 'non_php_frontend_out_of_scope';
        }

        return 'non_php_out_of_scope';
    }

    private static function resolveTypeToLowerFqcn(?Node $type, ?string $enclosingClassLower, bool $enclosingClassIsFinal): ?string
    {
        if ($type instanceof NullableType) {
            $type = $type->type;
        }

        if ($type instanceof Name) {
            $raw = strtolower(ltrim($type->toString(), '\\'));
            if ($raw === 'self') {
                return $enclosingClassLower;
            }
            if ($raw === 'static') {
                return $enclosingClassIsFinal ? $enclosingClassLower : null;
            }

            return $raw;
        }

        return null;
    }

    /**
     * @param  array<string, StructureRef>  $refsById
     */
    private static function uniqueNodeId(string $baseId, string $logicalPath, int $startLine, array $refsById): string
    {
        if (! isset($refsById[$baseId])) {
            return $baseId;
        }

        $candidate = "{$baseId}@{$logicalPath}:{$startLine}";
        $n = 1;
        while (isset($refsById[$candidate])) {
            $n++;
            $candidate = "{$baseId}@{$logicalPath}:{$startLine}#{$n}";
        }

        return $candidate;
    }

    private static function nodeRange(
        SnapshotId $snapshot,
        string $logicalPath,
        ManifestFileEntry $entry,
        Node $astNode,
    ): SourceRange {
        $start = max(1, min($astNode->getStartLine(), $entry->lineCount));
        $end = max($start, min($astNode->getEndLine(), $entry->lineCount));

        return new SourceRange($snapshot, $logicalPath, $start, $end, $entry->contentSha256);
    }

    private function formatExpr(Expr $expr): string
    {
        $printed = trim($this->printer->prettyPrintExpr($expr));

        return $printed !== '' ? $printed : '<expression>';
    }

    /**
     * @param  list<ManifestFileEntry>  $entries
     */
    private static function computeManifestSha256(array $entries): string
    {
        $payload = array_map(
            static fn (ManifestFileEntry $e): array => [
                'path' => bin2hex($e->logicalPath),
                'sha256' => $e->contentSha256,
                'lineCount' => $e->lineCount,
                'scope' => $e->scopeStatus->value,
            ],
            $entries,
        );

        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }
}
