<?php

declare(strict_types=1);

namespace Tests\Feature\MosaicCode;

use App\Enums\ImportStatus;
use App\Enums\KariStatus;
use App\Jobs\RunImport;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\Kari;
use App\Models\Project;
use App\Models\User;
use App\Services\GithubRepository;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\Concerns\UsesAnswerLink;
use Tests\TestCase;

/**
 * PR-C 単独検証（PR-D の質問生成器・デモ Seeder・外部 API なし）:
 * 1. 目印なし候補の明示採用（G7 検証・最新版の照合・由来区別・誤警告なし）
 * 2. 重複採用の冪等性（200）および古い取込み版の候補採用拒否（409 version_mismatch）
 * 3. 同一行の別候補（OPEN_HOUR / CLOSE_HOUR / 0）の独立性維持
 * 4. 採用 → 手書き質問 → ローカル送信 → 架空回答 → impact_guide（auto_code_modified=false）
 *    → コード修正 → 再取込み（重複登録なし・changed_matched・answered と fixed の独立管理）→ 反映確認（fixed）
 * 5. 再取込み時の複数一致（ambiguous_hold）および条件消失（not_found_hold）の明示保留
 */
final class PrCCandidateAdoptionAndReconcileTest extends TestCase
{
    use DatabaseMigrations, UsesAnswerLink;

    private function runFixtureImport(Project $project, User $member, string $sourceDir, string $sha): Import
    {
        $import = Import::factory()->create([
            'project_id' => $project->id,
            'imported_by' => $member->id,
            'status' => ImportStatus::Processing,
        ]);

        $this->mock(GithubRepository::class, function ($mock) use ($sourceDir, $sha): void {
            $mock->shouldReceive('download')->once()->andReturnUsing(function ($url, $token, $dir) use ($sourceDir, $sha): array {
                $root = $dir.'/source';
                self::assertTrue(File::copyDirectory($sourceDir, $root));

                return ['root' => $root, 'commit_sha' => $sha];
            });
            $mock->shouldReceive('compare')->andReturn(null);
        });

        app()->call([new RunImport($import->id), 'handle']);

        return $import->refresh();
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @return array<string, mixed>|null
     */
    private function findCandidate(array $candidates, string $file, string $token, string $operator): ?array
    {
        foreach ($candidates as $c) {
            if (($c['file'] ?? '') === $file
                && (string) ($c['token'] ?? '') === $token
                && (string) ($c['operator'] ?? '') === $operator) {
                return $c;
            }
        }

        return null;
    }

    public function test_adopt_answer_modify_reimport_reconcile_and_duplicate_or_stale_guards(): void
    {
        $unmarked = base_path('samples/reservation-app/unmarked');
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);

        // 1. Import #1 (C4 unmarked) — zero auto-created KARIs
        $import1 = $this->runFixtureImport($project, $member, $unmarked, str_repeat('1', 40));
        self::assertSame(ImportStatus::Succeeded, $import1->status);
        self::assertSame(0, Kari::query()->where('project_id', $project->id)->count());

        $map1 = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        $openCand = $this->findCandidate($map1['candidates'], 'app/ReservationRules.php', 'self::OPEN_HOUR', '<');
        $closeCand = $this->findCandidate($map1['candidates'], 'app/ReservationRules.php', 'self::CLOSE_HOUR', '>');
        self::assertNotNull($openCand);
        self::assertNotNull($closeCand);

        // 2. Adopt OPEN_HOUR -> C-001 (candidate_adopted, no false marker warning)
        $adopted = $this->actingAs($member)
            ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$openCand['db_id']}/adopt", [
                'description' => '受付開始時刻が未決のため、ひとまず 9 時としている',
                'reason' => '目印なし候補から採用',
            ])
            ->assertCreated()
            ->assertJsonPath('data.code', 'C-001')
            ->assertJsonPath('data.source_type', Kari::SOURCE_CANDIDATE_ADOPTED)
            ->assertJsonPath('data.warnings', [])
            ->assertJsonPath('data.impact_guide.auto_code_modified', false)
            ->json('data');
        $kariId = (int) $adopted['id'];

        // Duplicate adoption is idempotent (200, same C-001)
        $this->actingAs($member)
            ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$openCand['db_id']}/adopt", [
                'description' => '重複採用テスト',
            ])
            ->assertOk()
            ->assertJsonPath('data.id', $kariId)
            ->assertJsonPath('data.code', 'C-001');
        self::assertSame(1, Kari::query()->where('project_id', $project->id)->count());

        // 3. Manual draft -> send locally -> customer answer
        $draft = $this->actingAs($member)
            ->postJson("/api/karis/{$kariId}/questions", [
                'body' => '受付の正式な開始時刻をご教示ください。',
                'options' => [['body' => '10 時から']],
            ])
            ->assertCreated()
            ->json('data');

        $questionId = $draft['id'];
        $this->postJson("/api/questions/{$questionId}/send", ['draft_version' => $draft['draft_version']])->assertOk();
        $token = (string) $project->refresh()->answer_token;
        $this->postAnswer($token, $questionId, ['body' => '正式な開始時刻は 10 時です。'])->assertCreated();

        $detailAnswered = $this->actingAs($member)->getJson("/api/karis/{$kariId}")->assertOk()->json('data');
        self::assertSame('answered', $detailAnswered['status']);
        self::assertSame('candidate_adopted', $detailAnswered['source_type']);
        self::assertSame([], $detailAnswered['warnings']);
        self::assertFalse($detailAnswered['impact_guide']['auto_code_modified']);
        self::assertStringContainsString('10 時', (string) $detailAnswered['impact_guide']['answer_summary']);

        // 4. Developer modifies OPEN_HOUR 9 -> 10 and re-imports (#2)
        $tmp2 = sys_get_temp_dir().'/emisys-prc-v2-'.uniqid();
        self::assertTrue(File::copyDirectory($unmarked, $tmp2));
        try {
            $rules = $tmp2.'/app/ReservationRules.php';
            File::put($rules, str_replace('public const OPEN_HOUR = 9;', 'public const OPEN_HOUR = 10;', (string) File::get($rules)));
            $import2 = $this->runFixtureImport($project, $member, $tmp2, str_repeat('2', 40));
            self::assertSame(ImportStatus::Succeeded, $import2->status);
        } finally {
            File::deleteDirectory($tmp2);
        }

        // Stale candidate from import #1 MUST be rejected with 409 version_mismatch
        $this->actingAs($member)
            ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$closeCand['db_id']}/adopt", [
                'description' => '古い版の候補採用試行',
            ])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'version_mismatch');

        // Reconciled C-001: NO duplicate KARI, changed_matched, still 'answered' (NOT auto-fixed!)
        self::assertSame(1, Kari::query()->where('project_id', $project->id)->count());
        $detailReconciled = $this->actingAs($member)->getJson("/api/karis/{$kariId}")->assertOk()->json('data');
        self::assertSame('changed_matched', $detailReconciled['reconcile_status']);
        self::assertSame('answered', $detailReconciled['status']);
        self::assertSame([], $detailReconciled['warnings']);

        // CLOSE_HOUR on same line remains independent in import #2
        $map2 = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        $openV2 = $this->findCandidate($map2['candidates'], 'app/ReservationRules.php', 'self::OPEN_HOUR', '<');
        $closeV2 = $this->findCandidate($map2['candidates'], 'app/ReservationRules.php', 'self::CLOSE_HOUR', '>');
        self::assertNotNull($openV2);
        self::assertNotNull($closeV2);
        self::assertSame($kariId, $openV2['adopted_kari_id']);
        self::assertFalse($openV2['counts_as_new']);
        self::assertNull($closeV2['adopted_kari_id']);
        self::assertTrue($closeV2['counts_as_new']);

        $this->postJson("/api/projects/{$project->id}/structure-map/candidates/{$openV2['db_id']}/adopt", ['description' => '再採用'])->assertOk()->assertJsonPath('data.id', $kariId);
        self::assertSame(1, Kari::count());
        $this->postJson("/api/projects/{$project->id}/structure-map/candidates/{$closeV2['db_id']}/adopt", ['description' => '別条件'])->assertCreated()->assertJsonPath('data.code', 'C-002');

        // Developer explicitly confirms code reflection -> fixed
        $this->actingAs($member)
            ->patchJson("/api/karis/{$kariId}/status", ['status' => KariStatus::Fixed->value])
            ->assertOk()
            ->assertJsonPath('data.status', 'fixed');

        // 5. Re-import with 2 identical OPEN_HOUR < comparisons -> ambiguous_hold
        $tmp3 = sys_get_temp_dir().'/emisys-prc-v3-'.uniqid();
        self::assertTrue(File::copyDirectory($unmarked, $tmp3));
        try {
            $rules = $tmp3.'/app/ReservationRules.php';
            $src = (string) File::get($rules);
            $src = str_replace(
                'return $errors;',
                "if (\$startHour < self::OPEN_HOUR) { \$errors[] = 'dup'; }\n        return \$errors;",
                $src,
            );
            File::put($rules, $src);
            $this->runFixtureImport($project, $member, $tmp3, str_repeat('3', 40));
        } finally {
            File::deleteDirectory($tmp3);
        }
        self::assertSame('ambiguous_hold', Kari::query()->findOrFail($kariId)->reconcile_status);

        // 6. Re-import with OPEN_HOUR < removed -> not_found_hold
        $tmp4 = sys_get_temp_dir().'/emisys-prc-v4-'.uniqid();
        self::assertTrue(File::copyDirectory($unmarked, $tmp4));
        try {
            $rules = $tmp4.'/app/ReservationRules.php';
            File::put($rules, str_replace('$startHour < self::OPEN_HOUR || ', '', (string) File::get($rules)));
            $this->runFixtureImport($project, $member, $tmp4, str_repeat('4', 40));
        } finally {
            File::deleteDirectory($tmp4);
        }
        self::assertSame('not_found_hold', Kari::query()->findOrFail($kariId)->reconcile_status);
        $restored = $this->runFixtureImport($project, $member, $unmarked, str_repeat('5', 40));
        $held = Kari::findOrFail($kariId);
        self::assertSame('not_found_hold', $held->reconcile_status);
        self::assertSame($restored->id, $held->reconcile_import_id);
        self::assertFalse($held->locations()->where('import_id', $restored->id)->exists());
        $this->getJson("/api/karis/{$kariId}")->assertOk()->assertJsonPath('data.impact_guide', null);

    }

    public function test_marked_kari_path_and_pr_b_defaults_remain_intact(): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);

        $this->runFixtureImport($project, $member, base_path('samples/reservation-app/marked'), str_repeat('m', 40));
        $q001 = Kari::query()->where('project_id', $project->id)->where('code', 'Q-001')->firstOrFail();
        self::assertSame(Kari::SOURCE_MARKER, $q001->source_type);

        $map = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        self::assertSame('app/*.php', $map['coverage']['scope']);
        self::assertFalse($map['role_classifier_meta']['include_pretrained']);
        self::assertSame(0, $map['role_classifier_meta']['synthetic_training_count']);
    }

    public static function topLevelIndentations(): array
    {
        return ['without indentation' => [false], 'with indentation' => [true]];
    }

    #[DataProvider('topLevelIndentations')]
    public function test_adopted_top_level_candidate_reimport_keeps_all_graph_links(bool $indented): void
    {
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $source = sys_get_temp_dir().'/prc-top-level-'.uniqid();
        self::assertTrue(File::copyDirectory(base_path('samples/reservation-app/marked'), $source));

        try {
            $indent = $indented ? '    ' : '';
            File::put($source.'/app/TopLevelGate.php', "<?php\nfunction canEnter(int \$hour): bool\n{\n{$indent}if (\$hour < 9) {\n        return false;\n    }\n\n    return true;\n}\n");
            $import1 = $this->runFixtureImport($project, $member, $source, str_repeat('6', 40));
            self::assertSame(ImportStatus::Succeeded, $import1->status);

            $map1 = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
            $candidate = null;
            foreach ($map1['candidates'] as $row) {
                if (($row['file'] ?? '') === 'app/TopLevelGate.php' && (string) ($row['operator'] ?? '') === '<') {
                    $candidate = $row;
                    break;
                }
            }
            self::assertNotNull($candidate);
            $candidateId = (int) $candidate['db_id'];
            $adopted = $this->postJson("/api/projects/{$project->id}/structure-map/candidates/{$candidateId}/adopt", [
                'description' => 'トップレベル条件の再取込み照合',
                'reason' => '字下げ差分の回帰確認',
            ])->assertCreated()->json('data');
            $kari = Kari::query()->findOrFail((int) $adopted['id']);

            $import2 = $this->runFixtureImport($project, $member, $source, str_repeat('7', 40));
            self::assertSame(ImportStatus::Succeeded, $import2->status);
            $run = GraphRun::latestPublished($import2->id);
            self::assertNotNull($run);
            self::assertSame('succeeded', $run->status);

            $kari = $kari->fresh();
            self::assertSame('matched', $kari->reconcile_status);
            $location = $kari->locations()->where('import_id', $import2->id)->sole();
            self::assertSame('app/TopLevelGate.php', $location->file_path);
            self::assertSame(1, $kari->locations()->where('import_id', $import2->id)->count());

            $link = DB::table('graph_kari_links')->where('graph_run_id', $run->id)
                ->where('kari_location_id', $location->id)->sole();
            self::assertSame('linked', $link->status);
            self::assertSame('app/TopLevelGate.php', DB::table('graph_nodes')->where('id', $link->node_id)->value('path'));

            $map2 = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
            $displayed = collect($map2['karis'])->firstWhere('location_id', $location->id);
            self::assertNotNull($displayed);
            self::assertSame('linked', $displayed['link_status']);
            self::assertSame('app/TopLevelGate.php', $displayed['file']);
            self::assertNotNull($displayed['node_id']);
            $displayedNode = collect($map2['nodes'])->firstWhere('id', $displayed['node_id']);
            self::assertNotNull($displayedNode);
            self::assertSame('app/TopLevelGate.php', $displayedNode['path']);

            $locationIds = DB::table('kari_locations')->where('import_id', $import2->id)->orderBy('id')->pluck('id')->all();
            $linkedLocationIds = DB::table('graph_kari_links')->where('graph_run_id', $run->id)
                ->orderBy('kari_location_id')->pluck('kari_location_id')->all();
            sort($locationIds);
            sort($linkedLocationIds);
            self::assertSame($locationIds, $linkedLocationIds);

            $markedLocationIds = DB::table('kari_locations')->join('karis', 'karis.id', '=', 'kari_locations.kari_id')
                ->where('kari_locations.import_id', $import2->id)->where('karis.source_type', Kari::SOURCE_MARKER)
                ->pluck('kari_locations.id')->all();
            self::assertNotEmpty($markedLocationIds);
            $markedLinks = DB::table('graph_kari_links')->where('graph_run_id', $run->id)->whereIn('kari_location_id', $markedLocationIds)->get();
            self::assertCount(count($markedLocationIds), $markedLinks);
        } finally {
            File::deleteDirectory($source);
        }
    }

    private function setupProject(): Project
    {
        $m = User::factory()->create();
        $p = Project::factory()->create(['created_by' => $m->id]);
        $p->members()->attach($m->id);
        $this->actingAs($m);

        return $p;
    }

    private function candidateId(Project $p, bool $open = true): int
    {
        $map = $this->getJson("/api/projects/{$p->id}/structure-map")->assertOk()->json('data');

        return $this->findCandidate($map['candidates'], 'app/ReservationRules.php', $open ? 'self::OPEN_HOUR' : 'self::CLOSE_HOUR', $open ? '<' : '>')['db_id'];
    }

    public function test_previous_version_is_the_baseline(): void
    {
        $p = $this->setupProject();
        $dir = sys_get_temp_dir().'/prc-'.uniqid();
        File::copyDirectory(base_path('samples/reservation-app/unmarked'), $dir);
        try {
            $path = $dir.'/app/ReservationRules.php';
            $src = File::get($path);
            $id = $original = null;
            foreach ([30, 60, 60, 90] as $i => $v) {
                File::put($path, str_replace('OPEN_HOUR = 9;', "OPEN_HOUR = {$v};", $src));
                $import = $this->runFixtureImport($p, User::sole(), $dir, str_repeat((string) ($i + 1), 40));
                self::assertSame(ImportStatus::Succeeded, $import->status);
                if (! $i) {
                    $id = $this->candidateId($p);
                    $this->postJson("/api/projects/{$p->id}/structure-map/candidates/{$id}/adopt", ['description' => '開始'])->assertCreated();
                    $original = $import->id;

                    continue;
                }
                $k = Kari::sole();
                $this->getJson("/api/karis/{$k->id}")->assertOk()->assertJsonPath('data.impact_guide.origin_value', (string) $v);
                self::assertSame($i === 2 ? 'matched' : 'changed_matched', $k->reconcile_status);
                self::assertSame([$id, $original, str_repeat('1', 40)], [$k->source_candidate_id, $k->source_import_id, $k->source_commit_sha]);
            }
            $current = $this->candidateId($p);
            Kari::sole()->update(['reconcile_commit_sha' => str_repeat('f', 40)]);
            $this->postJson("/api/projects/{$p->id}/structure-map/candidates/{$current}/adopt", ['description' => '証跡不一致'])->assertUnprocessable();
            self::assertSame(1, Kari::count());
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public static function races(): array
    {
        return ['same' => [true], 'different' => [false]];
    }

    #[DataProvider('races')]
    public function test_parallel_adoption(bool $same): void
    {
        if (DB::getDriverName() !== 'mysql') {
            self::markTestSkipped('MySQL row locks');
        }
        $p = $this->setupProject();
        $this->runFixtureImport($p, User::sole(), base_path('samples/reservation-app/unmarked'), str_repeat('a', 40));
        $ids = [$this->candidateId($p), $this->candidateId($p, $same)];
        $worker = self::workerCode();
        $workers = [];
        DB::beginTransaction();
        try {
            Project::query()->lockForUpdate()->findOrFail($p->id);
            foreach ($ids as $id) {
                $proc = new Process([PHP_BINARY, '-r', $worker, (string) $p->id, (string) $id], base_path(), ['APP_ENV' => 'testing', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => DB::getDatabaseName()]);
                $proc->start();
                $workers[] = $proc;
            }
            $until = microtime(true) + 6;
            do {
                usleep(20000);
                $n = DB::selectOne('SELECT COUNT(DISTINCT REQUESTING_THREAD_ID) AS n FROM performance_schema.data_lock_waits WHERE BLOCKING_THREAD_ID=PS_CURRENT_THREAD_ID()')->n;
            } while ($n < 2 && microtime(true) < $until);
        } finally {
            DB::rollBack();
            foreach ($workers as $proc) {
                $proc->wait();
            }
        }
        $s = array_map(fn (Process $proc) => trim($proc->getOutput().$proc->getErrorOutput()), $workers);
        sort($s);
        self::assertSame(2, (int) $n, implode(',', $s));
        self::assertSame($same ? ['200', '201'] : ['201', '201'], $s);
        self::assertSame($same ? ['C-001'] : ['C-001', 'C-002'], Kari::orderBy('code')->pluck('code')->all());
        foreach (Kari::all() as $k) {
            self::assertSame(1, $k->statusHistories()->count());
            $loc = $k->locations()->sole();
            self::assertSame(1, DB::table('graph_kari_links')->where('kari_location_id', $loc->id)->count());
            self::assertSame($k->code, DB::table('graph_review_candidates')->where('id', $k->source_candidate_id)->value('overlaps_kari_code'));
        }
    }

    private static function workerCode(): string
    {
        return <<<'PHP'
require 'vendor/autoload.php';
$app=require 'bootstrap/app.php';
$kernel=$app->make(Illuminate\Contracts\Http\Kernel::class);
$request=Illuminate\Http\Request::create("/api/projects/$argv[1]/structure-map/candidates/$argv[2]/adopt",'POST',['description'=>'race'],[],[],['HTTP_ACCEPT'=>'application/json']);
$app->instance('request',$request);
$kernel->bootstrap();
if (isset($argv[3])) {
    $db = Illuminate\Support\Facades\DB::connection();
    $db->beforeExecuting(static function ($sql) {
        if (str_contains($sql, 'from `imports`') && str_contains($sql, 'for update')) {
            echo "ready\n";
            fgets(STDIN);
        }
    });
    $db->listen(static function ($event) {
        if (str_contains($event->sql, 'from `imports`') && str_contains($event->sql, 'for update')) {
            echo "locked\n";
            fgets(STDIN);
        }
    });
    if ($argv[3] === 'publish') {
        echo (new App\MosaicCode\Graph\SampleGraphWriter)->run((int)$argv[4], base_path(), 'samples/reservation-app/unmarked')->status;
        exit;
    }
}
auth()->setUser(App\Models\User::sole());
echo $kernel->handle($request)->getStatusCode();
PHP;
    }

    public static function publicationOrders(): array
    {
        return ['adopt first' => ['adopt', 'publish'], 'publish first' => ['publish', 'adopt']];
    }

    #[DataProvider('publicationOrders')]
    public function test_adoption_against_publication(string $first, string $second): void
    {
        if (DB::getDriverName() !== 'mysql') {
            self::markTestSkipped('MySQL publication locks');
        }
        $project = $this->setupProject();
        $import = $this->runFixtureImport($project, User::sole(), base_path('samples/reservation-app/unmarked'), str_repeat('a', 40));
        $candidate = $this->candidateId($project);
        $old = GraphRun::latestPublished($import->id);
        self::assertNotNull($old);
        $inputs = $workers = [];
        try {
            // 公開側の processing 行も先に作り、両者を imports FOR UPDATE の直前で止める。
            foreach ([$first, $second] as $role) {
                $inputs[$role] = new InputStream;
                $proc = new Process([PHP_BINARY, '-r', self::workerCode(), (string) $project->id, (string) $candidate, $role, (string) $import->id], base_path(), ['APP_ENV' => 'testing', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'DB_CONNECTION' => 'mysql', 'DB_DATABASE' => DB::getDatabaseName()], $inputs[$role], 15);
                $workers[$role] = $proc;
                $proc->start();
                self::assertTrue($proc->waitUntil(fn ($type, $data) => str_contains($data, 'ready')), $proc->getErrorOutput());
            }
            $inputs[$first]->write("go\n");
            self::assertTrue($workers[$first]->waitUntil(fn ($type, $data) => str_contains($data, 'locked')));
            $inputs[$second]->write("go\n");
            $until = microtime(true) + 5;
            do {
                $workers[$second]->isRunning();
                usleep(20000);
                $wait = DB::selectOne("SELECT COUNT(*) AS n FROM performance_schema.data_lock_waits w JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID=w.REQUESTING_ENGINE_LOCK_ID WHERE l.OBJECT_SCHEMA=DATABASE() AND l.OBJECT_NAME='imports' AND l.LOCK_TYPE='RECORD'")->n;
            } while (! $wait && microtime(true) < $until);
            self::assertGreaterThan(0, (int) $wait);
            foreach ([$first, $second] as $role) {
                $inputs[$role]->write("finish\n");
                $inputs[$role]->close();
                self::assertSame(0, $workers[$role]->wait(), $workers[$role]->getErrorOutput());
            }
            $adopted = $first === 'adopt';
            self::assertSame("ready\nlocked\nsucceeded", $workers['publish']->getOutput());
            self::assertSame("ready\nlocked\n".($adopted ? '201' : '409'), $workers['adopt']->getOutput());
            self::assertGreaterThan($old->id, GraphRun::latestPublished($import->id)?->id);
            $this->postJson("/api/projects/{$project->id}/structure-map/candidates/{$candidate}/adopt", ['description' => '旧版'])->assertConflict()->assertJsonPath('reason', 'version_mismatch');
            foreach (['karis', 'kari_locations', 'kari_status_histories', 'graph_kari_links'] as $table) {
                $this->assertDatabaseCount($table, $adopted ? 1 : 0);
            }
            self::assertSame($adopted ? 'C-001' : null, DB::table('graph_review_candidates')->where('id', $candidate)->value('overlaps_kari_code'));
            if ($adopted) {
                self::assertSame($candidate, Kari::sole()->source_candidate_id);
                self::assertSame($old->id, DB::table('graph_kari_links')->sole()->graph_run_id);
            }
        } finally {
            foreach ($workers as $proc) {
                $proc->stop(0);
            }
        }
    }
}
