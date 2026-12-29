<?php

namespace App\Services;

use App\Exceptions\ImportFailedException;
use App\Support\UnifiedDiff;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use ZipArchive;

/**
 * GitHub のリポジトリを、GitHub API で読んでフォルダに展開する（K2 #30。docs/api.md 5-5・docs/db.md §7）。
 *
 * - 取り込む人のトークンで読む。トークンが無い・期限切れ（401）なら、トークンなしで読み直す（公開リポジトリは読める）
 * - ブランチは、リポジトリの既定のブランチ（MVP）
 * - zip（zipball）で受け取り、一番上がフォルダ 1 つだけなら、その中を基準にする（GitHub の zipball はいつもそうなる）
 */
class GithubRepository
{
    /** https://github.com/持ち主/名前（末尾の .git と / は付いていてもよい） */
    private const URL_PATTERN = '~\Ahttps://github\.com/([A-Za-z0-9](?:[A-Za-z0-9-]{0,38}))/([A-Za-z0-9._-]{1,100})/?\z~';

    /** 受け取る zip の大きさの上限 */
    public const MAX_ARCHIVE_BYTES = 100 * 1024 * 1024;

    /** 展開したあとの大きさ・ファイルの数の上限（展開すると大きくなる zip で止まらないように） */
    public const MAX_EXTRACTED_BYTES = 500 * 1024 * 1024;

    public const MAX_ENTRIES = 50_000;

    /** compare API が 1 回で返すファイルの数の上限（GitHub の決まり。これ以上は切り詰められる） */
    public const MAX_COMPARE_FILES = 300;

    /**
     * GitHub のリポジトリの URL なら [持ち主, 名前]。違えば null
     *
     * @return array{0: string, 1: string}|null
     */
    public static function parse(string $url): ?array
    {
        if (preg_match(self::URL_PATTERN, $url, $m) !== 1) {
            return null;
        }
        $name = preg_replace('/\.git\z/', '', $m[2]) ?? $m[2];
        if ($name === '' || $name === '.' || $name === '..') {
            return null;
        }

        return [$m[1], $name];
    }

    /**
     * 既定のブランチの最新のコミットを $dir の下に展開する
     *
     * @return array{root: string, commit_sha: string} root は読み取りに渡すフォルダ
     *
     * @throws ImportFailedException 読めなかった（理由は画面に出す文）
     */
    public function download(string $url, ?string $token, string $dir): array
    {
        $repo = self::parse($url) ?? throw new ImportFailedException('GitHub のリポジトリの URL ではありません。');
        $base = "https://api.github.com/repos/{$repo[0]}/{$repo[1]}";
        $token = filled($token) ? $token : null;

        $info = $this->get("{$base}", $token);
        $branch = $info->json('default_branch');
        if (! is_string($branch) || $branch === '') {
            throw new ImportFailedException('GitHub からリポジトリの情報を読めませんでした。少し待ってから、もう一度取り込んでください。');
        }

        $commit = $this->get("{$base}/commits/".rawurlencode($branch), $token);
        $sha = $commit->json('sha');
        if (! is_string($sha) || preg_match('/\A[0-9a-f]{40}\z/', $sha) !== 1) {
            throw new ImportFailedException('GitHub から最新のコミットを読めませんでした。少し待ってから、もう一度取り込んでください。');
        }

        $zipPath = "{$dir}/repository.zip";
        $this->saveBody($this->get("{$base}/zipball/{$sha}", $token, timeout: 120), $zipPath);

        return ['root' => $this->extract($zipPath, "{$dir}/files"), 'commit_sha' => $sha];
    }

    /**
     * 2 つのコミットの差分を GitHub の compare API で読み、前の版のファイルごとに、消された・書き換えられた行の番号を返す（X2 #44）。
     * 取込みを止めないように、読めなかったときは例外を投げず null を返す（呼ぶ側は「差分が分からない」として扱う）
     *
     * - 前の版のパス（名前を変えたファイルは前の名前）=> 行の番号。差分に出てこないファイルは変わっていない
     * - 消したファイルと、GitHub が中身（patch）を返さなかったファイル（大きい・バイナリなど）は null（分からない）
     * - 新しく足したファイルは、前の版に行が無いので入れない
     * - ファイルが MAX_COMPARE_FILES 以上なら、GitHub が一覧を切り詰めているかもしれないので、全体を null にする
     * - 基準のコミットが分かれ目（merge_base_commit）でない（force push の後など）なら、基準からの差分ではないので、全体を null にする
     * - 名前を変えたファイル（renamed）だけ前の名前で入れる。コピーしたファイル（copied）は、コピー元が別に残っているので入れない
     *
     * @return array<string, list<int>|null>|null
     */
    public function compare(string $url, ?string $token, string $base, string $head): ?array
    {
        $repo = self::parse($url);
        if ($repo === null || preg_match('/\A[0-9a-f]{40}\z/', $base) !== 1 || preg_match('/\A[0-9a-f]{40}\z/', $head) !== 1) {
            return null;
        }
        if ($base === $head) {
            return [];
        }

        try {
            $response = $this->get("https://api.github.com/repos/{$repo[0]}/{$repo[1]}/compare/{$base}...{$head}", filled($token) ? $token : null);
        } catch (ImportFailedException) {
            return null;
        }

        // base...head は、2 つのコミットの分かれ目（merge base）からの差分を返す。force push などで基準のコミットが
        // 今の履歴に無い（diverged）と、基準からの差分にならないので使わない（PR #158 のレビュー）
        if ($response->json('merge_base_commit.sha') !== $base) {
            return null;
        }

        $files = $response->json('files');
        if (! is_array($files) || count($files) >= self::MAX_COMPARE_FILES) {
            return null;
        }

        $changes = [];
        foreach ($files as $file) {
            $status = is_array($file) ? ($file['status'] ?? null) : null;
            // 前の版のパス。previous_filename は、名前を変えたとき（renamed）だけ使う（copied はコピー元が別に残っている）
            $path = is_array($file) ? ($status === 'renamed' ? ($file['previous_filename'] ?? null) : ($file['filename'] ?? null)) : null;
            if (! is_string($status) || ! is_string($path) || $status === 'added' || $status === 'copied') {
                continue;
            }
            $patch = $file['patch'] ?? null;
            $changes[$path] = $status !== 'removed' && is_string($patch) ? UnifiedDiff::changedOldLines($patch) : null;
        }

        return $changes;
    }

    /**
     * zip を $dest に展開し、読み取りに渡すフォルダを返す。一番上がフォルダ 1 つだけなら、その中
     *
     * @throws ImportFailedException
     */
    public function extract(string $zipPath, string $dest): string
    {
        $zip = new ZipArchive;
        if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
            throw new ImportFailedException('GitHub から受け取ったファイルを開けませんでした。もう一度取り込んでください。');
        }

        try {
            if ($zip->numFiles > self::MAX_ENTRIES) {
                throw new ImportFailedException('ファイルの数が多すぎるので、取り込めませんでした（'.number_format(self::MAX_ENTRIES).' 個まで）。');
            }
            $total = 0;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if ($stat === false || ! $this->isSafeEntry($stat['name'])) {
                    throw new ImportFailedException('使えない名前のファイル（名前に「\\」がある物など）があるため、取り込めませんでした。');
                }
                $total += $stat['size'];
                if ($total > self::MAX_EXTRACTED_BYTES) {
                    throw new ImportFailedException('リポジトリが大きすぎるので、取り込めませんでした。');
                }
            }
            if (! is_dir($dest) && ! mkdir($dest, 0700, true) && ! is_dir($dest)) {
                throw new ImportFailedException('GitHub から受け取ったファイルの中身を取り出せませんでした。もう一度取り込んでください。');
            }
            if (! $zip->extractTo($dest)) {
                throw new ImportFailedException('GitHub から受け取ったファイルの中身を取り出せませんでした。もう一度取り込んでください。');
            }
        } finally {
            $zip->close();
        }

        $top = array_values(array_diff(scandir($dest) ?: [], ['.', '..']));
        if (count($top) === 1 && is_dir("{$dest}/{$top[0]}") && ! is_link("{$dest}/{$top[0]}")) {
            return "{$dest}/{$top[0]}";
        }

        return $dest;
    }

    /** フォルダの外に書き出す名前（絶対パス・..・\）を断る */
    private function isSafeEntry(string $name): bool
    {
        if ($name === '' || str_starts_with($name, '/') || str_contains($name, '\\') || str_contains($name, "\0")) {
            return false;
        }

        return ! in_array('..', explode('/', $name), true);
    }

    /**
     * @throws ImportFailedException
     */
    private function get(string $url, ?string $token, int $timeout = 15): Response
    {
        $response = $this->send($url, $token, $timeout);
        // トークンが期限切れ・取り消し済みなら、トークンなしで読み直す（公開リポジトリなら読める）
        if ($response->status() === 401 && $token !== null) {
            $response = $this->send($url, null, $timeout);
        }

        if ($response->successful()) {
            return $response;
        }

        throw new ImportFailedException(match (true) {
            self::isRateLimited($response) => 'GitHub から読み込める回数の上限に達しました。時間をおいて、もう一度取り込んでください。',
            in_array($response->status(), [401, 403, 404], true) => 'リポジトリが見つからないか、見る権限がありません。URL と、取り込む人が GitHub でそのリポジトリを開けるかを確認してください。開ける時は、このアプリにログインし直してから、もう一度取り込んでください。',
            $response->status() === 409 => 'リポジトリが空なので、取り込めませんでした。',
            default => "GitHub から読み込めませんでした（エラー {$response->status()}）。少し待ってから、もう一度取り込んでください。",
        });
    }

    /**
     * 回数の上限で断られたか。GitHub は、上限でも権限が無い時（組織の SSO など）でも 403 を返すので、ヘッダーと本文で分ける
     * https://docs.github.com/en/rest/using-the-rest-api/rate-limits-for-the-rest-api
     */
    private static function isRateLimited(Response $response): bool
    {
        if ($response->status() !== 403) {
            return $response->status() === 429;
        }

        return $response->header('X-RateLimit-Remaining') === '0'
            || $response->header('Retry-After') !== ''
            || str_contains(strtolower($response->body()), 'rate limit');
    }

    /**
     * @throws ImportFailedException
     */
    private function send(string $url, ?string $token, int $timeout): Response
    {
        $http = $this->http($timeout);
        if ($token !== null) {
            $http = $http->withToken($token);
        }

        try {
            return $http->get($url);
        } catch (HttpClientException $e) {
            throw new ImportFailedException('GitHub と通信できませんでした。少し待ってから、もう一度取り込んでください。', previous: $e);
        }
    }

    private function http(int $timeout): PendingRequest
    {
        return Http::accept('application/vnd.github+json')
            ->withHeaders(['X-GitHub-Api-Version' => '2022-11-28'])
            ->connectTimeout(10)
            ->timeout($timeout);
    }

    /**
     * 返事の本文を、少しずつファイルに書く（大きなリポジトリでメモリを使い切らないように）
     *
     * @throws ImportFailedException
     */
    private function saveBody(Response $response, string $path): void
    {
        $body = $response->toPsrResponse()->getBody();
        $out = fopen($path, 'wb');
        if ($out === false) {
            throw new ImportFailedException('取り込んだファイルを保存できませんでした。');
        }

        try {
            if ($body->isSeekable()) {
                $body->rewind();
            }
            $written = 0;
            while (! $body->eof()) {
                $chunk = $body->read(1024 * 1024);
                $written += strlen($chunk);
                if ($written > self::MAX_ARCHIVE_BYTES) {
                    throw new ImportFailedException('リポジトリが大きすぎるので、取り込めませんでした。');
                }
                fwrite($out, $chunk);
            }
        } finally {
            fclose($out);
        }
    }
}
