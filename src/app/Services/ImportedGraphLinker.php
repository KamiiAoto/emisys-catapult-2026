<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ImportStatus;
use App\Models\GraphReviewCandidate;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\ImportEvidenceDocument;
use App\Models\Kari;
use App\Models\KariLocation;
use App\MosaicCode\Candidate\CalculationCandidateExtractor;
use App\MosaicCode\Candidate\ComparisonCandidate;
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

            $reconciledAdopted = $this->reconcileAdoptedKaris(
                $import,
                $snapshot,
                $input['files'],
                $sourceLinesByPath,
                $graph['coverage']['parsed_paths'] ?? [],
                $configCatalog,
            );
            $reconciledScopeKeys = $reconciledAdopted['scope_keys'];
            $reconciledEntries = $reconciledAdopted['entries'];

            $locations = $import->kariLocations()->with('kari')->orderBy('id')->get()->values();
            $markerLocations = $locations->filter(
                static fn (KariLocation $loc): bool => ($loc->kari->source_type ?? Kari::SOURCE_MARKER) !== Kari::SOURCE_CANDIDATE_ADOPTED,
            )->values();
            $markers = $markerLocations->map(static fn (KariLocation $location): array => [
                'code' => $location->kari->code, 'file' => $location->file_path, 'line' => $location->line,
                'snippet' => $location->snippet, 'snippet_hash' => $location->snippet_hash, 'description' => $location->description,
            ])->all();
            $report = (new G1GraphKariMatcher($raw, $snapshot, $input['files']))
                ->matchAll(['markers' => $markers, 'warnings' => []], $snapshot, $raw->manifestSha256);
            if (count($report->results) !== $markerLocations->count() || ! $report->sameVersionDeclaredMatch) {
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
                    'kari_location_id' => $markerLocations[$row['input_index']]->id,
                    'status' => $row['status'], 'node_ids' => $nodeKeys, 'match_level' => $row['match_level'],
                    'precision' => $row['precision'], 'basis' => $row['basis'], 'reason' => $row['reason'],
                ];
            }

            // 再取込み照合された目印なし採用候補（candidate_adopted）の新しい場所を包含ノードへ直接リンクする
            foreach ($locations as $loc) {
                if (($loc->kari->source_type ?? Kari::SOURCE_MARKER) !== Kari::SOURCE_CANDIDATE_ADOPTED) {
                    continue;
                }
                $scopeKey = $reconciledScopeKeys[$loc->kari->code] ?? null;
                $nodeKey = $scopeKey !== null ? ($keys[$scopeKey] ?? null) : null;
                if ($nodeKey !== null) {
                    $matches[] = [
                        'kari_location_id' => $loc->id,
                        'status' => 'linked',
                        'node_ids' => [$nodeKey],
                        'match_level' => 'direct',
                        'precision' => 'exact',
                        'basis' => 'candidate_adopted_reconciled',
                        'reason' => '再取込み照合済み（目印なし採用候補）',
                    ];
                }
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
                if ($loc->marker_present) {
                    $markedLinesByPath[$loc->file_path][] = (int) $loc->line;
                }
                // 既存の目印付き（marker）KARI のみ行・定数単位の重複判定を維持する。
                // 目印なし採用済み（candidate_adopted）は候補単位照合でのみ判定し、同一行の別候補を巻き込まない。
                if (($loc->kari->source_type ?? Kari::SOURCE_MARKER) === Kari::SOURCE_CANDIDATE_ADOPTED) {
                    continue;
                }
                $knownByFileLine[$loc->file_path][$loc->line] = $code;
                if (preg_match('/\bconst\s+([A-Za-z_][A-Za-z0-9_]*)\s*=/', (string) $loc->snippet, $cm) === 1) {
                    $knownConstByFile[$loc->file_path][$cm[1]] = $code;
                }
            }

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
                    $originExpressionFingerprintsByLocation = [];
                    foreach ($fileCandidates as $candidate) {
                        if ($candidate->originKind === 'class_const' && $candidate->originExpressionFingerprint === null) {
                            $originExpressionFingerprintsByLocation = ComparisonCandidate::classConstantExpressionFingerprintsByLocation($rawSource);

                            break;
                        }
                    }
                    $astContexts = $contextAnalyzer->analyzeSource($rawSource, $fileCandidates);
                    $literalFingerprints = ComparisonCandidate::literalControlFlowFingerprints($rawSource, $fileCandidates);
                    foreach ($fileCandidates as $candIdx => $cand) {
                        $astCtx = $astContexts[$candIdx] ?? ['features' => [], 'unresolved_relations' => [], 'canonical_form' => null];
                        $literalGuardFingerprint = $cand->matchKind === 'literal_direct'
                            ? $this->literalGuardFingerprint($astCtx['canonical_form'], $literalFingerprints[$candIdx] ?? null)
                            : null;
                        $originExpressionFingerprint = $this->originExpressionFingerprintForCandidate($cand, $originExpressionFingerprintsByLocation);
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
                        $reconciledCode = $this->findReconciledAdoptedCode($cand, $reconciledEntries, $import);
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
                        } elseif ($reconciledCode !== null) {
                            $overlapsCode = $reconciledCode;
                            $overlapReason = 'adopted_reconciled';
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
                            'literal_guard_fingerprint' => $literalGuardFingerprint,
                            'origin_expression_fingerprint' => $originExpressionFingerprint,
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
                'literal_guard_fingerprint' => $cand['literal_guard_fingerprint'] ?? null,
                'origin_expression_fingerprint' => $cand['origin_expression_fingerprint'] ?? null,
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

    /**
     * 再取込み時に、過去に採用された目印なし仮置き（candidate_adopted）を新版ソースと照合し、
     * 一意一致時は新しい KariLocation を登録、複数一致／未発見時は明示的に保留する。
     *
     * @param  array<string, string>  $files
     * @param  array<string, list<string>>  $sourceLinesByPath
     * @param  list<string>  $parsedPaths
     * @return array{
     *   scope_keys: array<string, ?string>,
     *   entries: list<array{
     *     code: string,
     *     file: string,
     *     start_line: int,
     *     start_offset: int,
     *     end_offset: int,
     *     match_kind: string,
     *     origin_symbol: string,
     *     origin_file: ?string,
     *     origin_start_line: ?int,
     *     operator: string,
     *     side: string,
     *     import_id: int,
     *     commit_sha: ?string
     *   }>
     * }
     */
    private function reconcileAdoptedKaris(
        Import $import,
        SnapshotId $snapshot,
        array $files,
        array $sourceLinesByPath,
        array $parsedPaths,
        ConfigValueCatalog $configCatalog,
    ): array {
        $adoptedKaris = Kari::query()
            ->where('project_id', $import->project_id)
            ->where('source_type', Kari::SOURCE_CANDIDATE_ADOPTED)
            ->orderBy('id')
            ->get();

        if ($adoptedKaris->isEmpty()) {
            return ['scope_keys' => [], 'entries' => []];
        }

        $parsedSet = array_flip($parsedPaths);
        $extractor = new UnifiedComparisonExtractor;
        $calcExtractor = new CalculationCandidateExtractor;
        $contextAnalyzer = new StructuralContextAnalyzer;
        $cacheByPath = [];
        $contextsByPath = [];
        $literalFingerprintsByPath = [];
        $originExpressionFingerprintsByPath = [];
        $reconciledCodes = [];
        $reconciledEntries = [];

        $previous = Import::query()->where('project_id', $import->project_id)->where('status', 'succeeded')
            ->where('id', '<', $import->id)->latest('id')->first();
        $previousRun = $previous ? GraphRun::latestPublished($previous->id) : null;

        foreach ($adoptedKaris as $kari) {
            if ($kari->locations()->where('import_id', $import->id)->exists()) {
                $reconciledCodes[$kari->code] = null;

                continue;
            }

            $prevCand = $previous && $previousRun ? AdoptionEvidence::candidate($kari, $previous, $previousRun) : null;
            if ($prevCand === null) {
                $kari->fill([
                    'reconcile_status' => 'not_found_hold',
                    'reconcile_note' => '前回の候補情報が不足しているため対応不明として保留しました（旧版の位置を現行コードとはみなしません）。',
                    'reconcile_import_id' => $import->id,
                    'reconcile_commit_sha' => $import->commit_sha,
                ])->save();

                continue;
            }

            $path = (string) $prevCand->file_path;
            if (! isset($parsedSet[$path], $files[$path])) {
                $kari->fill([
                    'reconcile_status' => 'not_found_hold',
                    'reconcile_note' => "新版（{$path}）で対象ファイルが見つからないため保留しました（旧版の位置を現行コードとはみなしません）。",
                    'reconcile_import_id' => $import->id,
                    'reconcile_commit_sha' => $import->commit_sha,
                ])->save();

                continue;
            }

            if (! array_key_exists($path, $cacheByPath)) {
                $cacheByPath[$path] = array_merge(
                    $extractor->extractFromSource(
                        filePath: $path,
                        source: $files[$path],
                        snapshot: $snapshot,
                        catalog: $configCatalog,
                    ),
                    $calcExtractor->extractFromSource(
                        filePath: $path,
                        source: $files[$path],
                        snapshot: $snapshot,
                        catalog: $configCatalog,
                    ),
                );
                $needsOriginExpressionFingerprints = false;
                foreach ($cacheByPath[$path] as $candidate) {
                    if ($candidate->originKind === 'class_const' && $candidate->originExpressionFingerprint === null) {
                        $needsOriginExpressionFingerprints = true;

                        break;
                    }
                }
                $originExpressionFingerprintsByPath[$path] = $needsOriginExpressionFingerprints
                    ? ComparisonCandidate::classConstantExpressionFingerprintsByLocation($files[$path])
                    : [];
                $contextsByPath[$path] = $contextAnalyzer->analyzeSource($files[$path], $cacheByPath[$path]);
                $literalFingerprintsByPath[$path] = ComparisonCandidate::literalControlFlowFingerprints($files[$path], $cacheByPath[$path]);
            }

            $matches = [];
            $literalEvidenceAmbiguous = false;
            $literalEvidenceUnavailable = false;
            $classConstExpressionEvidenceUnavailable = false;
            if ($prevCand->match_kind === 'literal_direct') {
                $previousLiteralCandidates = $previousRun->reviewCandidates()
                    ->where('file_path', $path)
                    ->where('match_kind', 'literal_direct')
                    ->where('enclosing_scope', $prevCand->enclosing_scope)
                    ->orderBy('start_offset')
                    ->get();
                $literalResult = $this->matchDirectLiteralByStructure(
                    $prevCand,
                    $previousLiteralCandidates,
                    $cacheByPath[$path],
                    $contextsByPath[$path],
                    $literalFingerprintsByPath[$path],
                );
                $matches = $literalResult['matches'];
                $literalEvidenceAmbiguous = $literalResult['ambiguous'];
                $literalEvidenceUnavailable = $literalResult['evidence_unavailable'];
            } elseif ($prevCand->origin_kind === 'class_const') {
                $previousExpressionFingerprint = $prevCand->getAttribute('origin_expression_fingerprint');
                $previousScope = $prevCand->enclosing_scope;
                $previousOriginFile = $prevCand->origin_file;
                if (($previousExpressionFingerprint !== null
                        && ! $this->isSupportedOriginExpressionFingerprint($previousExpressionFingerprint))
                    || ! is_string($previousScope) || $previousScope === ''
                    || ! is_string($previousOriginFile) || $previousOriginFile === ''
                    || ! is_string($prevCand->origin_symbol) || $prevCand->origin_symbol === ''
                    || ! is_string($prevCand->constant_name) || $prevCand->constant_name === '') {
                    $classConstExpressionEvidenceUnavailable = true;
                } else {
                    $identityMatches = [];
                    foreach ($cacheByPath[$path] as $cand) {
                        if ($cand->originKind === 'class_const'
                            && $cand->originSymbol === $prevCand->origin_symbol
                            && $cand->constantName === $prevCand->constant_name
                            && $cand->enclosingScope === $previousScope
                            && ($cand->originLocation['file'] ?? null) === $previousOriginFile
                            && $cand->matchKind === $prevCand->match_kind
                            && $cand->operator === $prevCand->operator
                            && $cand->side === $prevCand->side) {
                            $identityMatches[] = $cand;
                        }
                    }

                    $exactMatches = array_values(array_filter(
                        $identityMatches,
                        fn (ComparisonCandidate $candidate): bool => $this->sameExactCandidateOccurrence($prevCand, $candidate),
                    ));
                    if (count($exactMatches) === 1) {
                        $matches = $exactMatches;
                    } elseif ($previousExpressionFingerprint === null) {
                        $classConstExpressionEvidenceUnavailable = true;
                    } elseif (count($identityMatches) > 1) {
                        $matches = $identityMatches;
                    } elseif (count($identityMatches) === 1) {
                        $currentExpressionFingerprint = $this->originExpressionFingerprintForCandidate(
                            $identityMatches[0],
                            $originExpressionFingerprintsByPath[$path] ?? [],
                        );
                        if ($this->isSupportedOriginExpressionFingerprint($currentExpressionFingerprint)) {
                            $matches = $identityMatches;
                        } else {
                            $classConstExpressionEvidenceUnavailable = true;
                        }
                    }
                }
            } else {
                foreach ($cacheByPath[$path] as $cand) {
                    $sameOrigin = $prevCand->origin_symbol !== null && $prevCand->origin_symbol !== ''
                        ? $cand->originSymbol === $prevCand->origin_symbol
                        : ($prevCand->constant_name !== null && $cand->constantName === $prevCand->constant_name);
                    $sameOriginFile = ((string) $prevCand->origin_file) === ''
                        || ($cand->originLocation['file'] ?? null) === $prevCand->origin_file;
                    $sameSide = ((string) $prevCand->side) === ''
                        || $cand->side === $prevCand->side;
                    if ($sameOrigin && $sameOriginFile && $sameSide && $cand->matchKind === $prevCand->match_kind && $cand->operator === $prevCand->operator) {
                        $matches[] = $cand;
                    }
                }
            }

            if (count($matches) === 1) {
                $m = $matches[0];
                $lines = $sourceLinesByPath[$path] ?? [];
                $newSnippet = (string) ($lines[$m->startLine - 1] ?? '');
                $newHash = hash('sha256', $newSnippet);
                $originExpressionChanged = $prevCand->origin_kind === 'class_const'
                    && $this->originExpressionFingerprintForCandidate($m, $originExpressionFingerprintsByPath[$path] ?? [])
                        !== $prevCand->getAttribute('origin_expression_fingerprint')
                    && ! $this->sameExactCandidateOccurrence($prevCand, $m);
                $changed = ($prevCand->match_kind !== 'literal_direct' && $newSnippet !== $prevCand->snippet)
                    || $m->originValue !== $prevCand->origin_value
                    || $m->startLine !== $prevCand->start_line
                    || $m->comparisonExpression !== $prevCand->comparison_expression
                    || $originExpressionChanged;

                KariLocation::query()->create([
                    'import_id' => $import->id,
                    'kari_id' => $kari->id,
                    'file_path' => $m->file,
                    'line' => $m->startLine,
                    'snippet' => $newSnippet,
                    'snippet_hash' => $newHash,
                    'description' => $kari->description,
                    'marker_present' => false,
                ]);

                $kari->fill([
                    'reconcile_status' => $changed ? 'changed_matched' : 'matched',
                    'reconcile_note' => $changed
                        ? ($originExpressionChanged
                            ? "新版で対応箇所を照合し、クラス定数の定義式の変更を検知しました（{$m->file}:{$m->startLine}）。計算結果は評価していません。開発者が反映内容を確認してください。"
                            : "新版で対応箇所を照合し、条件または定数値の変更を検知しました（{$m->file}:{$m->startLine}）。開発者が反映内容を確認してください。")
                        : "新版で同じ対応箇所を照合しました（{$m->file}:{$m->startLine}・変更なし）。",
                    'reconcile_import_id' => $import->id,
                    'reconcile_commit_sha' => $import->commit_sha,
                ])->save();

                $reconciledCodes[$kari->code] = $m->enclosingScope;
                $reconciledEntries[] = [
                    'code' => $kari->code,
                    'file' => $m->file,
                    'start_line' => $m->startLine,
                    'start_offset' => $m->startOffset,
                    'end_offset' => $m->endOffset,
                    'match_kind' => $m->matchKind,
                    'origin_symbol' => $m->originSymbol,
                    'origin_file' => $m->originLocation['file'] ?? null,
                    'origin_start_line' => $m->originLocation['start_line'] ?? null,
                    'operator' => $m->operator,
                    'side' => $m->side,
                    'import_id' => (int) $import->id,
                    'commit_sha' => $import->commit_sha,
                ];
            } elseif (count($matches) > 1 || $literalEvidenceAmbiguous) {
                $kari->fill([
                    'reconcile_status' => 'ambiguous_hold',
                    'reconcile_note' => '新版に同一由来の候補が '.count($matches).' 件あり一意に特定できないため保留しました（旧版の位置を現行コードとはみなしません）。',
                    'reconcile_import_id' => $import->id,
                    'reconcile_commit_sha' => $import->commit_sha,
                ])->save();
            } elseif ($literalEvidenceUnavailable || $classConstExpressionEvidenceUnavailable) {
                $kari->fill([
                    'reconcile_status' => 'not_found_hold',
                    'reconcile_note' => $prevCand->origin_kind === 'class_const'
                        ? 'クラス定数式の版付き指紋が欠落または未対応形式のため保留しました（旧版の位置を現行コードとはみなしません）。'
                        : 'リテラル照合証拠（版付き指紋または構造情報）が欠落または未対応形式のため保留しました（旧版の位置を現行コードとはみなしません）。',
                    'reconcile_import_id' => $import->id,
                    'reconcile_commit_sha' => $import->commit_sha,
                ])->save();
            } else {
                $kari->fill([
                    'reconcile_status' => 'not_found_hold',
                    'reconcile_note' => '新版で対応する条件が見つからないため保留しました（条件削除または構造変更の可能性。旧版の位置を現行コードとはみなしません）。',
                    'reconcile_import_id' => $import->id,
                    'reconcile_commit_sha' => $import->commit_sha,
                ])->save();
            }
        }

        return ['scope_keys' => $reconciledCodes, 'entries' => $reconciledEntries];
    }

    /**
     * @param  iterable<GraphReviewCandidate>  $previousCandidates
     * @param  list<ComparisonCandidate>  $currentCandidates
     * @param  array<int, array{features: array<string, float>, unresolved_relations: list<string>, canonical_form: string}>  $currentContexts
     * @param  array<int, string|null>  $currentLiteralFingerprints
     * @return array{matches: list<ComparisonCandidate>, ambiguous: bool, evidence_unavailable: bool}
     */
    private function matchDirectLiteralByStructure(
        GraphReviewCandidate $previousCandidate,
        iterable $previousCandidates,
        array $currentCandidates,
        array $currentContexts,
        array $currentLiteralFingerprints,
    ): array {
        $previousCandidates = is_array($previousCandidates)
            ? array_values($previousCandidates)
            : iterator_to_array($previousCandidates, false);
        $exactMatch = $this->matchUnchangedLiteralOccurrences($previousCandidate, $previousCandidates, $currentCandidates);
        if ($exactMatch !== null) {
            return ['matches' => [$exactMatch], 'ambiguous' => false, 'evidence_unavailable' => false];
        }

        $previousSequence = [];
        $previousTargetIndex = null;
        foreach ($previousCandidates as $candidate) {
            $entry = $this->storedLiteralStructureEntry($candidate);
            if ($entry === null) {
                return ['matches' => [], 'ambiguous' => false, 'evidence_unavailable' => true];
            }
            if ($candidate->id === $previousCandidate->id) {
                $previousTargetIndex = count($previousSequence);
            }
            $previousSequence[] = $entry;
        }

        if ($previousTargetIndex === null) {
            return ['matches' => [], 'ambiguous' => false, 'evidence_unavailable' => false];
        }

        $currentSequence = [];
        foreach ($currentCandidates as $index => $candidate) {
            if ($candidate->matchKind !== 'literal_direct' || $candidate->enclosingScope !== $previousCandidate->enclosing_scope) {
                continue;
            }
            $context = $currentContexts[$index] ?? null;
            $entry = $context !== null
                ? $this->currentLiteralStructureEntry($candidate, $context, $currentLiteralFingerprints[$index] ?? null)
                : null;
            if ($entry === null) {
                return ['matches' => [], 'ambiguous' => false, 'evidence_unavailable' => true];
            }
            $currentSequence[] = ['candidate' => $candidate, 'entry' => $entry];
        }
        usort($currentSequence, static fn (array $left, array $right): int => $left['candidate']->startOffset <=> $right['candidate']->startOffset);

        $targetShape = $previousSequence[$previousTargetIndex]['shape'];
        $previousSameShape = count(array_filter($previousSequence, static fn (array $entry): bool => $entry['shape'] === $targetShape));
        $currentSameShape = count(array_filter($currentSequence, static fn (array $entry): bool => $entry['entry']['shape'] === $targetShape));
        if ($previousSameShape > 1 || $currentSameShape > 1) {
            return ['matches' => [], 'ambiguous' => true, 'evidence_unavailable' => false];
        }

        $currentEntries = array_map(static fn (array $item): array => $item['entry'], $currentSequence);
        $previousShapes = array_map(static fn (array $entry): string => $entry['shape'], $previousSequence);
        $currentShapes = array_map(static fn (array $entry): string => $entry['shape'], $currentEntries);
        if (count($previousSequence) !== count($currentEntries)
            || $previousShapes !== $currentShapes
            || json_encode($previousSequence[$previousTargetIndex], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
                !== json_encode($currentEntries[$previousTargetIndex] ?? null, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) {
            return ['matches' => [], 'ambiguous' => false, 'evidence_unavailable' => false];
        }

        $candidate = $currentSequence[$previousTargetIndex]['candidate'] ?? null;
        if (! $candidate instanceof ComparisonCandidate || $candidate->literalComparisonShape() !== $targetShape) {
            return ['matches' => [], 'ambiguous' => false, 'evidence_unavailable' => false];
        }

        return ['matches' => [$candidate], 'ambiguous' => false, 'evidence_unavailable' => false];
    }

    /**
     * @param  list<GraphReviewCandidate>  $previousCandidates
     * @param  list<ComparisonCandidate>  $currentCandidates
     */
    private function matchUnchangedLiteralOccurrences(
        GraphReviewCandidate $previousCandidate,
        array $previousCandidates,
        array $currentCandidates,
    ): ?ComparisonCandidate {
        $currentScope = array_values(array_filter(
            $currentCandidates,
            static fn (ComparisonCandidate $candidate): bool => $candidate->matchKind === 'literal_direct'
                && $candidate->file === $previousCandidate->file_path
                && $candidate->enclosingScope === $previousCandidate->enclosing_scope,
        ));
        if ($previousCandidates === [] || count($previousCandidates) !== count($currentScope)) {
            return null;
        }

        $matchedCurrent = [];
        $targetMatch = null;
        foreach ($previousCandidates as $stored) {
            $fingerprint = $stored->getAttribute('literal_guard_fingerprint');
            if ($fingerprint !== null
                && (! is_string($fingerprint) || preg_match('/\Aliteral_guard_v(?:1|2|3):[a-f0-9]{64}\z/D', $fingerprint) !== 1)) {
                return null;
            }
            $comparisonExpression = $stored->getAttribute('comparison_expression');
            $scope = $stored->getAttribute('enclosing_scope');
            $operator = $stored->getAttribute('operator');
            $side = $stored->getAttribute('side');
            if (! is_string($comparisonExpression) || trim($comparisonExpression) === ''
                || ! is_string($scope) || trim($scope) === ''
                || ! is_string($operator) || trim($operator) === ''
                || ! in_array($side, ['left', 'right'], true)) {
                return null;
            }

            $exactMatches = [];
            foreach ($currentScope as $index => $current) {
                if (! isset($matchedCurrent[$index]) && $this->sameExactCandidateOccurrence($stored, $current)) {
                    $exactMatches[$index] = $current;
                }
            }
            if (count($exactMatches) !== 1) {
                return null;
            }
            $currentIndex = array_key_first($exactMatches);
            $matchedCurrent[$currentIndex] = true;
            if ((int) $stored->getKey() === (int) $previousCandidate->getKey()) {
                $targetMatch = $exactMatches[$currentIndex];
            }
        }

        return count($matchedCurrent) === count($currentScope) ? $targetMatch : null;
    }

    private function sameExactCandidateOccurrence(GraphReviewCandidate $stored, ComparisonCandidate $current): bool
    {
        $storedContentSha256 = $stored->getAttribute('content_sha256');
        if (! is_string($storedContentSha256)
            || preg_match('/\A[a-f0-9]{64}\z/D', $storedContentSha256) !== 1
            || ! hash_equals($storedContentSha256, $current->contentSha256)) {
            return false;
        }

        $origin = $current->originLocation;
        $via = $current->viaLocation;

        return $stored->file_path === $current->file
            && $stored->start_line === $current->startLine
            && $stored->end_line === $current->endLine
            && $stored->start_offset === $current->startOffset
            && $stored->end_offset === $current->endOffset
            && $stored->match_kind === $current->matchKind
            && $stored->origin_kind === $current->originKind
            && $stored->origin_symbol === $current->originSymbol
            && $stored->origin_value === $current->originValue
            && $stored->origin_status === $current->originStatus
            && $stored->origin_file === ($origin['file'] ?? null)
            && $stored->origin_start_line === ($origin['start_line'] ?? null)
            && $stored->origin_end_line === ($origin['end_line'] ?? null)
            && $stored->origin_start_offset === ($origin['start_offset'] ?? null)
            && $stored->origin_end_offset === ($origin['end_offset'] ?? null)
            && $stored->origin_content_sha256 === $current->originContentSha256
            && $stored->via_variable === $current->viaVariable
            && $stored->via_start_line === ($via['start_line'] ?? null)
            && $stored->via_end_line === ($via['end_line'] ?? null)
            && $stored->via_start_offset === ($via['start_offset'] ?? null)
            && $stored->via_end_offset === ($via['end_offset'] ?? null)
            && $stored->operator === $current->operator
            && $stored->side === $current->side
            && $stored->comparison_expression === $current->comparisonExpression
            && $stored->enclosing_scope === $current->enclosingScope
            && $stored->constant_name === $current->constantName;
    }

    /** @return array{shape: string, features: array<string, float>, unresolved_relations: list<string>, literal_guard_fingerprint: string}|null */
    private function storedLiteralStructureEntry(GraphReviewCandidate $candidate): ?array
    {
        $features = $candidate->getAttribute('structural_features_json');
        $unresolved = $candidate->getAttribute('unresolved_relations_json');
        $expression = $candidate->getAttribute('comparison_expression');
        $originKind = $candidate->getAttribute('origin_kind');
        $originValue = $candidate->getAttribute('origin_value');
        $operator = $candidate->getAttribute('operator');
        $side = $candidate->getAttribute('side');
        $canonicalForm = $candidate->getAttribute('canonical_form');
        $literalGuardFingerprint = $candidate->getAttribute('literal_guard_fingerprint');
        $shape = ComparisonCandidate::storedLiteralComparisonShape(
            is_string($expression) ? $expression : null,
            is_string($originKind) ? $originKind : null,
            is_string($originValue) ? $originValue : null,
            is_string($operator) ? $operator : null,
            is_string($side) ? $side : null,
        );
        if (! is_array($features) || $features === [] || ! is_array($unresolved) || $unresolved !== []
            || ! is_string($canonicalForm) || trim($canonicalForm) === ''
            || ! is_string($literalGuardFingerprint)
            || preg_match('/^literal_guard_v(?:1|2|3):[a-f0-9]{64}$/D', $literalGuardFingerprint) !== 1
            || $shape === null) {
            return null;
        }

        $normalizedFeatures = [];
        foreach ($features as $key => $value) {
            if (! is_string($key) || (! is_int($value) && ! is_float($value))) {
                return null;
            }
            $normalizedFeatures[$key] = (float) $value;
        }
        ksort($normalizedFeatures, SORT_STRING);

        return [
            'shape' => $shape,
            'features' => $normalizedFeatures,
            'unresolved_relations' => [],
            'literal_guard_fingerprint' => $literalGuardFingerprint,
        ];
    }

    /**
     * @param  array{features: array<string, float>, unresolved_relations: list<string>, canonical_form: string}  $context
     * @return array{shape: string, features: array<string, float>, unresolved_relations: list<string>, literal_guard_fingerprint: string}|null
     */
    private function currentLiteralStructureEntry(ComparisonCandidate $candidate, array $context, ?string $literalFingerprint): ?array
    {
        $shape = $candidate->literalComparisonShape();
        $features = $context['features'];
        $unresolved = $context['unresolved_relations'];
        $literalGuardFingerprint = $this->literalGuardFingerprint($context['canonical_form'], $literalFingerprint);
        if ($shape === null || $features === [] || $unresolved !== [] || $literalGuardFingerprint === null) {
            return null;
        }
        ksort($features, SORT_STRING);

        return [
            'shape' => $shape,
            'features' => $features,
            'unresolved_relations' => [],
            'literal_guard_fingerprint' => $literalGuardFingerprint,
        ];
    }

    private function literalGuardFingerprint(mixed $contextCanonicalForm, ?string $literalFingerprint): ?string
    {
        if (! is_string($contextCanonicalForm) || trim($contextCanonicalForm) === '' || $literalFingerprint === null) {
            return null;
        }

        return 'literal_guard_v3:'.hash('sha256', $contextCanonicalForm."\0".$literalFingerprint);
    }

    private function isSupportedOriginExpressionFingerprint(mixed $fingerprint): bool
    {
        return is_string($fingerprint)
            && preg_match('/\Aorigin_expression_v(?:1|2):[a-f0-9]{64}\z/D', $fingerprint) === 1;
    }

    /** @param array<string, string|null> $fingerprintsByLocation */
    private function originExpressionFingerprintForCandidate(ComparisonCandidate $candidate, array $fingerprintsByLocation): ?string
    {
        if ($candidate->originKind !== 'class_const') {
            return null;
        }
        if ($candidate->originExpressionFingerprint !== null) {
            return $candidate->originExpressionFingerprint;
        }
        if ($candidate->originLocation === null) {
            return null;
        }

        $startOffset = $candidate->originLocation['start_offset'];
        $endOffset = $candidate->originLocation['end_offset'];
        if ($startOffset < 0 || $endOffset <= $startOffset) {
            return null;
        }

        return $fingerprintsByLocation[$startOffset.':'.$endOffset] ?? null;
    }

    /**
     * 候補単位（対象版・由来・定義位置・使用位置・比較式）で再取込み照合済み採用 KARI と一致するかを判定する。
     *
     * @param  list<array{
     *   code: string,
     *   file: string,
     *   start_line: int,
     *   start_offset: int,
     *   end_offset: int,
     *   match_kind: string,
     *   origin_symbol: string,
     *   origin_file: ?string,
     *   origin_start_line: ?int,
     *   operator: string,
     *   side: string,
     *   import_id: int,
     *   commit_sha: ?string
     * }>  $reconciledEntries
     */
    private function findReconciledAdoptedCode(
        ComparisonCandidate $cand,
        array $reconciledEntries,
        Import $import,
    ): ?string {
        $originFile = $cand->originLocation['file'] ?? null;
        $originStartLine = $cand->originLocation['start_line'] ?? null;
        foreach ($reconciledEntries as $rec) {
            if ($rec['import_id'] === (int) $import->id
                && $rec['commit_sha'] === $import->commit_sha
                && $rec['file'] === $cand->file
                && $rec['start_line'] === $cand->startLine
                && $rec['start_offset'] === $cand->startOffset
                && $rec['end_offset'] === $cand->endOffset
                && $rec['match_kind'] === $cand->matchKind
                && $rec['origin_symbol'] === $cand->originSymbol
                && $rec['origin_file'] === $originFile
                && $rec['origin_start_line'] === $originStartLine
                && $rec['operator'] === $cand->operator
                && $rec['side'] === $cand->side) {
                return $rec['code'];
            }
        }

        return null;
    }

    private function matchesManifest(Import $import, string $root): bool
    {
        return is_dir($root) && is_string($import->manifest_sha256)
            && hash_equals($import->manifest_sha256, ImportManifest::of($root));
    }
}
