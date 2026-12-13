<?php

namespace App\Console\Commands;

use App\Services\MarkerScanner;
use Illuminate\Console\Command;
use JsonException;
use RuntimeException;

/**
 * プロジェクトのフォルダから目印（KARI）を読み取り、JSON で出す（タスク K1）。
 * 出力の形は docs/marker.md。
 *
 * 例：php artisan kari:scan samples/reservation-app/marked
 */
class KariScanCommand extends Command
{
    protected $signature = 'kari:scan {path : 読み取るプロジェクトのフォルダ}';

    protected $description = 'プロジェクトのフォルダから仮置きの目印（KARI）を読み取り、JSON で出す';

    public function handle(MarkerScanner $scanner): int
    {
        $path = (string) $this->argument('path');

        if (! is_dir($path)) {
            $this->error("フォルダがありません：{$path}");

            return self::FAILURE;
        }

        try {
            $result = $scanner->scan($path);
            // JSON にできなければ、空の出力で成功にせず失敗で終わる
            $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (RuntimeException|JsonException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line($json);

        return self::SUCCESS;
    }
}
