<?php

namespace App\Jobs;

use App\Enums\ImportStatus;
use App\Exceptions\ImportFailedException;
use App\Models\Import;
use App\Services\FixDetector;
use App\Services\GithubRepository;
use App\Services\ImportApplier;
use App\Services\ImportedGraphLinker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Throwable;

/**
 * 取込み 1 回分（K2 #30。docs/api.md 5-5）。GitHub から読み、読み取り（K1）にかけ、DB に反映する。
 * 画面の「取り込む」（5-5）から呼ぶ。あとで push での自動取込みを足すときも、このジョブを呼ぶ。
 *
 * 失敗しても imports の行は残し、failed と理由（error_message）を入れる（docs/db.md §4 の 1）。
 */
class RunImport implements ShouldQueue
{
    use Queueable;

    /** やり直さない（同じ取込みを 2 回反映しないように。やり直すときは、画面からもう一度取り込む） */
    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly int $importId) {}

    public function handle(GithubRepository $github, ImportApplier $applier, FixDetector $fixDetector): void
    {
        $import = Import::with('importer')->find($this->importId);
        if ($import === null || $import->status !== ImportStatus::Processing) {
            return;
        }

        $dir = sys_get_temp_dir().'/kari-import-'.$import->id.'-'.Str::random(8);
        File::ensureDirectoryExists($dir, 0700);

        try {
            $downloaded = $github->download($import->source, $import->importer?->github_token, $dir);
            $import->commit_sha = $downloaded['commit_sha'];
            // 読み取りを先にして、目印が見つからなかった仮置きの分だけ、GitHub に差分を聞く（X2 #44）
            $read = $applier->read($downloaded['root']);
            $markedCodes = array_values(array_unique(array_column($read['result']['markers'], 'code')));
            $changes = $this->changes($fixDetector, $import, $downloaded['commit_sha'], $markedCodes);
            $applier->applyRead($import, $downloaded['root'], $read, $changes);
            $this->buildGraph($import, $downloaded['root']);
        } catch (ImportFailedException $e) {
            self::markFailed($import, $e->getMessage());
        } catch (Throwable $e) {
            report($e);
            self::markFailed($import, '取り込みの途中で失敗しました。もう一度取り込んでください。');
        } finally {
            File::deleteDirectory($dir);
        }
    }

    private function buildGraph(Import $import, string $root): void
    {
        try {
            if ($import->refresh()->status === ImportStatus::Succeeded) {
                app(ImportedGraphLinker::class)->run($import->id, $root);
            }
        } catch (Throwable $e) {
            // A graph/link failure must not change successful import status.
            report($e);
        }
    }

    /**
     * 回答済みの仮置きの基準の取込みからの git の差分（X2 #44）。DB のロックを持つ前に、GitHub に聞いておく。
     * 聞けなくても取込みは止めない（その仮置きは、自動では「修正済み」にしないだけ）
     *
     * @param  list<string>  $markedCodes
     * @return array<int, array<string, list<int>|null>>
     */
    private function changes(FixDetector $fixDetector, Import $import, string $headSha, array $markedCodes): array
    {
        try {
            return $fixDetector->fetch($import, $headSha, $markedCodes);
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * 時間切れなどで、handle() の外でジョブが落ちたとき
     */
    public function failed(?Throwable $e): void
    {
        $import = Import::find($this->importId);
        if ($import !== null) {
            self::markFailed($import, '取り込みが時間内に終わりませんでした。もう一度取り込んでください。');
        }
    }

    /**
     * まだ processing のときだけ failed にする（反映を終えて succeeded になった取込みを、上書きしない）。
     * 反映している間は ImportApplier が行をロックしているので、終わるまで待ってから確かめる
     *
     * @return bool failed にしたか
     */
    public static function markFailed(Import $import, string $message): bool
    {
        $updated = Import::query()
            ->whereKey($import->id)
            ->where('status', ImportStatus::Processing->value)
            ->update([
                'status' => ImportStatus::Failed->value,
                'error_message' => $message,
                // 読んだコミットは、失敗しても残す（どのコミットで失敗したかが分かるように。docs/db.md §4 の 2）
                'commit_sha' => $import->commit_sha,
                // 途中・失敗のときは空（docs/db.md §1）
                'warnings' => null,
                'manifest_sha256' => null,
            ]);
        $import->refresh();

        return $updated === 1;
    }
}
