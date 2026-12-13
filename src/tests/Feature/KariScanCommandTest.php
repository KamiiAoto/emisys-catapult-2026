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

    public function test_名前が_utf_8_でないファイルがあっても_ほかの目印を_json_で出す(): void
    {
        $dir = sys_get_temp_dir().'/kari-scan-'.bin2hex(random_bytes(6));
        mkdir($dir);
        file_put_contents("{$dir}/ok.php", "// KARI(Q-001): 読める\n\$a = 1;\n");
        $bad = "{$dir}/caf\xE9.php";
        try {
            if (@file_put_contents($bad, "\$b = 2;\n") === false) {
                $this->markTestSkipped('この OS では UTF-8 でない名前のファイルを作れない');
            }

            $exitCode = Artisan::call('kari:scan', ['path' => $dir]);
            $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

            $this->assertSame(0, $exitCode);
            $this->assertSame(['Q-001'], array_column($output['markers'], 'code'));
            $this->assertSame(['unreadable_file'], array_column($output['warnings'], 'type'));
        } finally {
            @unlink($bad);
            unlink("{$dir}/ok.php");
            rmdir($dir);
        }
    }

    public function test_フォルダがなければ失敗する(): void
    {
        $this->artisan('kari:scan', ['path' => '/no/such/folder'])
            ->expectsOutputToContain('フォルダがありません')
            ->assertExitCode(1);
    }
}
