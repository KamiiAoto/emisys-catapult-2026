<?php

namespace App\Console\Commands;

use Dotenv\Dotenv;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;

/**
 * .env の APP_KEY が空のときだけ作る（make setup から呼ぶ）。
 *
 * 作り直すと，今のセッションや暗号化した GitHub トークンが読めなくなるので，キーがあれば何もしない。
 * 「空」かは Laravel と同じ phpdotenv で読んで決める。key:generate は使わない：
 * key:generate は「APP_KEY=今のキー」の文字だけを置き換えるので，APP_KEY="" だと後ろに "" が残る。
 */
class EnsureAppKey extends Command
{
    protected $signature = 'app:ensure-key';

    protected $description = '.env の APP_KEY が空のときだけ作る';

    private const LINE = '/^[ \t]*(?:export[ \t]+)?APP_KEY[ \t]*=.*$/m';

    public function handle(): int
    {
        $path = $this->laravel->environmentFilePath();
        if (! is_file($path)) {
            $this->error("{$path} がありません。src/.env.example をコピーしてください。");

            return self::FAILURE;
        }

        $contents = (string) file_get_contents($path);
        if ((Dotenv::parse($contents)['APP_KEY'] ?? '') !== '') {
            $this->info('APP_KEY はもうあるので，変えません。');

            return self::SUCCESS;
        }

        $line = 'APP_KEY=base64:'.base64_encode(Encrypter::generateKey((string) config('app.cipher')));
        $contents = preg_match(self::LINE, $contents)
            ? (string) preg_replace_callback(self::LINE, fn () => $line, $contents)
            : rtrim($contents, "\n")."\n{$line}\n";
        file_put_contents($path, $contents);

        $this->info('APP_KEY を作りました。');

        return self::SUCCESS;
    }
}
