<?php

namespace Tests\Feature;

use Dotenv\Dotenv;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * make setup が呼ぶ app:ensure-key のテスト。
 * 「空」かどうかは Laravel と同じ phpdotenv の読み方で決める（grep で真似すると、既存のキーを上書きしたり、空を見逃したりする）。
 */
class EnsureAppKeyTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/ensure-app-key-'.uniqid();
        File::makeDirectory($this->dir);
        $this->app->useEnvironmentPath($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function emptyKeys(): array
    {
        return [
            '何もない' => ['APP_KEY='],
            '空の二重引用符' => ['APP_KEY=""'],
            '空の一重引用符' => ["APP_KEY=''"],
            'コメントだけ' => ['APP_KEY=# comment'],
            'Windows の改行' => ["APP_KEY=\r"],
        ];
    }

    #[DataProvider('emptyKeys')]
    public function test_空のキーなら作り，env_が読める形で書く(string $line): void
    {
        $this->writeEnv("APP_NAME=Emisys\n{$line}\nAPP_DEBUG=true\n");

        $this->artisan('app:ensure-key')->assertSuccessful();

        $env = Dotenv::parse($this->readEnv());
        $this->assertMatchesRegularExpression('/^base64:/', $env['APP_KEY']);
        $this->assertSame(32, strlen(base64_decode(substr($env['APP_KEY'], 7), true)));
        // ほかの行は変えない
        $this->assertSame('Emisys', $env['APP_NAME']);
        $this->assertSame('true', $env['APP_DEBUG']);
    }

    /** @return array<string, array{string}> */
    public static function existingKeys(): array
    {
        return [
            'ふつう' => ['APP_KEY=base64:AAAA'],
            '二重引用符' => ['APP_KEY="base64:AAAA"'],
            '= のあとに空白' => ['APP_KEY= "base64:AAAA"'],
            '= の前後に空白' => ['APP_KEY = base64:AAAA'],
            'export 付き' => ['export APP_KEY=base64:AAAA'],
            '後ろにコメント' => ['APP_KEY=base64:AAAA # 本番と同じ'],
        ];
    }

    #[DataProvider('existingKeys')]
    public function test_キーがあれば何も変えない(string $line): void
    {
        $before = "APP_NAME=Emisys\n{$line}\n";
        $this->writeEnv($before);

        $this->artisan('app:ensure-key')->assertSuccessful();

        $this->assertSame($before, $this->readEnv());
    }

    public function test_キーの行が無ければ足す(): void
    {
        $this->writeEnv("APP_NAME=Emisys\n");

        $this->artisan('app:ensure-key')->assertSuccessful();

        $this->assertMatchesRegularExpression('/^base64:/', Dotenv::parse($this->readEnv())['APP_KEY']);
    }

    public function test_複数行の値の中にある_app_key_は書き換えず，末尾に足す(): void
    {
        $before = "EXAMPLE=\"first\nAPP_KEY=\nlast\"\nAPP_NAME=Emisys\n";
        $this->writeEnv($before);

        $this->artisan('app:ensure-key')->assertSuccessful();

        $this->assertStringStartsWith($before, $this->readEnv());
        $env = Dotenv::parse($this->readEnv());
        $this->assertSame("first\nAPP_KEY=\nlast", $env['EXAMPLE']);
        $this->assertSame('Emisys', $env['APP_NAME']);
        $this->assertMatchesRegularExpression('/^base64:/', $env['APP_KEY']);
    }

    public function test_ほかの値が変わってしまうときは，何も書かずに失敗する(): void
    {
        // 本物の空の APP_KEY と、複数行の値の中の APP_KEY= の両方がある
        $before = "EXAMPLE=\"first\nAPP_KEY=\nlast\"\nAPP_KEY=\n";
        $this->writeEnv($before);

        $this->artisan('app:ensure-key')->assertFailed();

        $this->assertSame($before, $this->readEnv());
    }

    public function test_2_回打ってもキーは変わらない(): void
    {
        $this->writeEnv("APP_KEY=\n");

        $this->artisan('app:ensure-key')->assertSuccessful();
        $first = $this->readEnv();
        $this->artisan('app:ensure-key')->assertSuccessful();

        $this->assertSame($first, $this->readEnv());
    }

    public function test_env_が無ければ失敗する(): void
    {
        $this->artisan('app:ensure-key')->assertFailed();
    }

    private function writeEnv(string $contents): void
    {
        File::put($this->dir.'/.env', $contents);
    }

    private function readEnv(): string
    {
        return File::get($this->dir.'/.env');
    }
}
