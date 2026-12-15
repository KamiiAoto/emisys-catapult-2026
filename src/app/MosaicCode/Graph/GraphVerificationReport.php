<?php

declare(strict_types=1);

namespace App\MosaicCode\Graph;

use InvalidArgumentException;

/**
 * Immutable verification report produced exclusively by running G1-P02-B validation.
 *
 * Construction is private so verified states cannot be fabricated via public `new`.
 *
 * Explicitly separates three distinct assurance levels:
 * - Level A (`$referenceIntegrityPassed`): graph type & internal reference integrity.
 * - Level B (`$declaredScopeCoveragePassed`): manifest, SourceRange, and declared-scope
 *   coverage record consistency.
 * - Level C (`$realCodeExtractionCompletenessProven`): ALWAYS `false` — static manifest/coverage
 *   reconciliation and synthetic fixture matching never prove complete extraction over real code.
 */
final readonly class GraphVerificationReport
{
    public bool $realCodeExtractionCompletenessProven;

    public bool $manifestAuthenticityVerified;

    /**
     * @param  list<GraphDiagnostic>  $referenceViolations
     * @param  list<GraphDiagnostic>  $scopeAndRangeViolations
     * @param  list<GraphDiagnostic>  $coverageViolations
     * @param  list<GraphDiagnostic>  $fixtureViolations
     * @param  list<GraphDiagnostic>  $allViolations
     */
    private function __construct(
        public SnapshotId $snapshot,
        public VerificationSubjectBinding $subject,
        public bool $referenceIntegrityPassed,
        public bool $manifestInternallyConsistent,
        public bool $manifestExternallyAuthenticatedClaim,
        public bool $declaredScopeCoveragePassed,
        public CoverageVerdict $coverageVerdict,
        public ?FixtureComparisonResult $fixtureComparison,
        public array $referenceViolations,
        public array $scopeAndRangeViolations,
        public array $coverageViolations,
        public array $fixtureViolations,
        public array $allViolations,
    ) {
        $this->realCodeExtractionCompletenessProven = false;
        $this->manifestAuthenticityVerified = false;
    }

    /**
     * Execute full G1-P02-B validation and return an immutable GraphVerificationReport.
     */
    public static function verify(
        mixed $graph,
        mixed $manifest,
        mixed $coverageReport,
        mixed $expectedFixture = null,
    ): self {
        if (! $graph instanceof GraphResult) {
            throw new InvalidArgumentException('graph must be an instance of GraphResult.');
        }

        if (! $manifest instanceof AnalysisTargetManifest) {
            throw new InvalidArgumentException('manifest must be an instance of AnalysisTargetManifest.');
        }

        if (! $coverageReport instanceof CoverageReport) {
            throw new InvalidArgumentException('coverageReport must be an instance of CoverageReport.');
        }

        if ($expectedFixture !== null && ! $expectedFixture instanceof ExpectedGraphFixture) {
            throw new InvalidArgumentException('expectedFixture must be an instance of ExpectedGraphFixture or null.');
        }

        // 1. Shared manifest-independent consistency checks (Level A + Coverage internal consistency).
        $consistency = GraphCoverageConsistencyChecker::check(
            graph: $graph,
            coverageReport: $coverageReport,
            recordExpectedSnapshot: $manifest->snapshot,
            recordSnapshotOwnerLabel: 'manifest',
            checkSourceRangeHashAgainstCoverage: false,
        );
        $referenceViolations = $consistency['referenceViolations'];
        $referenceIntegrityPassed = $referenceViolations === [];

        // 2. Manifest & target scope internal consistency + path identity checks.
        $scopeAndRangeViolations = [];
        $manifestViolationsCount = 0;

        if (! $graph->snapshot->equals($manifest->snapshot)) {
            $scopeAndRangeViolations[] = new GraphDiagnostic(
                'manifest_snapshot_mismatch',
                'manifest.snapshot',
                'AnalysisTargetManifest snapshot does not match GraphResult snapshot.',
            );
            $manifestViolationsCount++;
        }

        $declaredStructures = [];
        if ($manifest->declaredStructureTypes === []) {
            $scopeAndRangeViolations[] = new GraphDiagnostic(
                'empty_declared_structure_types',
                'manifest.declaredStructureTypes',
                'AnalysisTargetManifest must declare at least one StructureType.',
            );
            $manifestViolationsCount++;
        }
        foreach ($manifest->declaredStructureTypes as $index => $structureType) {
            if (isset($declaredStructures[$structureType->name])) {
                $scopeAndRangeViolations[] = new GraphDiagnostic(
                    'duplicate_declared_structure_type',
                    "manifest.declaredStructureTypes.$index",
                    "Duplicate declared StructureType '{$structureType->name}'.",
                );
                $manifestViolationsCount++;
            }
            $declaredStructures[$structureType->name] = true;
        }

        $declaredRelations = [];
        foreach ($manifest->declaredRelationTypes as $index => $relationType) {
            if (isset($declaredRelations[$relationType->name])) {
                $scopeAndRangeViolations[] = new GraphDiagnostic(
                    'duplicate_declared_relation_type',
                    "manifest.declaredRelationTypes.$index",
                    "Duplicate declared RelationType '{$relationType->name}'.",
                );
                $manifestViolationsCount++;
            }
            $declaredRelations[$relationType->name] = true;
        }

        /** @var array<string, ManifestFileEntry> $manifestFilesByPath */
        $manifestFilesByPath = [];
        /** @var array<string, string> $aliasOwnerByKey */
        $aliasOwnerByKey = [];
        $inScopeFileCount = 0;

        foreach ($manifest->files as $index => $entry) {
            $entryPath = "manifest.files.$index";

            if (! $manifest->snapshot->equals($entry->snapshot)) {
                $scopeAndRangeViolations[] = new GraphDiagnostic(
                    'manifest_entry_snapshot_mismatch',
                    "$entryPath.snapshot",
                    "ManifestFileEntry snapshot does not match manifest snapshot for '{$entry->logicalPath}'.",
                );
                $manifestViolationsCount++;
            }

            $exactKey = 'p:'.$entry->logicalPath;
            if (isset($manifestFilesByPath[$exactKey])) {
                $scopeAndRangeViolations[] = new GraphDiagnostic(
                    'duplicate_manifest_path',
                    "$entryPath.logicalPath",
                    "Duplicate logicalPath '{$entry->logicalPath}' in AnalysisTargetManifest.",
                );
                $manifestViolationsCount++;
            } else {
                $manifestFilesByPath[$exactKey] = $entry;
                if ($entry->scopeStatus === TargetScopeStatus::InScope) {
                    $inScopeFileCount++;
                }

                $aliasKey = 'alias:'.GraphInput::potentialOsAliasKey($entry->logicalPath);
                if (isset($aliasOwnerByKey[$aliasKey]) && $aliasOwnerByKey[$aliasKey] !== $entry->logicalPath
                    && ($entry->pathIdentityStatus !== PathIdentityStatus::ResolvedUnique
                        || $manifestFilesByPath['p:'.$aliasOwnerByKey[$aliasKey]]->pathIdentityStatus !== PathIdentityStatus::ResolvedUnique)) {
                    $scopeAndRangeViolations[] = new GraphDiagnostic(
                        'potential_os_path_alias_collision',
                        "$entryPath.logicalPath",
                        "Logical path '{$entry->logicalPath}' may collide on case-insensitive/Windows filesystems with '{$aliasOwnerByKey[$aliasKey]}'.",
                    );
                    $manifestViolationsCount++;
                } else {
                    $aliasOwnerByKey[$aliasKey] = $entry->logicalPath;
                }
            }

            if ($entry->pathIdentityStatus === PathIdentityStatus::Indeterminate) {
                $scopeAndRangeViolations[] = new GraphDiagnostic(
                    'indeterminate_path_identity',
                    "$entryPath.pathIdentityStatus",
                    "Manifest entry '{$entry->logicalPath}' ({$entry->scopeStatus->value}) has indeterminate path identity and blocks declared-scope coverage.",
                );
                $manifestViolationsCount++;
            }
        }

        $manifestInternallyConsistent = $manifestViolationsCount === 0;

        // 3. Graph node/edge SourceRange & declared-type checks against manifest.
        foreach ($graph->nodes as $index => $node) {
            $nodePath = "nodes.$index";

            if (! isset($declaredStructures[$node->type->name])) {
                $scopeAndRangeViolations[] = new GraphDiagnostic(
                    'undeclared_structure_type',
                    "$nodePath.type",
                    "StructureType '{$node->type->name}' is not declared in AnalysisTargetManifest.",
                );
            }

            if ($node->source === null) {
                if (self::structureRequiresSourceRange($node->type)) {
                    $scopeAndRangeViolations[] = new GraphDiagnostic(
                        'missing_required_source_range',
                        "$nodePath.source",
                        "StructureType '{$node->type->name}' requires a SourceRange when validated against a manifest.",
                    );
                }

                continue;
            }

            self::validateSourceRange(
                range: $node->source,
                path: "$nodePath.source",
                manifest: $manifest,
                manifestFilesByPath: $manifestFilesByPath,
                violations: $scopeAndRangeViolations,
            );
        }

        foreach ($graph->edges as $index => $edge) {
            $edgePath = "edges.$index";

            if (! isset($declaredRelations[$edge->type->name])) {
                $scopeAndRangeViolations[] = new GraphDiagnostic(
                    'undeclared_relation_type',
                    "$edgePath.type",
                    "RelationType '{$edge->type->name}' is not declared in AnalysisTargetManifest.",
                );
            }

            if ($edge->site === null) {
                if (self::relationRequiresSite($edge->type)) {
                    $scopeAndRangeViolations[] = new GraphDiagnostic(
                        'missing_required_edge_site',
                        "$edgePath.site",
                        "RelationType '{$edge->type->name}' requires a call-site SourceRange when validated against a manifest.",
                    );
                }

                continue;
            }

            self::validateSourceRange(
                range: $edge->site,
                path: "$edgePath.site",
                manifest: $manifest,
                manifestFilesByPath: $manifestFilesByPath,
                violations: $scopeAndRangeViolations,
            );
        }

        // 4. Level B: Manifest-dependent coverage reconciliation (combining shared manifest-independent checks).
        $coverageViolations = $consistency['coverageViolations'];
        $fileCoverageByPath = $consistency['fileCoverageByPath'];
        $hasFailedFile = $consistency['hasFailedFile'];
        $hasIncompleteFile = $consistency['hasIncompleteFile'];

        /** @var array<string, bool> $seenManifestFileCheck */
        $seenManifestFileCheck = [];
        foreach ($coverageReport->fileRecords as $index => $record) {
            $recPath = "coverage.fileRecords.$index";
            $exactKey = 'p:'.$record->logicalPath;

            if (isset($seenManifestFileCheck[$exactKey])) {
                continue;
            }
            $seenManifestFileCheck[$exactKey] = true;

            if (! isset($manifestFilesByPath[$exactKey])) {
                $coverageViolations[] = new GraphDiagnostic(
                    'unknown_coverage_file',
                    "$recPath.logicalPath",
                    "FileCoverageRecord references '{$record->logicalPath}' which is absent from AnalysisTargetManifest.",
                );

                continue;
            }

            $manifestEntry = $manifestFilesByPath[$exactKey];
            if (! hash_equals($manifestEntry->contentSha256, $record->contentSha256)) {
                $coverageViolations[] = new GraphDiagnostic(
                    'coverage_content_hash_mismatch',
                    "$recPath.contentSha256",
                    "FileCoverageRecord contentSha256 does not match manifest hash for '{$record->logicalPath}'.",
                );
            }

            if ($manifestEntry->scopeStatus === TargetScopeStatus::InScope) {
                if ($record->status === FileAnalysisStatus::Excluded) {
                    $coverageViolations[] = new GraphDiagnostic(
                        'improper_in_scope_exclusion',
                        "$recPath.status",
                        "In-scope file '{$record->logicalPath}' cannot be marked Excluded in CoverageReport.",
                    );
                }
            } else {
                if ($record->status !== FileAnalysisStatus::Excluded) {
                    $coverageViolations[] = new GraphDiagnostic(
                        'excluded_file_status_mismatch',
                        "$recPath.status",
                        "Out-of-scope file '{$record->logicalPath}' must have coverage status Excluded, got '{$record->status->value}'.",
                    );
                }
            }
        }

        foreach ($manifestFilesByPath as $exactKey => $entry) {
            if (! isset($fileCoverageByPath[$exactKey])) {
                $diagPath = GraphInput::diagnosticPath('coverage.fileRecords', $entry->logicalPath);
                if ($entry->scopeStatus === TargetScopeStatus::InScope) {
                    $coverageViolations[] = new GraphDiagnostic(
                        'missing_file_coverage',
                        $diagPath,
                        "Missing FileCoverageRecord for in-scope file '{$entry->logicalPath}'.",
                    );
                } else {
                    $coverageViolations[] = new GraphDiagnostic(
                        'missing_excluded_file_coverage',
                        $diagPath,
                        "Missing Excluded FileCoverageRecord for out-of-scope file '{$entry->logicalPath}'.",
                    );
                }
            }
        }

        $relationCoverageByName = $consistency['relationCoverageByName'];
        $hasFailedRelation = $consistency['hasFailedRelation'];
        $hasIncompleteRelation = $consistency['hasIncompleteRelation'];

        /** @var array<string, bool> $seenManifestRelationCheck */
        $seenManifestRelationCheck = [];
        foreach ($coverageReport->relationRecords as $index => $record) {
            $recPath = "coverage.relationRecords.$index";
            $relName = $record->relationType->name;

            if (isset($seenManifestRelationCheck[$relName])) {
                continue;
            }
            $seenManifestRelationCheck[$relName] = true;

            if (! isset($declaredRelations[$relName])) {
                $coverageViolations[] = new GraphDiagnostic(
                    'undeclared_relation_coverage',
                    "$recPath.relationType",
                    "RelationCoverageRecord references undeclared RelationType '{$relName}'.",
                );
            }
        }

        foreach (array_keys($declaredRelations) as $relName) {
            if (! isset($relationCoverageByName[$relName])) {
                $coverageViolations[] = new GraphDiagnostic(
                    'missing_relation_coverage',
                    "coverage.relationRecords.$relName",
                    "Missing RelationCoverageRecord for declared RelationType '{$relName}'.",
                );
            }
        }

        if ($coverageReport->claimedStatus === CoverageClaim::CompleteForDeclaredScope) {
            if ($inScopeFileCount === 0) {
                $coverageViolations[] = new GraphDiagnostic(
                    'empty_scope_completeness_claim',
                    'coverage.claimedStatus',
                    'Cannot certify CompleteForDeclaredScope when AnalysisTargetManifest contains zero in-scope files.',
                );
            }

            if ($referenceViolations !== [] || $scopeAndRangeViolations !== [] || $coverageViolations !== []) {
                $coverageViolations[] = new GraphDiagnostic(
                    'unfounded_completeness_claim',
                    'coverage.claimedStatus',
                    'CompleteForDeclaredScope claim is not supported due to validation violations.',
                );
            }
        }

        // 5. Optional independent synthetic fixture reconciliation.
        $fixtureComparison = null;
        $fixtureViolations = [];
        if ($expectedFixture !== null) {
            $fixtureComparison = FixtureComparisonResult::compare($graph, $coverageReport, $expectedFixture, $manifest);
            $priorKeys = [];
            foreach ([...$referenceViolations, ...$scopeAndRangeViolations, ...$coverageViolations] as $existing) {
                $priorKeys[$existing->code."\0".$existing->path."\0".$existing->message] = true;
            }
            foreach ($fixtureComparison->violations as $diag) {
                $key = $diag->code."\0".$diag->path."\0".$diag->message;
                if (! isset($priorKeys[$key])) {
                    $fixtureViolations[] = $diag;
                }
            }
        }

        $allViolations = [
            ...$referenceViolations,
            ...$scopeAndRangeViolations,
            ...$coverageViolations,
            ...$fixtureViolations,
        ];

        // 6. Compute honest Level B verdict without ever upgrading Failed/Partial/Unestablished.
        if ($allViolations !== []) {
            $verdict = CoverageVerdict::Failed;
            $declaredScopeCoveragePassed = false;
        } elseif ($coverageReport->claimedStatus === CoverageClaim::Failed || $hasFailedFile || $hasFailedRelation) {
            $verdict = CoverageVerdict::Failed;
            $declaredScopeCoveragePassed = false;
        } elseif ($coverageReport->claimedStatus === CoverageClaim::Unestablished) {
            $verdict = CoverageVerdict::Unestablished;
            $declaredScopeCoveragePassed = false;
        } elseif (
            $coverageReport->claimedStatus === CoverageClaim::Partial
            || $hasIncompleteFile
            || $hasIncompleteRelation
            || $coverageReport->unresolvedReferenceCount > 0
            || $coverageReport->truncated
            || $inScopeFileCount === 0
        ) {
            $verdict = CoverageVerdict::Partial;
            $declaredScopeCoveragePassed = false;
        } else {
            $verdict = CoverageVerdict::DeclaredScopeCovered;
            $declaredScopeCoveragePassed = true;
        }

        return new self(
            snapshot: $graph->snapshot,
            subject: VerificationSubjectBinding::forValidation($graph, $manifest, $coverageReport, $expectedFixture),
            referenceIntegrityPassed: $referenceIntegrityPassed,
            manifestInternallyConsistent: $manifestInternallyConsistent,
            manifestExternallyAuthenticatedClaim: $manifest->externallyAuthenticated,
            declaredScopeCoveragePassed: $declaredScopeCoveragePassed,
            coverageVerdict: $verdict,
            fixtureComparison: $fixtureComparison,
            referenceViolations: $referenceViolations,
            scopeAndRangeViolations: $scopeAndRangeViolations,
            coverageViolations: $coverageViolations,
            fixtureViolations: $fixtureViolations,
            allViolations: $allViolations,
        );
    }

    public function isVerifiedForDeclaredScope(): bool
    {
        return $this->referenceIntegrityPassed
            && $this->declaredScopeCoveragePassed
            && $this->allViolations === [];
    }

    public function appliesTo(
        GraphResult $graph,
        AnalysisTargetManifest $manifest,
        CoverageReport $coverageReport,
        ?ExpectedGraphFixture $expectedFixture = null,
    ): bool {
        return $this->subject->matches($graph, $manifest, $coverageReport, $expectedFixture);
    }

    public function isVerifiedFor(
        GraphResult $graph,
        AnalysisTargetManifest $manifest,
        CoverageReport $coverageReport,
        ?ExpectedGraphFixture $expectedFixture = null,
    ): bool {
        return $this->isVerifiedForDeclaredScope()
            && $this->appliesTo($graph, $manifest, $coverageReport, $expectedFixture);
    }

    /**
     * @return list<string>
     */
    public function violationCodes(): array
    {
        return array_map(
            static fn (GraphDiagnostic $d): string => $d->code,
            $this->allViolations,
        );
    }

    private static function structureRequiresSourceRange(StructureType $type): bool
    {
        return match ($type) {
            StructureType::File => false,
            StructureType::ClassDefinition,
            StructureType::FunctionDefinition,
            StructureType::Method => true,
        };
    }

    private static function relationRequiresSite(RelationType $type): bool
    {
        return match ($type) {
            RelationType::Contains => false,
            RelationType::Calls => true,
        };
    }

    /**
     * @param  array<string, ManifestFileEntry>  $manifestFilesByPath
     * @param  list<GraphDiagnostic>  $violations
     */
    private static function validateSourceRange(
        SourceRange $range,
        string $path,
        AnalysisTargetManifest $manifest,
        array $manifestFilesByPath,
        array &$violations,
    ): void {
        if (! $manifest->snapshot->equals($range->snapshot)) {
            $violations[] = new GraphDiagnostic(
                'source_range_manifest_snapshot_mismatch',
                $path,
                "SourceRange snapshot does not match manifest snapshot for '{$range->path}'.",
            );

            return;
        }

        $exactKey = 'p:'.$range->path;
        if (! isset($manifestFilesByPath[$exactKey])) {
            $violations[] = new GraphDiagnostic(
                'unknown_source_file',
                $path,
                "SourceRange references '{$range->path}' which does not exist in AnalysisTargetManifest.",
            );

            return;
        }

        $entry = $manifestFilesByPath[$exactKey];
        if ($entry->scopeStatus === TargetScopeStatus::ExcludedOutOfScope) {
            $violations[] = new GraphDiagnostic(
                'out_of_scope_source_file',
                $path,
                "SourceRange references out-of-scope file '{$range->path}'.",
            );
        }

        if ($range->endLine > $entry->lineCount) {
            $violations[] = new GraphDiagnostic(
                'line_range_exceeds_file',
                $path,
                "SourceRange endLine ({$range->endLine}) exceeds manifest lineCount ({$entry->lineCount}) for '{$range->path}'.",
            );
        }

        if ($range->contentSha256 !== null && ! hash_equals($entry->contentSha256, $range->contentSha256)) {
            $violations[] = new GraphDiagnostic(
                'content_hash_mismatch',
                $path,
                "SourceRange contentSha256 does not match manifest contentSha256 for '{$range->path}'.",
            );
        }
    }
}
