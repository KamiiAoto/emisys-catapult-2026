<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\ImportStatus;
use App\Models\GraphKariLink;
use App\Models\GraphRun;
use App\Models\Import;
use DomainException;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Throwable;

final class GraphKariLinkWriter
{
    /**
     * DB ID に解決済みの場所別結果を保存する。G2 の返却形式には依存しない。
     * 同じ run には初回のみ書き込む。場所がない場合は 0 行。
     *
     * @param  list<array{kari_location_id:int,status:string,node_ids:list<int>,match_level:?string,precision:?string,basis:string,reason:?string}>  $matches
     * @return int 保存行数
     */
    public function save(int $importId, int $runId, array $matches): int
    {
        // ロック待ちより前の読み取り結果を使わないよう、独立したトランザクションにする。
        if (DB::transactionLevel() !== 0 || DB::getPdo()->inTransaction()) {
            throw new LogicException('G6 requires its own transaction.');
        }

        try {
            return DB::transaction(fn (): int => $this->saveLocked($importId, $runId, $matches));
        } catch (Throwable $e) {
            // SQLite は COMMIT が BUSY でも PDO の取引が残る場合がある。
            if (DB::getDriverName() === 'sqlite' && DB::connection()->getPdo()->inTransaction()) {
                DB::getPdo()->rollBack();
            }
            throw $e;
        }
    }

    private function saveLocked(int $importId, int $runId, array $matches): int
    {
        // G1 公開と同順。RR の最初の通常読取（exists）より先に排他する。
        $import = Import::query()->lockForUpdate()->findOrFail($importId);
        $run = GraphRun::query()->lockForUpdate()->findOrFail($runId);
        if ($run->import_id !== $importId || $run->kariLinks()->exists()) {
            throw new DomainException('Wrong import or run already linked.');
        }

        if ($import->status !== ImportStatus::Succeeded || GraphRun::latestPublished($importId)?->id !== $runId) {
            throw new DomainException('Import or graph is not published.');
        }

        $remaining = array_fill_keys($import->kariLocations()->pluck('id')->all(), true);
        $candidates = [];
        $rows = [];
        $now = now();
        foreach ($matches as $match) {
            $this->validateMatch($match);
            $location = $match['kari_location_id'];
            if (! isset($remaining[$location])) {
                throw new DomainException('Unexpected or repeated location.');
            }
            unset($remaining[$location]);

            foreach ($match['node_ids'] ?: [null] as $nodeId) {
                if ($nodeId !== null) {
                    $candidates[$nodeId] = true;
                }
                $rows[] = [
                    'graph_run_id' => $runId, 'kari_location_id' => $location, 'node_id' => $nodeId,
                    'status' => $match['status'], 'match_level' => $match['match_level'],
                    'precision' => $match['precision'], 'basis' => $match['basis'], 'reason' => $match['reason'],
                    'created_at' => $now, 'updated_at' => $now,
                ];
            }
        }

        if ($remaining !== []) {
            throw new DomainException('Missing locations.');
        }
        if ($candidates !== [] && $run->nodes()->whereIntegerInRaw('id', array_keys($candidates))->count() !== count($candidates)) {
            throw new DomainException('Node outside the target run.');
        }

        // 10 列 × 90 行。SQLite のバインド変数上限にも収め、全分割を一度に確定する。
        foreach (array_chunk($rows, 90) as $chunk) {
            if (! GraphKariLink::query()->insert($chunk)) {
                throw new RuntimeException('Link insert failed.');
            }
        }
        if ($run->kariLinks()->count() !== count($rows)) {
            throw new RuntimeException('Incomplete link set.');
        }

        return count($rows);
    }

    /** @param array<string, mixed> $match */
    private function validateMatch(array $match): void
    {
        if (! is_int($match['kari_location_id'] ?? null)
            || array_diff(array_keys($match), ['kari_location_id', 'status', 'node_ids', 'match_level', 'precision', 'basis', 'reason']) !== []) {
            throw new DomainException('Invalid location result.');
        }
        $nodes = $match['node_ids'] ?? null;
        if (! is_array($nodes) || ! array_is_list($nodes)) {
            throw new DomainException('Invalid candidate list.');
        }
        $seen = [];
        foreach ($nodes as $id) {
            if (! is_int($id) || $id < 1 || isset($seen[$id])) {
                throw new DomainException('Invalid or duplicate candidate.');
            }
            $seen[$id] = true;
        }

        foreach (['match_level' => 20, 'precision' => 20, 'basis' => 64, 'reason' => 64] as $key => $limit) {
            if (! array_key_exists($key, $match)) {
                throw new DomainException('Missing link metadata.');
            }
            $value = $match[$key];
            if ($value === null && $key !== 'basis') {
                continue;
            }
            if (! is_string($value) || trim($value) === '' || ! mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $limit) {
                throw new DomainException('Invalid link metadata.');
            }
        }

        $level = $match['match_level'];
        $validLevel = in_array($level, ['direct', 'enclosing_fallback'], true);
        $valid = match ($match['status'] ?? null) {
            'linked' => count($nodes) === 1 && $validLevel,
            'ambiguous' => count($nodes) >= 2 && ($level === null || $validLevel),
            'unmatched', 'out_of_scope' => $nodes === [] && $level === null && $match['precision'] === null,
            default => false,
        };
        if (! $valid) {
            throw new DomainException('Inconsistent link state.');
        }
    }
}
