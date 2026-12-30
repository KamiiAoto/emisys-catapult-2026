<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ImportStatus;
use App\Models\GraphReviewCandidate;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\ImportEvidenceDocument;
use App\Models\KariLocation;
use App\MosaicCode\Candidate\CalculationCandidateExtractor;
use App\MosaicCode\Candidate\ConfigValueCatalog;
use App\MosaicCode\Candidate\UnifiedCandidateG7Adapter;
use App\MosaicCode\Candidate\UnifiedComparisonExtractor;
use App\MosaicCode\Evidence\RepoEvidenceIndexer;
use App\MosaicCode\Graph\Extractor\DirectorySourceLoader;
use App\MosaicCode\Graph\Extractor\ExtractionLimits;
use App\MosaicCode\Graph\Extractor\PhpProjectGraphExtractor;
use App\MosaicCode\Graph\Extractor\SampleGraphExtractor;
use App\MosaicCode\Graph\GraphRunPublisher;
use App\MosaicCode\Graph\Matching\G1GraphKariMatcher;
use App\MosaicCode\Graph\PathIdentityStatus;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Precedents\StructuralContextAnalyzer;
use App\MosaicCode\Verification\CandidateVerificationOutcome;
use App\MosaicCode\Verification\TrustedVerificationContext;
use App\Support\ImportManifest;
use DomainException;
use FilesystemIterator;
use Illuminate\Support\Facades\DB;
use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;

/** Use only the temporary root owned by the current K2 job, before cleanup. */
final readonly class ImportedGraphLinker
{
    /** 27 列 × 30 行 = 810 バインド（SQLite/MySQL の上限内に安全に収める。GraphKariLinkWriter と同水準） */
    public const CANDIDATE_INSERT_CHUNK_SIZE = 18;

    public function __construct(
        private GraphRunPublisher $publisher,
        private GraphKariLinkWriter $writer,
    ) {}

    public function run(int $importId, string $root): void
    {
        $matches = [];
        $g3Candidates = [];
        $evidenceDocs = [];
        $detectedContext = ['declared_version' => null, 'declared_scope' => null];
        $g3ScanStatus = 'not_analyzed';
        $run = $this->publisher->run($importId, function (Import $import, GraphRun $run) use ($root, &$matches, &$g3Candidates, &$evidenceDocs, &$detectedContext, &$g3ScanStatus): array {
            if (! $this->matchesManifest($import, $root)) {
                return SampleGraphExtractor::failure('import_manifest_mismatch');
            }

            $snapshot = new SnapshotId((string) $import->project_id, (string) $import->id, (string) $run->id, $import->commit_sha ?? 'import', '.');
            $budget = (new ExtractionLimits)->start();
            $input = (new DirectorySourceLoader)->load($root, '.', $budget, sample: true);
            $allowNestedAppPhp = (bool) config('graph.allow_nested_app_php', false);
            $declaredScope = $allowNestedAppPhp ? 'app/**/*.php' : 'app/*.php';
            $raw = (new PhpProjectGraphExtractor)->extractFromSources(
                snapshot: $snapshot,
                rawFilesByRelativePath: $input['files'],
                limits: $budget,
                initialTruncated: $input['truncated'],
                initialDiagnostics: $input['diagnostics'],
                pathIdentityStatus: $input['unique'] ? PathIdentityStatus::ResolvedUnique : PathIdentityStatus::LogicalFixtureOnly,
                rejectedEntries: $input['rejectedEntries'],
                enumerationFailed: $input['enumerationFailed'],
                sample: true,
                allowNestedAppPhp: $allowNestedAppPhp,
            );
            ['graph' => $graph, 'node_keys_by_raw_id' => $keys] = (new SampleGraphExtractor)->normalizeWithNodeKeyMap($raw, $declaredScope);
            if ($graph['coverage']['status'] === 'failed') {
                return $graph;
            }

            $locations = $import->kariLocations()->with('kari')->orderBy('id')->get()->values();
            $markers = $locations->map(static fn (KariLocation $location): array => [
                'code' => $location->kari->code, 'file' => $location->file_path, 'line' => $location->line,
                'snippet' => $location->snippet, 'snippet_hash' => $location->snippet_hash, 'description' => $location->description,
            ])->all();
            $report = (new G1GraphKariMatcher($raw, $snapshot, $input['files']))
                ->matchAll(['markers' => $markers, 'warnings' => []], $snapshot, $raw->manifestSha256);
            if (count($report->results) !== $locations->count() || ! $report->sameVersionDeclaredMatch) {
                throw new DomainException('Inconsistent G2 batch.');
            }
            foreach ($report->results as $row) {
                $inputMarker = $markers[$row['input_index']] ?? null;
                if ($inputMarker === null || $row['status'] === 'stale'
                    || $row['code'] !== $inputMarker['code'] || $row['file'] !== $inputMarker['file'] || $row['target_line'] !== $inputMarker['line']) {
                    throw new DomainException('Inconsistent G2 location.');
                }
                $nodeKeys = [];
                foreach ($row['node_ids'] as $rawId) {
                    $nodeKeys[] = $keys[$rawId] ?? throw new DomainException('Missing G1 node key.');
                }
                $matches[] = [
                    'kari_location_id' => $locations[$row['input_index']]->id,
                    'status' => $row['status'], 'node_ids' => $nodeKeys, 'match_level' => $row['match_level'],
                    'precision' => $row['precision'], 'basis' => $row['basis'], 'reason' => $row['reason'],
                ];
            }
            $budget->checkpoint();

            // Recompute after static analysis, before any graph rows are published.
            $finalManifest = ImportManifest::of($root);
            if (! hash_equals($import->manifest_sha256 ?? '', $finalManifest)) {
                return SampleGraphExtractor::failure('import_manifest_mismatch');
            }

            // 同じ取込み版・同じソースから G3 未確認候補を抽出し、G7 参照検証を通す。
            // 同じ行・同じ定数でも異なる比較式は元の出現位置 (start_offset..end_offset, operator, side) を全て保存する。
            $g3Failed = false;
            $extractedCandidates = [];
            $knownByFileLine = [];
            $knownConstByFile = [];
            $markedLinesByPath = [];
            $kariCodes = [];
            foreach ($locations as $loc) {
                $code = $loc->kari->code;
                $kariCodes[$code] = true;
                $knownByFileLine[$loc->file_path][$loc->line] = $code;
                if ($loc->marker_present) {
                    $markedLinesByPath[$loc->file_path][] = (int) $loc->line;
                }
                if (preg_match('/\bconst\s+([A-Za-z_][A-Za-z0-9_]*)\s*=/', (string) $loc->snippet, $cm) === 1) {
                    $knownConstByFile[$loc->file_path][$cm[1]] = $code;
                }
            }

            $sourceLinesByPath = [];
            foreach ($input['files'] as $fPath => $fRaw) {
                $text = str_starts_with($fRaw, "\xEF\xBB\xBF") ? substr($fRaw, 3) : $fRaw;
                $lines = preg_split("/\r\n|\n|\r/", $text);
                if (is_array($lines)) {
                    if ($lines !== [] && end($lines) === '') {
                        array_pop($lines);
                    }
                    $sourceLinesByPath[$fPath] = $lines;
                }
            }

            $configSources = $this->loadConfigSources($root);
            $configCatalog = ConfigValueCatalog::fromSources($configSources);
            $evidenceIndexer = new RepoEvidenceIndexer;
            $contextFiles = array_fill_keys(['config/app.php', 'config/spec.php', 'config/product.php', 'config/billing.php'], true);
            $evidenceDocs = $evidenceIndexer->collect($root);

            $g3Extractor = new UnifiedComparisonExtractor;
            $calcExtractor = new CalculationCandidateExtractor;
            $g7Adapter = new UnifiedCandidateG7Adapter;
            $contextAnalyzer = new StructuralContextAnalyzer;
            $trustedContext = TrustedVerificationContext::fromGraphScope(
                graph: $raw->graph,
                manifest: $raw->manifest,
                coverageReport: $raw->coverageReport,
                sourceLinesByPath: $sourceLinesByPath,
                kariCodes: array_keys($kariCodes),
                markedLinesByPath: $markedLinesByPath,
            );

            $seenSiteKeys = [];
            $parsedPaths = $graph['coverage']['parsed_paths'] ?? [];
            foreach ($parsedPaths as $phpPath) {
                $rawSource = $input['files'][$phpPath] ?? null;
                if (! is_string($rawSource)) {
                    continue;
                }
                try {
                    $lines = $sourceLinesByPath[$phpPath] ?? [];
                    $compCandidates = $g3Extractor->extractFromSource(
                        filePath: $phpPath,
                        source: $rawSource,
                        snapshot: $snapshot,
                        catalog: $configCatalog,
                    );
                    $calcCandidates = $calcExtractor->extractFromSource(
                        filePath: $phpPath,
                        source: $rawSource,
                        snapshot: $snapshot,
                        catalog: $configCatalog,
                    );
                    $fileCandidates = array_merge($compCandidates, $calcCandidates);
                    $astContexts = $contextAnalyzer->analyzeSource($rawSource, $fileCandidates);
                    foreach ($fileCandidates as $candIdx => $cand) {
                        $astCtx = $astContexts[$candIdx] ?? ['features' => [], 'unresolved_relations' => [], 'canonical_form' => null];
                        // 各出現ごとに G7 検証を通す（1 件の異常で他を道連れにせず、個別の g7_outcome を保存）
                        $g7Verified = false;
                        $g7Outcome = 'rejected';
                        $g7Classification = null;
                        $g7Binding = $trustedContext->contextBinding;
                        try {
                            $verified = $g7Adapter->verify([$cand], [$phpPath => $rawSource], $trustedContext);
                            $g7Result = $verified['result'];
                            $g7Outcome = $g7Result->outcome->value;
                            $g7Classification = $g7Result->classification();
                            $g7Binding = $verified['request_binding'];
                            $g7Verified = $g7Result->outcome === CandidateVerificationOutcome::Candidate && $g7Result->passed();
                        } catch (Throwable) {
                            $g7Outcome = 'rejected';
                            $g7Classification = 'adapter_error';
                        }

                        $nodeKey = null;
                        if ($cand->enclosingScope !== null && isset($keys[$cand->enclosingScope])) {
                            $nodeKey = $keys[$cand->enclosingScope];
                        }
                        $overlapsCode = null;
                        $overlapReason = null;
                        $countsAsNew = $g7Verified;

                        $viaStartLine = $cand->viaLocation['start_line'] ?? null;
                        if (isset($knownByFileLine[$cand->file][$cand->startLine])) {
                            $overlapsCode = $knownByFileLine[$cand->file][$cand->startLine];
                            $overlapReason = 'same_line_kari_overlap';
                            $countsAsNew = false;
                        } elseif ($viaStartLine !== null && isset($knownByFileLine[$cand->file][$viaStartLine])) {
                            $overlapsCode = $knownByFileLine[$cand->file][$viaStartLine];
                            $overlapReason = 'same_via_line_kari_overlap';
                            $countsAsNew = false;
                        } elseif ($cand->constantName !== null && isset($knownConstByFile[$cand->file][$cand->constantName])) {
                            $overlapsCode = $knownConstByFile[$cand->file][$cand->constantName];
                            $overlapReason = 'same_constant_kari_overlap';
                            $countsAsNew = false;
                        } elseif ($g7Verified) {
                            $siteKey = $cand->file.':'.$cand->startLine.':'.$cand->matchKind.':'.$cand->originSymbol;
                            if (isset($seenSiteKeys[$siteKey])) {
                                $overlapReason = 'same_site_duplicate_candidate';
                                $countsAsNew = false;
                            } else {
                                $seenSiteKeys[$siteKey] = true;
                            }
                        }

                        // 業務別の版・範囲は実際に候補の由来になった設定ファイルに限定する。
                        if ($cand->matchKind === 'config_hop' && $cand->originStatus === 'resolved_in_config' && isset($cand->originLocation['file'])) {
                            $contextFiles[$cand->originLocation['file']] = true;
                        }
                        $extractedCandidates[] = [
                            'node_key' => $nodeKey,
                            'file_path' => $cand->file,
                            'start_line' => $cand->startLine,
                            'end_line' => $cand->endLine,
                            'start_offset' => $cand->startOffset,
                            'end_offset' => $cand->endOffset,
                            'constant_name' => $cand->constantName,
                            'match_kind' => $cand->matchKind,
                            'origin_kind' => $cand->originKind,
                            'origin_symbol' => $cand->originSymbol,
                            'origin_value' => $cand->originValue,
                            'origin_status' => $cand->originStatus,
                            'origin_location' => $cand->originLocation,
                            'origin_content_sha256' => $cand->originContentSha256,
                            'via_variable' => $cand->viaVariable,
                            'via_location' => $cand->viaLocation,
                            'operator' => $cand->operator,
                            'side' => $cand->side,
                            'comparison_expression' => $cand->comparisonExpression,
                            'enclosing_scope' => $cand->enclosingScope,
                            'snippet' => (string) ($lines[$cand->startLine - 1] ?? ''),
                            'content_sha256' => $cand->contentSha256,
                            'evidence_status' => $cand->evidenceStatus,
                            'uncertainty_reason' => $cand->uncertaintyReason,
                            'structural_features_json' => $astCtx['features'],
                            'unresolved_relations_json' => $astCtx['unresolved_relations'],
                            'canonical_form' => $astCtx['canonical_form'],
                            'g7_verified' => $g7Verified,
                            'g7_outcome' => $g7Outcome,
                            'g7_classification' => $g7Classification,
                            'g7_request_binding' => $g7Binding,
                            'overlaps_kari_code' => $overlapsCode,
                            'overlap_reason' => $overlapReason,
                            'counts_as_new' => $countsAsNew,
                        ];
                    }
                } catch (Throwable) {
                    $g3Failed = true;
                }
            }
            $detectedContext = $evidenceIndexer->detectConfigContext(array_intersect_key($configSources, $contextFiles));
            $g3Candidates = $extractedCandidates;
            $g3ScanStatus = $g3Failed ? 'partial' : 'completed';

            return $graph;
        }, 'g1-import-1');

        if ($run->status !== 'succeeded') {
            return;
        }
        $ids = $run->nodes()->pluck('id', 'node_key')->all();
        $rows = [];
        foreach ($matches as $match) {
            $nodeIds = [];
            foreach ($match['node_ids'] as $key) {
                $nodeIds[] = $ids[$key] ?? throw new DomainException('Missing published node.');
            }
            $match['node_ids'] = $nodeIds;
            $rows[] = $match;
        }
        $this->writer->save($importId, $run->id, $rows);

        // G3 候補を confirmed グラフとは別テーブルへ保存し、candidate_scan_status を記録する。
        // snippet は ImportApplier::fitText() で TEXT 列の上限（65,535 バイト）に収める（G7 検証は原文のまま維持）。
        // チャンク分割＋単一トランザクションで保存し、失敗時に部分保存を成功と誤認しない。
        $this->saveCandidates($run, $g3Candidates, $ids, $g3ScanStatus, function (int $lockedImportId) use ($detectedContext, $evidenceDocs): void {
            $this->saveEvidence($lockedImportId, $detectedContext, $evidenceDocs);
        });
    }

    private function saveEvidence(int $importId, array $detectedContext, array $evidenceDocs): void
    {
        $now = now();
        Import::query()->whereKey($importId)->update([
            'declared_version' => $detectedContext['declared_version'],
            'declared_scope' => $detectedContext['declared_scope'],
        ]);
        if ($evidenceDocs !== []) {
            $docRows = [];
            foreach ($evidenceDocs as $doc) {
                $docRows[] = [
                    'import_id' => $importId,
                    'path' => $doc['path'],
                    'path_sha256' => $doc['path_sha256'],
                    'doc_kind' => $doc['doc_kind'],
                    'title' => $doc['title'],
                    'content' => $doc['content'],
                    'content_sha256' => $doc['content_sha256'],
                    'declared_version' => $doc['declared_version'],
                    'declared_scope' => $doc['declared_scope'],
                    'metadata_json' => json_encode($doc['metadata_json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            ImportEvidenceDocument::query()->upsert(
                $docRows,
                ['import_id', 'path_sha256'],
                ['path', 'doc_kind', 'title', 'content', 'content_sha256', 'declared_version', 'declared_scope', 'metadata_json', 'updated_at'],
            );
        }
    }

    /**
     * @param  list<array<string, mixed>>  $g3Candidates
     * @param  array<string, int>  $nodeIdsByKey
     */
    private function saveCandidates(GraphRun $run, array $g3Candidates, array $nodeIdsByKey, string $g3ScanStatus, ?callable $saveEvidence = null): void
    {
        // G6 と同様、待機前に作られた外側の読取ビューを引き継がない。
        if (DB::transactionLevel() !== 0 || DB::getPdo()->inTransaction()) {
            throw new LogicException('Candidate persistence requires its own transaction.');
        }

        $now = now();
        $candRows = [];
        foreach ($g3Candidates as $cand) {
            $originLoc = $cand['origin_location'];
            $viaLoc = $cand['via_location'];
            // G7 検証後に保存用のコピーだけを調整する。識別子や値の部分一致は許さない。
            $cand['origin_file'] = $originLoc['file'] ?? null;
            foreach (['constant_name' => 255, 'origin_symbol' => 512, 'origin_value' => 255, 'origin_file' => 1024, 'via_variable' => 128, 'enclosing_scope' => 512] as $field => $limit) {
                $value = $cand[$field];
                if ($value !== null && (! mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > $limit)) {
                    $cand[$field] = null;
                    $cand['origin_status'] = 'unresolved';
                }
            }
            $candRows[] = [
                'graph_run_id' => $run->id,
                'node_id' => $cand['node_key'] !== null ? ($nodeIdsByKey[$cand['node_key']] ?? null) : null,
                'file_path' => $cand['file_path'],
                'file_path_sha256' => hash('sha256', $cand['file_path']),
                'start_line' => $cand['start_line'],
                'end_line' => $cand['end_line'],
                'start_offset' => $cand['start_offset'],
                'end_offset' => $cand['end_offset'],
                'constant_name' => $cand['constant_name'],
                'match_kind' => $cand['match_kind'],
                'origin_kind' => $cand['origin_kind'],
                'origin_symbol' => $cand['origin_symbol'],
                'origin_value' => $cand['origin_value'],
                'origin_status' => $cand['origin_status'],
                'origin_file' => $cand['origin_file'],
                'origin_start_line' => $originLoc['start_line'] ?? null,
                'origin_end_line' => $originLoc['end_line'] ?? null,
                'origin_start_offset' => $originLoc['start_offset'] ?? null,
                'origin_end_offset' => $originLoc['end_offset'] ?? null,
                'origin_content_sha256' => $cand['origin_content_sha256'],
                'via_variable' => $cand['via_variable'],
                'via_start_line' => $viaLoc['start_line'] ?? null,
                'via_end_line' => $viaLoc['end_line'] ?? null,
                'via_start_offset' => $viaLoc['start_offset'] ?? null,
                'via_end_offset' => $viaLoc['end_offset'] ?? null,
                'operator' => $cand['operator'],
                'side' => $cand['side'],
                'comparison_expression' => is_string($cand['comparison_expression']) ? ImportApplier::fitText(mb_scrub($cand['comparison_expression'], 'UTF-8')) : null,
                'enclosing_scope' => $cand['enclosing_scope'],
                'snippet' => ImportApplier::fitText(mb_scrub($cand['snippet'], 'UTF-8')),
                'content_sha256' => $cand['content_sha256'],
                'status' => 'review_candidate',
                'evidence_status' => $cand['evidence_status'],
                'uncertainty_reason' => $cand['uncertainty_reason'],
                'structural_features_json' => json_encode($cand['structural_features_json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'unresolved_relations_json' => json_encode($cand['unresolved_relations_json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'canonical_form' => $cand['canonical_form'],
                'is_candidate_only' => true,
                'confirmed_kari' => false,
                'g7_verified' => $cand['g7_verified'],
                'g7_outcome' => $cand['g7_outcome'],
                'g7_classification' => $cand['g7_classification'],
                'g7_request_binding' => $cand['g7_request_binding'],
                'overlaps_kari_code' => $cand['overlaps_kari_code'],
                'overlap_reason' => $cand['overlap_reason'],
                'counts_as_new' => $cand['counts_as_new'],
                'origin' => 'g3-unified-extractor-pr-a',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        try {
            DB::transaction(function () use ($run, $candRows, $g3ScanStatus, $saveEvidence): void {
                // G1・G6 と同じ順で排他し、通常読取は両ロックの取得後に行う。
                $import = Import::query()->lockForUpdate()->findOrFail($run->import_id);
                $lockedRun = GraphRun::query()->lockForUpdate()->findOrFail($run->id);
                if ($lockedRun->import_id !== $import->id || $import->status !== ImportStatus::Succeeded
                    || GraphRun::latestPublished($import->id)?->id !== $lockedRun->id) {
                    throw new DomainException('Import or graph is not published.');
                }

                foreach (array_chunk($candRows, self::CANDIDATE_INSERT_CHUNK_SIZE) as $chunk) {
                    if (! GraphReviewCandidate::query()->insert($chunk)) {
                        throw new RuntimeException('Candidate insert failed.');
                    }
                }
                if (GraphReviewCandidate::query()->where('graph_run_id', $lockedRun->id)->count() !== count($candRows)) {
                    throw new RuntimeException('Incomplete candidate set.');
                }
                if ($saveEvidence !== null) {
                    $saveEvidence($import->id);
                }
                if (! $lockedRun->update(['candidate_scan_status' => $g3ScanStatus])) {
                    throw new RuntimeException('Candidate scan status update failed.');
                }
            });
        } catch (Throwable $e) {
            // SQLite は COMMIT が BUSY でも PDO の取引が残る場合がある。
            if (DB::getDriverName() === 'sqlite' && DB::connection()->getPdo()->inTransaction()) {
                DB::getPdo()->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Read `config/*.php` read-only solely to resolve `config_hop` origins (never added to PHP graph nodes).
     *
     * @return array<string, string>
     */
    private function loadConfigSources(string $root): array
    {
        $configDir = rtrim($root, '/\\').DIRECTORY_SEPARATOR.'config';
        if (! is_dir($configDir) || is_link($configDir)) {
            return [];
        }

        $sources = [];
        $base = rtrim(str_replace('\\', '/', $root), '/').'/';
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($configDir, FilesystemIterator::SKIP_DOTS),
        );
        /** @var SplFileInfo $info */
        foreach ($iterator as $info) {
            if (! $info->isFile() || $info->isLink() || strtolower($info->getExtension()) !== 'php') {
                continue;
            }
            if ($info->getSize() > 262144) {
                continue;
            }
            $full = str_replace('\\', '/', $info->getPathname());
            $rel = str_starts_with($full, $base) ? substr($full, strlen($base)) : 'config/'.$info->getFilename();
            $content = file_get_contents($info->getPathname());
            if (is_string($content)) {
                $sources[$rel] = $content;
            }
        }
        ksort($sources, SORT_STRING);

        return $sources;
    }

    private function matchesManifest(Import $import, string $root): bool
    {
        return is_dir($root) && is_string($import->manifest_sha256)
            && hash_equals($import->manifest_sha256, ImportManifest::of($root));
    }
}
