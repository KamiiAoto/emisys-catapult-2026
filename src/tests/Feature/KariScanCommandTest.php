<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * php artisan kari:scan（K1）
 */
class KariScanCommandTest extends TestCase
{
    public function test_サンプルを読むと_期待する出力の_json_を出す(): void
    {
        $exitCode = Artisan::call('kari:scan', ['path' => base_path('samples/reservation-app/marked')]);

        $expected = json_decode((string) file_get_contents(base_path('samples/reservation-app/expected/marked.json')), true);
        $this->assertSame(0, $exitCode);
        $this->assertSame($expected, json_decode(Artisan::output(), true));
    }

    public function test_フォルダがなければ失敗する(): void
    {
        $this->artisan('kari:scan', ['path' => '/no/such/folder'])
            ->expectsOutputToContain('フォルダがありません')
            ->assertExitCode(1);
    }
}
