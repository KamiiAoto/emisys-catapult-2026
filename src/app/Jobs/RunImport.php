<?php

namespace App\Jobs;

use App\Enums\ImportStatus;
use App\Exceptions\ImportFailedException;
use App\Models\Import;
use App\Services\GithubRepository;
use App\Services\ImportApplier;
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

    public function handle(GithubRepository $github, ImportApplier $applier): void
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
            $applier->apply($import, $downloaded['root']);
        } catch (ImportFailedException $e) {
            self::markFailed($import, $e->getMessage());
        } catch (Throwable $e) {
            report($e);
            self::markFailed($import, '取り込みの途中で失敗しました。もう一度取り込んでください。');
        } finally {
            File::deleteDirectory($dir);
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
