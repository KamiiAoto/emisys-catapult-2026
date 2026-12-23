<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GraphReviewCandidate;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\KariLocation;
use App\MosaicCode\Candidate\SelfConstCandidateG7Adapter;
use App\MosaicCode\Candidate\SelfConstComparisonExtractor;
use App\MosaicCode\Graph\Extractor\DirectorySourceLoader;
use App\MosaicCode\Graph\Extractor\ExtractionLimits;
use App\MosaicCode\Graph\Extractor\PhpProjectGraphExtractor;
use App\MosaicCode\Graph\Extractor\SampleGraphExtractor;
use App\MosaicCode\Graph\GraphRunPublisher;
use App\MosaicCode\Graph\Matching\G1GraphKariMatcher;
use App\MosaicCode\Graph\PathIdentityStatus;
use App\MosaicCode\Graph\SnapshotId;
use App\MosaicCode\Verification\CandidateVerificationOutcome;
use App\MosaicCode\Verification\TrustedVerificationContext;
use App\Support\ImportManifest;
use DomainException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Use only the temporary root owned by the current K2 job, before cleanup. */
final readonly class ImportedGraphLinker
{
    /** 27 列 × 30 行 = 810 バインド（SQLite/MySQL の上限内に安全に収める。GraphKariLinkWriter と同水準） */
    public const CANDIDATE_INSERT_CHUNK_SIZE = 30;

    public function __construct(
        private GraphRunPublisher $publisher,
        private GraphKariLinkWriter $writer,
    ) {}

    public function run(int $importId, string $root): void
    {
        $matches = [];
        $g3Candidates = [];
        $g3ScanStatus = 'not_analyzed';
        $run = $this->publisher->run($importId, function (Import $import, GraphRun $run) use ($root, &$matches, &$g3Candidates, &$g3ScanStatus): array {
            if (! $this->matchesManifest($import, $root)) {
                return SampleGraphExtractor::failure('import_manifest_mismatch');
            }

            $snapshot = new SnapshotId((string) $import->project_id, (string) $import->id, (string) $run->id, $import->commit_sha ?? 'import', '.');
            $budget = (new ExtractionLimits)->start();
            $input = (new DirectorySourceLoader)->load($root, '.', $budget, sample: true);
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
            );
            ['graph' => $graph, 'node_keys_by_raw_id' => $keys] = (new SampleGraphExtractor)->normalizeWithNodeKeyMap($raw);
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

            $g3Extractor = new SelfConstComparisonExtractor;
            $g7Adapter = new SelfConstCandidateG7Adapter;
            $trustedContext = TrustedVerificationContext::fromGraphScope(
                graph: $raw->graph,
                manifest: $raw->manifest,
                coverageReport: $raw->coverageReport,
                sourceLinesByPath: $sourceLinesByPath,
                kariCodes: array_keys($kariCodes),
                markedLinesByPath: $markedLinesByPath,
            );

            $seenFileLineConst = [];
            $parsedPaths = $graph['coverage']['parsed_paths'] ?? [];
            foreach ($parsedPaths as $phpPath) {
                $rawSource = $input['files'][$phpPath] ?? null;
                if (! is_string($rawSource)) {
                    continue;
                }
                try {
                    $lines = $sourceLinesByPath[$phpPath] ?? [];
                    $fileCandidates = $g3Extractor->extractFromSource($phpPath, $rawSource, $snapshot);
                    foreach ($fileCandidates as $cand) {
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

                        if (isset($knownByFileLine[$cand->file][$cand->startLine])) {
                            $overlapsCode = $knownByFileLine[$cand->file][$cand->startLine];
                            $overlapReason = 'same_line_kari_overlap';
                            $countsAsNew = false;
                        } elseif (isset($knownConstByFile[$cand->file][$cand->constantName])) {
                            $overlapsCode = $knownConstByFile[$cand->file][$cand->constantName];
                            $overlapReason = 'same_constant_kari_overlap';
                            $countsAsNew = false;
                        } elseif ($g7Verified) {
                            $siteKey = $cand->file.':'.$cand->startLine.':'.$cand->constantName;
                            if (isset($seenFileLineConst[$siteKey])) {
                                $overlapReason = 'same_site_duplicate_candidate';
                                $countsAsNew = false;
                            } else {
                                $seenFileLineConst[$siteKey] = true;
                            }
                        }

                        $extractedCandidates[] = [
                            'node_key' => $nodeKey,
                            'file_path' => $cand->file,
                            'start_line' => $cand->startLine,
                            'end_line' => $cand->endLine,
                            'start_offset' => $cand->startOffset,
                            'end_offset' => $cand->endOffset,
                            'constant_name' => $cand->constantName,
                            'operator' => $cand->operator,
                            'side' => $cand->side,
                            'enclosing_scope' => $cand->enclosingScope,
                            'snippet' => (string) ($lines[$cand->startLine - 1] ?? ''),
                            'content_sha256' => $cand->contentSha256,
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
        $this->saveCandidates($run, $g3Candidates, $ids, $g3ScanStatus);
    }

    /**
     * @param  list<array<string, mixed>>  $g3Candidates
     * @param  array<string, int>  $nodeIdsByKey
     */
    private function saveCandidates(GraphRun $run, array $g3Candidates, array $nodeIdsByKey, string $g3ScanStatus): void
    {
        $now = now();
        $candRows = [];
        foreach ($g3Candidates as $cand) {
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
                'operator' => $cand['operator'],
                'side' => $cand['side'],
                'enclosing_scope' => $cand['enclosing_scope'],
                'snippet' => ImportApplier::fitText($cand['snippet']),
                'content_sha256' => $cand['content_sha256'],
                'status' => 'review_candidate',
                'is_candidate_only' => true,
                'confirmed_kari' => false,
                'g7_verified' => $cand['g7_verified'],
                'g7_outcome' => $cand['g7_outcome'],
                'g7_classification' => $cand['g7_classification'],
                'g7_request_binding' => $cand['g7_request_binding'],
                'overlaps_kari_code' => $cand['overlaps_kari_code'],
                'overlap_reason' => $cand['overlap_reason'],
                'counts_as_new' => $cand['counts_as_new'],
                'origin' => 'g3-self-const-extractor-pr201',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        try {
            DB::transaction(function () use ($run, $candRows, $g3ScanStatus): void {
                $lockedRun = GraphRun::query()->lockForUpdate()->findOrFail($run->id);
                foreach (array_chunk($candRows, self::CANDIDATE_INSERT_CHUNK_SIZE) as $chunk) {
                    if (! GraphReviewCandidate::query()->insert($chunk)) {
                        throw new RuntimeException('Candidate insert failed.');
                    }
                }
                if (GraphReviewCandidate::query()->where('graph_run_id', $lockedRun->id)->count() !== count($candRows)) {
                    throw new RuntimeException('Incomplete candidate set.');
                }
                $lockedRun->update(['candidate_scan_status' => $g3ScanStatus]);
            });
        } catch (Throwable $e) {
            // SQLite は COMMIT が BUSY でも PDO の取引が残る場合がある。
            if (DB::getDriverName() === 'sqlite' && DB::connection()->getPdo()->inTransaction()) {
                DB::getPdo()->rollBack();
            }
            throw $e;
        }
    }

    private function matchesManifest(Import $import, string $root): bool
    {
        return is_dir($root) && is_string($import->manifest_sha256)
            && hash_equals($import->manifest_sha256, ImportManifest::of($root));
    }
}
