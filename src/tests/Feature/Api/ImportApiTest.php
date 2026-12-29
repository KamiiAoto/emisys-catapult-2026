<?php

namespace Tests\Feature\Api;

use App\Enums\ImportStatus;
use App\Jobs\RunImport;
use App\Models\Import;
use App\Models\Kari;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Concerns\AssertsApiExample;
use Tests\TestCase;
use ZipArchive;

/**
 * K2 #30：取込み（docs/api.md 5-5〜5-7）。GitHub の返事は Http::fake で作る。
 * テストのキューは sync なので、5-5 を呼ぶとジョブ（RunImport）もその場で動く
 */
class ImportApiTest extends TestCase
{
    use AssertsApiExample;
    use RefreshDatabase;

    private const REPO = 'https://github.com/example/reservation-app';

    private const API = 'api.github.com/repos/example/reservation-app';

    private const SHA = '9f2c1b7a4d3e5f60718293a4b5c6d7e8f9012345';

    #[Test]
    public function ログインしていなければ_401(): void
    {
        $project = Project::factory()->create();

        $this->postJson("/api/projects/{$project->id}/imports")->assertUnauthorized();
        $this->getJson("/api/projects/{$project->id}/imports")->assertUnauthorized();
        $this->getJson('/api/imports/1')->assertUnauthorized();
    }

    #[Test]
    public function メンバーでなければ_403(): void
    {
        $project = Project::factory()->create(['repository_url' => self::REPO]);
        $import = Import::factory()->for($project)->create();
        $this->actingAs(User::factory()->create());

        $this->postJson("/api/projects/{$project->id}/imports")->assertForbidden();
        $this->getJson("/api/projects/{$project->id}/imports")->assertForbidden();
        $this->getJson("/api/imports/{$import->id}")->assertForbidden();
        $this->assertSame(1, Import::count());
    }

    #[Test]
    public function 取り込むと_202_で途中の形を返し_ジョブが_github_から読んで反映する(): void
    {
        [$project, $me] = $this->project();
        $me->update(['github_token' => 'gho_token']);
        $this->fakeGithub('marked');

        $response = $this->postJson("/api/projects/{$project->id}/imports")
            ->assertStatus(202)
            ->assertJsonPath('data.status', 'processing')
            ->assertJsonPath('data.source', self::REPO)
            ->assertJsonPath('data.imported_by.id', $me->id);
        $this->assertMatchesApiExample('imports/store', $response);

        $id = $response->json('data.id');
        $show = $this->getJson("/api/imports/{$id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'succeeded')
            ->assertJsonPath('data.commit_sha', self::SHA)
            ->assertJsonPath('data.marker_count', 10)
            ->assertJsonPath('data.new_kari_count', 10)
            ->assertJsonPath('data.error_message', '');
        $this->assertMatchesApiExample('imports/show', $show);
        $this->assertSame(10, $project->karis()->count());

        // 取り込む人のトークンで読む
        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/zipball/'.self::SHA)
            && $r->hasHeader('Authorization', 'Bearer gho_token'));
    }

    #[Test]
    public function 二回取り込むと_二回目の場所が_新しい取込みの行として増える(): void
    {
        [$project] = $this->project();
        $this->fakeGithub('marked');

        $first = $this->postJson("/api/projects/{$project->id}/imports")->assertStatus(202)->json('data.id');
        $second = $this->postJson("/api/projects/{$project->id}/imports")->assertStatus(202)->json('data.id');

        $this->assertSame(10, Import::findOrFail($first)->kariLocations()->count());
        $this->assertSame(10, Import::findOrFail($second)->kariLocations()->count());
        $this->getJson("/api/imports/{$second}")
            ->assertJsonPath('data.marker_count', 10)
            ->assertJsonPath('data.new_kari_count', 0);
    }

    #[Test]
    public function 目印だけ消した版を取り込むと_marker_present_false_の行ができる(): void
    {
        [$project] = $this->project();
        $this->fakeGithub('marked');
        $this->postJson("/api/projects/{$project->id}/imports")->assertStatus(202);

        $this->fakeGithub('unmarked');
        $id = $this->postJson("/api/projects/{$project->id}/imports")->assertStatus(202)->json('data.id');

        $import = Import::findOrFail($id);
        $this->assertSame(10, $import->kariLocations()->where('marker_present', false)->count());
        // marker_count は目印があった場所だけを数える
        $this->getJson("/api/imports/{$id}")->assertJsonPath('data.marker_count', 0);
    }

    #[Test]
    public function repository_url_を送ると_プロジェクトの_url_を書き換えてから取り込む(): void
    {
        [$project] = $this->project(['repository_url' => 'https://github.com/example/old']);
        $this->fakeGithub('marked');

        $this->postJson("/api/projects/{$project->id}/imports", ['repository_url' => self::REPO.'.git'])
            ->assertStatus(202)
            ->assertJsonPath('data.source', self::REPO.'.git');

        $this->assertSame(self::REPO.'.git', $project->fresh()?->repository_url);
        $this->assertSame(ImportStatus::Succeeded, Import::sole()->status);
    }

    #[Test]
    public function url_が無い・github_でない・zip_を送ったら_422(): void
    {
        [$project] = $this->project(['repository_url' => null]);
        Queue::fake();

        $this->postJson("/api/projects/{$project->id}/imports")
            ->assertUnprocessable()->assertJsonValidationErrors('repository_url');
        foreach (['https://gitlab.com/example/app', 'https://github.com/example', 'https://github.com/example/app/tree/main', 'github.com/example/app', 'https://github.com/example/..'] as $url) {
            $this->postJson("/api/projects/{$project->id}/imports", ['repository_url' => $url])
                ->assertUnprocessable()->assertJsonValidationErrors('repository_url');
        }
        $this->post("/api/projects/{$project->id}/imports", ['repository_url' => self::REPO, 'file' => 'x.zip'], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('file');

        $this->assertSame(0, Import::count());
        $this->assertNull($project->fresh()?->repository_url);
        Queue::assertNothingPushed();
    }

    #[Test]
    public function 取り込んでいる途中に_もう一度取り込むと_409(): void
    {
        [$project] = $this->project();
        Import::factory()->for($project)->create(['status' => ImportStatus::Processing]);
        Queue::fake();

        $this->postJson("/api/projects/{$project->id}/imports")->assertStatus(409);

        $this->assertSame(1, Import::count());
        Queue::assertNothingPushed();
    }

    #[Test]
    public function 長く途中のままの取込みは_失敗にして_取り込み直せる(): void
    {
        [$project] = $this->project();
        $stale = Import::factory()->for($project)->create([
            'status' => ImportStatus::Processing,
            'created_at' => now()->subMinutes(16),
        ]);
        Queue::fake();

        $this->postJson("/api/projects/{$project->id}/imports")->assertStatus(202);

        $stale->refresh();
        $this->assertSame(ImportStatus::Failed, $stale->status);
        $this->assertNotSame('', (string) $stale->error_message);
        Queue::assertPushed(RunImport::class, 1);
    }

    #[Test]
    public function 読めないリポジトリは_失敗にして理由を残す(): void
    {
        [$project] = $this->project();
        Http::fake([self::API => Http::response(['message' => 'Not Found'], 404)]);

        $id = $this->postJson("/api/projects/{$project->id}/imports")->assertStatus(202)->json('data.id');

        $show = $this->getJson("/api/imports/{$id}")
            ->assertJsonPath('data.status', 'failed')
            ->assertJsonPath('data.marker_count', 0)
            ->assertJsonPath('data.warnings', []);
        $this->assertStringContainsString('見る権限がありません', $show->json('data.error_message'));
        $this->assertMatchesApiExample('imports/store', $show);
        $this->assertSame(0, Kari::count());
    }

    /** @return array<string, array{int, array<string, string>, string, string}> */
    public static function refusals(): array
    {
        $limit = '回数の上限に達しました';
        $denied = '見る権限がありません';

        return [
            '残りの回数が 0 の 403' => [403, ['X-RateLimit-Remaining' => '0'], 'API rate limit exceeded for user ID 1.', $limit],
            '待つ秒数が付いた 403' => [403, ['X-RateLimit-Remaining' => '4990', 'Retry-After' => '60'], 'Slow down.', $limit],
            '本文に上限と書いてある 403' => [403, ['X-RateLimit-Remaining' => '4990'], 'You have exceeded a secondary rate limit.', $limit],
            'JSON でない本文に上限と書いてある 403' => [403, [], '<p>You have exceeded a secondary rate limit.</p>', $limit],
            '429 はいつも上限' => [429, [], '', $limit],
            '組織の SSO で許可されていない 403' => [403, ['X-RateLimit-Remaining' => '4990'], 'Resource protected by organization SAML enforcement.', $denied],
            'ヘッダーの無い 403' => [403, [], 'Forbidden', $denied],
        ];
    }

    /** @param  array<string, string>  $headers */
    #[Test]
    #[DataProvider('refusals')]
    public function github_に断られた理由を_回数の上限と権限で分ける(int $status, array $headers, string $message, string $expected): void
    {
        [$project] = $this->project();
        Http::fake([self::API => Http::response(str_starts_with($message, '<') ? $message : ['message' => $message], $status, $headers)]);

        $id = $this->postJson("/api/projects/{$project->id}/imports")->assertStatus(202)->json('data.id');

        $this->assertStringContainsString($expected, $this->getJson("/api/imports/{$id}")->assertJsonPath('data.status', 'failed')->json('data.error_message'));
    }

    #[Test]
    public function トークンが期限切れなら_トークンなしで読み直す(): void
    {
        [$project, $me] = $this->project();
        $me->update(['github_token' => 'gho_expired']);
        $zip = $this->zipOf('marked');
        Http::fake(function (HttpRequest $r) use ($zip) {
            if ($r->hasHeader('Authorization')) {
                return Http::response(['message' => 'Bad credentials'], 401);
            }

            return $this->githubResponse($r, $zip);
        });

        $id = $this->postJson("/api/projects/{$project->id}/imports")->assertStatus(202)->json('data.id');

        $this->assertSame(ImportStatus::Succeeded, Import::findOrFail($id)->status);
    }

    #[Test]
    public function 取込みの履歴は新しい順で_例と同じ形(): void
    {
        [$project] = $this->project();
        $old = Import::factory()->for($project)->create(['created_at' => now()->subDay()]);
        $failed = Import::factory()->for($project)->create([
            'status' => ImportStatus::Failed, 'error_message' => '読めませんでした。', 'commit_sha' => null, 'created_at' => now()->subHour(),
        ]);
        $processing = Import::factory()->for($project)->create(['status' => ImportStatus::Processing, 'commit_sha' => null]);
        Import::factory()->create(); // ほかのプロジェクト

        $response = $this->getJson("/api/projects/{$project->id}/imports")->assertOk();

        $this->assertSame([$processing->id, $failed->id, $old->id], array_column($response->json('data'), 'id'));
        $this->assertMatchesApiExample('imports/index', $response);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{Project, User}
     */
    private function project(array $attributes = []): array
    {
        $me = User::factory()->create();
        $project = Project::factory()->create(['repository_url' => self::REPO, ...$attributes]);
        $project->members()->attach($me);
        $this->actingAs($me);

        return [$project, $me];
    }

    /** 偽の GitHub が今返す zip。Http::fake は先に登録したものが答えるので、登録は 1 回にして中身だけ替える */
    private ?string $zip = null;

    /** サンプルの版（marked・unmarked など）を zipball として返す GitHub にする */
    private function fakeGithub(string $version): void
    {
        $registered = $this->zip !== null;
        $this->zip = $this->zipOf($version);
        if (! $registered) {
            Http::fake(fn (HttpRequest $r) => $this->githubResponse($r, (string) $this->zip));
        }
    }

    private function githubResponse(HttpRequest $r, string $zip): mixed
    {
        $path = (string) parse_url($r->url(), PHP_URL_PATH);

        return match (true) {
            $path === '/repos/example/reservation-app' => Http::response(['default_branch' => 'main']),
            $path === '/repos/example/reservation-app/commits/main' => Http::response(['sha' => self::SHA]),
            $path === '/repos/example/reservation-app/zipball/'.self::SHA => Http::response($zip, 200, ['Content-Type' => 'application/zip']),
            default => Http::response(['message' => 'Not Found'], 404),
        };
    }

    /** GitHub の zipball と同じく、一番上に「持ち主-名前-コミット」のフォルダを 1 つ置いた zip */
    private function zipOf(string $version): string
    {
        $source = base_path("samples/reservation-app/{$version}");
        $path = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $relative = substr($file->getPathname(), strlen($source) + 1);
            $zip->addFile($file->getPathname(), 'example-reservation-app-9f2c1b7/'.$relative);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }
}
