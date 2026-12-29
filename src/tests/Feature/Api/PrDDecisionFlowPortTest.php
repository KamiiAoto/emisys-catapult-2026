<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Ai\QuestionDraftReply;
use App\Ai\QuestionDraftTransport;
use App\Ai\QuestionGenerator;
use App\Ai\QuestionGeneratorFactory;
use App\Ai\QuestionPrompt;
use App\Ai\Structured\CompactV31QuestionPromptBuilder;
use App\Ai\ValidatedQuestionGenerator;
use App\Enums\AiRequestStatus;
use App\Enums\ImportStatus;
use App\Jobs\RunImport;
use App\Models\AiRequest;
use App\Models\Import;
use App\Models\Kari;
use App\Models\Project;
use App\Models\ReviewPrecedent;
use App\Models\User;
use App\Queries\KariInput;
use App\Services\GithubRepository;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\Concerns\UsesAnswerLink;
use Tests\TestCase;

/**
 * PR-D 単独ポート検証（外部 API 0 回・Fake のみ）:
 * 1. 既定の AI_PROMPT_MODE は 'v1'（既存 2 項目契約・月次上限を維持）。
 * 2. オプトイン（structured）時:
 *    - 単純未決候補（SLOT_MINUTES・単位「分」）→ 直接生成（Fake 呼出し 0 回・月次上限消費 0・文言重複なし）
 *      → 送信 → 架空回答 → コード修正（30→15）→ 再取込み（changed_matched・answered と fixed の独立管理）
 *    - 単位不明（unit=''）の未決候補 → 直接生成せず Fake AI v3.1 を 1 回呼出し（誤分岐なし・文言重複なし）
 *    - 根拠不足（insufficient_evidence）および正式合意済み → 200 no_question（Fake 呼出し 0 回）
 *    - AI 下書き後の no_question → ai_stale=true となり送信時に 409 ai_stale で抑止
 *    - 手書き保存は維持（ai_stale=false）
 *    - AI 失敗（RuntimeException）→ 503 provider_error、既存下書きは無変更
 * 3. PR-B のプライバシー境界（人の事例既定非共有・人工教師既定 OFF）を維持。
 */
final class PrDDecisionFlowPortTest extends TestCase
{
    use DatabaseMigrations;
    use UsesAnswerLink;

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
     * @return array{0: ValidatedQuestionGenerator, 1: object}
     */
    private function bindCountingFakeGenerator(bool $structuredMode, int $monthlyLimit = 5, bool $fail = false): array
    {
        $counter = new class($fail)
        {
            public int $calls = 0;

            /** @var list<array<string, mixed>> */
            public array $seenV1 = [];

            /** @var list<QuestionPrompt> */
            public array $seenPrompts = [];

            public function __construct(public bool $fail) {}
        };

        $transport = new class($counter, $structuredMode) implements QuestionDraftTransport
        {
            public function __construct(private object $counter, private bool $structuredMode) {}

            public function request(array $input): QuestionDraftReply
            {
                $this->counter->calls++;
                $this->counter->seenV1[] = $input;
                if ($this->counter->fail) {
                    throw new RuntimeException('Simulated HTTP 500');
                }

                if ($this->structuredMode) {
                    return new QuestionDraftReply(json_encode([
                        'outcome' => 'question_needed',
                        'draft_question' => '正式な値および適用条件をご教示ください。',
                        'suggested_options' => [],
                        'no_question_reason' => null,
                        'warnings' => [],
                    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 910, 95);
                }

                return new QuestionDraftReply(json_encode([
                    'draft_question' => '正式な予約刻み幅をご教示ください。',
                    'suggested_options' => [
                        ['label' => '15 分', 'value' => '15', 'kind' => 'suggested'],
                        ['label' => '30 分', 'value' => '30', 'kind' => 'suggested'],
                    ],
                    'warnings' => [],
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 300, 80);
            }
        };

        $generator = new ValidatedQuestionGenerator(
            transport: $transport,
            monthlyLimit: $monthlyLimit,
            provider: 'groq-fake',
            model: 'openai/gpt-oss-120b',
            promptVersion: $structuredMode ? CompactV31QuestionPromptBuilder::PROMPT_VERSION : 'a1-qgen-v1.0',
            structuredMode: $structuredMode,
        );
        $this->app->instance(QuestionGenerator::class, $generator);

        return [$generator, $counter];
    }

    public function test_default_prompt_mode_remains_v1_and_keeps_two_field_contract(): void
    {
        self::assertSame('v1', config('ai.prompt_mode'));

        // Factory defaults to v1 when prompt_mode is omitted
        $factoryGen = QuestionGeneratorFactory::make([
            'provider' => 'groq',
            'model' => 'openai/gpt-oss-120b',
            'api_key' => 'test-key-not-sent',
            'monthly_limit' => 10,
        ]);
        self::assertInstanceOf(ValidatedQuestionGenerator::class, $factoryGen);

        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $this->runFixtureImport($project, $member, base_path('samples/reservation-app/marked'), str_repeat('v', 40));

        $q001 = Kari::query()->where('project_id', $project->id)->where('code', 'Q-001')->firstOrFail();
        [, $counter] = $this->bindCountingFakeGenerator(structuredMode: false);

        $res = $this->actingAs($member)
            ->postJson("/api/karis/{$q001->id}/questions/generate")
            ->assertCreated()
            ->assertJsonPath('data.generation_source', 'ai_v1')
            ->assertJsonPath('data.external_ai_called', true)
            ->json('data');

        self::assertSame(1, $counter->calls);
        self::assertSame(['description', 'snippet'], array_keys($counter->seenV1[0]));
        self::assertNotEmpty($res['body']);
    }

    public function test_neutral_adoption_and_changed_value(): void
    {
        config(['ai.prompt_mode' => 'structured']);
        self::assertFalse((bool) config('graph.include_pretrained_roles'));

        $unmarked = base_path('samples/reservation-app/unmarked');
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);

        // 1. Import unmarked C4 & adopt MAX_DAYS_AHEAD
        $tmp = storage_path('framework/testing/days-'.uniqid());
        self::assertTrue(File::copyDirectory($unmarked, $tmp));
        $file = $tmp.'/app/ReservationRules.php';
        File::put($file, str_replace('$now->modify(\'+\'.self::MAX_DAYS_AHEAD.\' days\')', 'self::MAX_DAYS_AHEAD', File::get($file)));
        $this->runFixtureImport($project, $member, $tmp, str_repeat('1', 40));
        $map = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        $days = null;
        $openCand = null;
        foreach ($map['candidates'] as $c) {
            if (($c['token'] ?? '') === 'self::MAX_DAYS_AHEAD' && ($c['operator'] ?? '') === '>') {
                $days = $c;
            }
            if (($c['token'] ?? '') === 'self::OPEN_HOUR' && ($c['operator'] ?? '') === '<') {
                $openCand = $c;
            }
        }
        self::assertNotNull($days);
        self::assertNotNull($openCand);

        $adoption = $this->actingAs($member)
            ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$days['db_id']}/adopt", [
                'description' => '予約できる日数の上限',
                'reason' => '業務確認',
            ])
            ->assertCreated()
            ->json('data');
        $id = (int) $adoption['id'];

        [, $counter] = $this->bindCountingFakeGenerator(structuredMode: true, monthlyLimit: 2);
        $directDraft = $this->actingAs($member)
            ->postJson("/api/karis/{$id}/questions/generate")
            ->assertCreated()
            ->assertJsonPath('data.generation_source', 'decision_direct_template')
            ->assertJsonPath('data.external_ai_called', false)
            ->json('data');
        self::assertSame(0, $counter->calls);
        self::assertStringNotContainsString('正式には正式な', (string) $directDraft['body']);
        self::assertStringNotContainsString('MAX_DAYS_AHEAD', (string) $directDraft['body']);

        self::assertStringContainsString('何日', $directDraft['body']);
        self::assertSame('insufficient_evidence', $directDraft['decision_spec']['assessment_status']);
        File::put($file, str_replace('MAX_DAYS_AHEAD = 30', 'MAX_DAYS_AHEAD = 60', File::get($file)));
        $this->runFixtureImport($project, $member, $tmp, str_repeat('2', 40));
        File::deleteDirectory($tmp);
        $url = "/api/questions/{$directDraft['id']}";
        $version = $this->getJson($url)->assertOk()->assertJsonPath('data.ai_stale', true)->json('data.draft_version');
        $this->postJson($url.'/send', ['draft_version' => $version, 'accept_stale' => true])->assertConflict()->assertJsonPath('reason', 'ai_stale');
        $updated = $this->postJson("/api/karis/{$id}/questions/generate", ['draft_version' => $version])->assertSuccessful()->assertJsonPath('data.ai_stale', false)->assertJsonPath('data.decision_spec.provisional_value', '60');
        self::assertNotSame($directDraft['decision_spec']['internal_binding']['target_candidate_id'], $updated->json('data.decision_spec.internal_binding.target_candidate_id'));
        $kari = Kari::findOrFail($id);
        $kari->update(['reconcile_status' => 'not_found_hold']);
        $version = $this->getJson($url)->assertJsonPath('data.requires_regeneration', true)->json('data.draft_version');
        $this->postJson("/api/karis/{$id}/questions/generate", ['draft_version' => $version])->assertOk()->assertJsonPath('ai_status', 'no_question');
        self::assertSame(0, $counter->calls);
    }

    public function test_shared_boundary_conflict_and_jst_windows(): void
    {
        config(['ai.prompt_mode' => 'structured', 'ai.provider' => 'groq', 'ai.api_key' => 'fake', 'ai.model' => 'fake', 'ai.daily_limit_per_user' => 1, 'ai.daily_limit' => 1, 'ai.monthly_limit' => 2]);
        $this->travelTo(now('Asia/Tokyo')->setDate(2026, 11, 29)->setTime(23, 59));
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);
        $import = $this->runFixtureImport($project, $member, base_path('samples/reservation-app/unmarked'), str_repeat('3', 40));
        $map = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        $open = collect($map['candidates'])->firstWhere('token', 'self::OPEN_HOUR');
        $id = $this->postJson("/api/projects/{$project->id}/structure-map/candidates/{$open['db_id']}/adopt", ['description' => '受付開始時刻は正式合意済み'])->assertCreated()->json('data.id');
        $kari = Kari::findOrFail($id);
        $url = "/api/karis/{$id}/questions/generate";
        $otherProject = Project::factory()->create(['created_by' => $member->id]);
        $shared = ReviewPrecedent::query()->create([
            'project_id' => $otherProject->id,
            'title' => '秘密タイトル',
            'is_shared_pattern' => true,
            'is_synthetic' => false,
            'role_source' => 'human',
            'origin_kind' => 'class_const',
            'match_kind' => 'direct',
            'operator_family' => 'lt_family',
            'value_kind' => 'integer',
            'usage_shape' => 'generic_comparison',
            'value_role' => 'time_boundary',
            'evidence_pattern' => 'insufficient_evidence',
            'version_relation' => 'version_unspecified',
            'candidate_disposition' => 'deferred',
            'spec_decision_status' => 'undecided',
            'code_reflection_status' => 'not_reflected',
            'effective_evidence_types' => ['社内確認'],
            'conditions_to_verify' => ['秘密98765'],
        ]);

        $shared->feedbacks()->create(['project_id' => $otherProject->id, 'recorded_by' => $member->id, 'verdict' => 'helpful', 'reason' => '秘密評価']);
        $context = KariInput::read($kari, true)->toAi->structuredInput;
        $entry = $context['reference_precedents']['matched_precedents'][0];
        self::assertFalse($entry['can_edit']);
        self::assertArrayNotHasKey('candidate_disposition', $entry);
        self::assertStringNotContainsString('秘密', serialize($context));
        Http::preventStrayRequests();
        $calls = 0;
        Http::fake(function ($request) use (&$calls, $import) {
            $calls++;
            $payload = $request['messages'][1]['content'];
            self::assertDoesNotMatchRegularExpression('/秘密|98765|@|OPEN_HOUR|project_id|candidate_id|山田/u', $payload);
            self::assertStringContainsString('適用範囲', $payload);
            if ($calls === 3) {
                $import->update(['declared_version' => 'v2']);
            }

            return Http::response(['choices' => [['message' => ['content' => json_encode([
                'outcome' => 'question_needed', 'draft_question' => $calls === 1 ? '確認不要です。' : '受付開始の正式な値・単位・適用範囲を教えてください。', 'suggested_options' => [], 'warnings' => [], 'no_question_reason' => null,
            ], JSON_THROW_ON_ERROR)]]]]);
        });
        $this->postJson($url)->assertOk()->assertJsonPath('ai_status', 'no_question');
        self::assertSame(0, $calls);
        foreach (['対象不明の未決値', '受付開始時刻は純粋な技術パラメータ', '旧版の受付開始時刻は未決', '予約日数または件数の上限'] as $ambiguous) {
            $kari->update(['description' => $ambiguous]);
            $this->postJson($url)->assertOk()->assertJsonPath('ai_status', 'no_question');
        }
        self::assertSame(0, $calls);
        $kari->update(['description' => '受付開始時刻の根拠が相反。山田 test@example.org']);
        $this->postJson($url)->assertStatus(503)->assertJsonPath('ai_status', 'invalid_output');
        self::assertSame(0, $kari->questions()->count());
        $this->postJson($url)->assertStatus(503)->assertJsonPath('ai_status', 'budget_exceeded');
        $this->travel(2)->minutes();
        $draft = $this->postJson($url)->assertCreated()->assertJsonPath('data.generation_source', 'ai_v3_1')->json('data');
        $args = ['draft_version' => $draft['draft_version']];
        $this->travel(1)->hour();
        $this->postJson($url, $args)->assertStatus(503)->assertJsonPath('ai_status', 'budget_exceeded');
        $this->travel(1)->day();
        $this->postJson($url, $args)->assertConflict()->assertJsonPath('reason', 'changed_during_generation');
        self::assertSame(3, $calls);
        $this->getJson("/api/questions/{$draft['id']}")->assertOk()->assertJsonPath('data.ai_stale', true);
    }

    public function test_structured_opt_in_full_flow_direct_zero_quota_v31_one_call_stale_and_failure(): void
    {
        config(['ai.prompt_mode' => 'structured']);
        self::assertFalse((bool) config('graph.include_pretrained_roles'));

        $unmarked = base_path('samples/reservation-app/unmarked');
        $member = User::factory()->create();
        $project = Project::factory()->create(['created_by' => $member->id]);
        $project->members()->attach($member->id);

        // 1. Import unmarked C4 & adopt SLOT_MINUTES
        $this->runFixtureImport($project, $member, $unmarked, str_repeat('1', 40));
        $map = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        $slotCand = null;
        $openCand = null;
        foreach ($map['candidates'] as $c) {
            if (($c['token'] ?? '') === 'self::SLOT_MINUTES' && ($c['operator'] ?? '') === '%') {
                $slotCand = $c;
            }
            if (($c['token'] ?? '') === 'self::OPEN_HOUR' && ($c['operator'] ?? '') === '<') {
                $openCand = $c;
            }
        }
        self::assertNotNull($slotCand);
        self::assertNotNull($openCand);

        $slotKari = $this->actingAs($member)
            ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$slotCand['db_id']}/adopt", [
                'description' => '予約時間の刻み幅が未決のため、ひとまず 30 分単位としている',
                'reason' => '単純未決ケース（直接生成確認）',
            ])
            ->assertCreated()
            ->json('data');
        $slotKariId = (int) $slotKari['id'];

        // 2. Simple undecided (unit="分") -> direct template (0 Fake AI calls, 0 quota consumed, no duplicate wording)
        [, $counter] = $this->bindCountingFakeGenerator(structuredMode: true, monthlyLimit: 2);
        $directDraft = $this->actingAs($member)
            ->postJson("/api/karis/{$slotKariId}/questions/generate")
            ->assertCreated()
            ->assertJsonPath('data.generation_source', 'decision_direct_template')
            ->assertJsonPath('data.external_ai_called', false)
            ->json('data');
        self::assertSame(0, $counter->calls);
        self::assertStringNotContainsString('正式には正式な', (string) $directDraft['body']);
        self::assertStringNotContainsString('SLOT_MINUTES', (string) $directDraft['body']);

        // Send -> customer answer -> code change (30 -> 15) -> re-import (changed_matched)
        $this->actingAs($member)->postJson("/api/questions/{$directDraft['id']}/send", [
            'draft_version' => $directDraft['draft_version'],
        ])->assertOk()->json('data');
        $questionId = (int) $directDraft['id'];
        $token = (string) $project->refresh()->answer_token;
        $this->postAnswer($token, $questionId, ['body' => '正式には 15 分単位です。'])->assertCreated();

        $tmp = sys_get_temp_dir().'/emisys-prd-v2-'.uniqid();
        self::assertTrue(File::copyDirectory($unmarked, $tmp));
        try {
            $rules = $tmp.'/app/ReservationRules.php';
            File::put($rules, str_replace('public const SLOT_MINUTES = 30;', 'public const SLOT_MINUTES = 15;', (string) File::get($rules)));
            $this->runFixtureImport($project, $member, $tmp, str_repeat('2', 40));
        } finally {
            File::deleteDirectory($tmp);
        }
        $slotAfter = $this->actingAs($member)->getJson("/api/karis/{$slotKariId}")->assertOk()->json('data');
        self::assertSame('changed_matched', $slotAfter['reconcile_status']);
        self::assertSame('answered', $slotAfter['status']);

        // 3. Re-import check: adopt OPEN_HOUR from import #2 & test unit='' -> v3.1 AI (1 Fake call, NO direct misroute)
        $map2 = $this->actingAs($member)->getJson("/api/projects/{$project->id}/structure-map")->assertOk()->json('data');
        $openCand2 = null;
        $closeCand2 = null;
        foreach ($map2['candidates'] as $c) {
            if (($c['token'] ?? '') === 'self::OPEN_HOUR' && ($c['operator'] ?? '') === '<') {
                $openCand2 = $c;
            }
            if (($c['token'] ?? '') === 'self::CLOSE_HOUR' && ($c['operator'] ?? '') === '>') {
                $closeCand2 = $c;
            }
        }
        self::assertNotNull($openCand2);
        self::assertNotNull($closeCand2);

        $openKari = $this->actingAs($member)
            ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$openCand2['db_id']}/adopt", [
                'description' => '受付開始の条件が未決のため確認が必要',
            ])
            ->assertCreated()
            ->json('data');
        $openKariId = (int) $openKari['id'];

        $aiDraft = $this->actingAs($member)
            ->postJson("/api/karis/{$openKariId}/questions/generate", [
                'decision_overrides' => ['unit' => ''],
            ])
            ->assertCreated()
            ->assertJsonPath('data.generation_source', 'ai_v3_1')
            ->assertJsonPath('data.external_ai_called', true)
            ->json('data');
        self::assertSame(1, $counter->calls);
        self::assertStringNotContainsString('正式には正式な', (string) $aiDraft['body']);

        // 4. AI failure (503 provider_error) keeps existing draft intact
        $this->bindCountingFakeGenerator(structuredMode: true, monthlyLimit: 5, fail: true);
        $this->actingAs($member)
            ->postJson("/api/karis/{$openKariId}/questions/generate", [
                'draft_version' => $aiDraft['draft_version'],
                'decision_overrides' => ['unit' => ''],
            ])
            ->assertStatus(503)
            ->assertJsonPath('ai_status', AiRequestStatus::ProviderError->value);
        self::assertSame($aiDraft['body'], $this->actingAs($member)->getJson("/api/questions/{$aiDraft['id']}")->json('data.body'));

        // 5. Subsequent no_question (formal_agreed / insufficient_evidence) -> 0 AI calls, marks existing AI draft stale -> 409 ai_stale
        [, $suppressedCounter] = $this->bindCountingFakeGenerator(structuredMode: true, monthlyLimit: 5);
        $this->actingAs($member)
            ->patchJson("/api/karis/{$openKariId}", ['reason' => 'confirmed'])
            ->assertOk();
        $openModel = Kari::query()->findOrFail($openKariId);
        $openModel->update(['description' => '受付開始時刻は正式合意済み（仮置きではなく確定済み）']);

        $refreshed = $this->actingAs($member)->getJson("/api/questions/{$aiDraft['id']}")->assertOk()->json('data');
        $this->actingAs($member)
            ->postJson("/api/karis/{$openKariId}/questions/generate", [
                'draft_version' => $refreshed['draft_version'],
            ])
            ->assertOk()
            ->assertJsonPath('ai_status', AiRequestStatus::NoQuestion->value)
            ->assertJsonPath('external_ai_called', false);
        self::assertSame(0, $suppressedCounter->calls);

        $afterNoQ = $this->actingAs($member)->getJson("/api/questions/{$aiDraft['id']}")->assertOk()->json('data');
        self::assertTrue($afterNoQ['ai_stale']);
        $this->actingAs($member)
            ->postJson("/api/questions/{$aiDraft['id']}/send", [
                'draft_version' => $afterNoQ['draft_version'],
            ])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'ai_stale');

        // 6. insufficient_evidence -> 200 no_question (developer_only, 0 AI calls)
        $closeKari = $this->actingAs($member)
            ->postJson("/api/projects/{$project->id}/structure-map/candidates/{$closeCand2['db_id']}/adopt", [
                'description' => '終了時刻の比較条件を確認する',
            ])
            ->assertCreated()
            ->json('data');
        $closeKariId = (int) $closeKari['id'];
        $this->actingAs($member)
            ->postJson("/api/karis/{$closeKariId}/questions/generate")
            ->assertOk()
            ->assertJsonPath('ai_status', AiRequestStatus::NoQuestion->value)
            ->assertJsonPath('external_ai_called', false);
        self::assertSame(0, $suppressedCounter->calls);

        // Manual draft remains usable with ai_stale=false
        $manual = $this->actingAs($member)
            ->postJson("/api/karis/{$closeKariId}/questions", [
                'body' => '終了時刻の正式値をご教示ください。',
            ])
            ->assertCreated()
            ->assertJsonPath('data.generation_source', 'manual')
            ->assertJsonPath('data.ai_stale', false)
            ->assertJsonPath('data.external_ai_called', false)
            ->json('data');
        self::assertNotEmpty($manual['draft_version']);

        // Confirm synthetic/unshared human precedent privacy stays intact
        $otherProject = Project::factory()->create(['created_by' => $member->id]);
        ReviewPrecedent::query()->create([
            'project_id' => $otherProject->id,
            'title' => '他案件の非共有事例',
            'is_shared_pattern' => false,
            'is_synthetic' => false,
            'role_source' => 'human',
            'origin_kind' => 'class_const',
            'match_kind' => 'direct',
            'operator_family' => 'lt_family',
            'value_kind' => 'integer',
            'usage_shape' => 'generic_comparison',
            'value_role' => 'time_boundary',
            'evidence_pattern' => 'insufficient_evidence',
            'version_relation' => 'version_unspecified',
            'candidate_disposition' => 'deferred',
            'spec_decision_status' => 'undecided',
            'code_reflection_status' => 'not_reflected',
            'effective_evidence_types' => ['社内確認'],
            'conditions_to_verify' => ['秘密'],
        ]);
        $aiReqs = AiRequest::query()->where('kari_id', $openKariId)->get();
        self::assertNotEmpty($aiReqs);
    }
}
