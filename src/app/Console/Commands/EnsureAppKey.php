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
        $before = Dotenv::parse($contents);
        if (($before['APP_KEY'] ?? '') !== '') {
            $this->info('APP_KEY はもうあるので，変えません。');

            return self::SUCCESS;
        }

        $key = 'base64:'.base64_encode(Encrypter::generateKey((string) config('app.cipher')));
        $new = array_key_exists('APP_KEY', $before)
            ? (string) preg_replace_callback(self::LINE, fn () => "APP_KEY={$key}", $contents)
            : rtrim($contents, "\n")."\nAPP_KEY={$key}\n";

        // LINE は行ごとに見るので，引用符で囲んだ複数行の値の中の「APP_KEY=」にも当たる。
        // 書く前に読み直し，APP_KEY のほかが 1 つでも変わるなら書かない。
        if (Dotenv::parse($new) !== [...$before, 'APP_KEY' => $key]) {
            $this->error("{$path} のほかの値を変えずに APP_KEY を書けませんでした（ファイルは変えていません）。APP_KEY の行を手で直してください。");

            return self::FAILURE;
        }
        file_put_contents($path, $new);

        $this->info('APP_KEY を作りました。');

        return self::SUCCESS;
    }
}
