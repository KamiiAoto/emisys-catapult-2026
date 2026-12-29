<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\ImportStatus;
use App\Jobs\RunImport;
use App\Models\Import;
use App\Models\User;
use App\Services\GithubRepository;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** 取り込んだコードから、グラフを出せない理由が画面の文になるまでを通す（GitHub の返事だけ、偽物にする）。 */
final class KariGraphReasonApiTest extends TestCase
{
    use DatabaseMigrations;

    private const OUT_OF_SCOPE = 'この仮置きがあるファイルは、グラフの対象外です。グラフになるのは、いちばん上の app フォルダの、すぐ下にある PHP のファイルだけです。';

    private const MARKED = "<?php\n\nfinal class Rule\n{\n    // KARI(Q-001): 仮の値\n    public const LIMIT = 5;\n}\n";

    /** @param  array<string, string>  $files */
    private function graph(array $files): TestResponse
    {
        $import = Import::factory()->create(['status' => ImportStatus::Processing]);
        $this->mock(GithubRepository::class, function ($mock) use ($files): void {
            $mock->shouldReceive('download')->once()->andReturnUsing(function ($url, $token, $dir) use ($files): array {
                foreach ($files as $path => $body) {
                    File::ensureDirectoryExists(dirname("{$dir}/source/{$path}"));
                    File::put("{$dir}/source/{$path}", $body);
                }

                return ['root' => $dir.'/source', 'commit_sha' => str_repeat('a', 40)];
            });
        });
        app()->call([new RunImport($import->id), 'handle']);
        self::assertSame(ImportStatus::Succeeded, $import->refresh()->status);
        $user = User::factory()->create();
        $import->project->members()->attach($user);
        $this->actingAs($user);

        return $this->reload();
    }

    private function reload(): TestResponse
    {
        $location = DB::table('kari_locations')->sole();

        return $this->getJson("/api/karis/{$location->kari_id}/graph?location_id={$location->id}")->assertOk();
    }

    /** @return array<string, string> */
    private static function fill(string $prefix): array
    {
        return array_fill_keys(array_map(static fn (int $i): string => "{$prefix}{$i}.txt", range(1, 510)), 'x');
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function failures(): array
    {
        return [
            'app の下の階層にしか PHP が無い' => [['app/Models/Rule.php' => self::MARKED], self::OUT_OF_SCOPE],
            'いちばん上ではない app' => [['backend/app/Rule.php' => self::MARKED], self::OUT_OF_SCOPE],
            'PHP ではないファイル' => [['public/rule.js' => "// KARI(Q-001): 仮の値\nconst LIMIT = 5;\n"], self::OUT_OF_SCOPE],
            '読めるはずの PHP が、構文エラーの 1 つだけ' => [['app/Rule.php' => self::MARKED."class {\n"], 'この仮置きがあるファイルを読み取れなかったため、グラフを作れませんでした。'],
            '範囲の外で、数の上限で読まなかった' => [self::fill('a/f') + ['routes/web.php' => self::MARKED], self::OUT_OF_SCOPE],
            '範囲の中だが、数の上限で読まなかった' => [self::fill('a/f') + ['app/Rule.php' => self::MARKED], 'グラフを作れませんでした。'],
        ];
    }

    /** @param  array<string, string>  $files */
    #[DataProvider('failures')]
    public function test_failed_graph_tells_why_when_the_record_says_so(array $files, string $message): void
    {
        $this->graph($files)->assertJsonPath('data.status', 'failed')->assertJsonPath('data.error_message', $message);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function limits(): array
    {
        return [
            'ファイルの数の上限（500）' => [self::fill('public/f')],
            '大きさの合計の上限（10MB）' => [array_fill_keys(array_map(static fn (int $i): string => "public/f{$i}.txt", range(1, 11)), str_repeat('x', 1024 * 1024))],
        ];
    }

    /** @param  array<string, string>  $filler */
    #[DataProvider('limits')]
    public function test_out_of_scope_file_skipped_by_a_limit_is_reported_as_out_of_scope(array $filler): void
    {
        $response = $this->graph(['app/Ok.php' => "<?php\nfinal class Ok {}\n", 'routes/web.php' => self::MARKED] + $filler);

        // 保存の時は「照合できない」のまま（読み出す時に、範囲の外だと分かる）
        self::assertSame('source_or_scope_unverified', DB::table('graph_kari_links')->sole()->reason);
        $response->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.link.status', 'out_of_scope')
            ->assertJsonPath('data.link.reason', 'excluded_path');
    }

    public function test_in_scope_file_skipped_by_the_file_limit_stays_unmatched(): void
    {
        $this->graph(['app/Ok.php' => "<?php\nfinal class Ok {}\n", 'app/Rule.php' => self::MARKED] + self::fill('app/P'))
            ->assertJsonPath('data.link.status', 'unmatched')
            ->assertJsonPath('data.link.reason', 'source_or_scope_unverified');

        // 下の階層まで読んで作ったグラフでは、下の階層も範囲の中
        DB::table('graph_runs')->update(['coverage_detail->scope' => 'app/**/*.php']);
        DB::table('kari_locations')->update(['file_path' => 'app/Services/Rule.php']);
        $this->reload()->assertJsonPath('data.link.status', 'unmatched');
        DB::table('kari_locations')->update(['file_path' => 'routes/web.php']);
        $this->reload()->assertJsonPath('data.link.status', 'out_of_scope');
    }
}
