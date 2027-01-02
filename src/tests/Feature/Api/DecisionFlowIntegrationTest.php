<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Ai\QuestionDraftReply;
use App\Ai\QuestionDraftTransport;
use App\Ai\QuestionGenerator;
use App\Ai\Structured\CompactV31QuestionPromptBuilder;
use App\Ai\Structured\DecisionQuestionComposer;
use App\Ai\Structured\StructuredQuestionPromptBuilder;
use App\Ai\ValidatedQuestionGenerator;
use App\Enums\ImportStatus;
use App\Enums\KariStatus;
use App\Models\GraphRun;
use App\Models\Import;
use App\Models\ImportEvidenceDocument;
use App\Models\Kari;
use App\Models\KariLocation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

final class DecisionFlowIntegrationTest extends TestCase
{
    use DatabaseMigrations;

    private function bindFakeGenerator(callable $replyFn, int $monthlyLimit = 10, int &$callCount = 0): void
    {
        $transport = new class($replyFn, $callCount) implements QuestionDraftTransport
        {
            /** @var callable */
            private $replyFn;

            public function __construct(callable $replyFn, private int &$callCount)
            {
                $this->replyFn = $replyFn;
            }

            public function request(array $input): QuestionDraftReply
            {
                $this->callCount++;

                return ($this->replyFn)($input);
            }
        };

        $generator = new ValidatedQuestionGenerator(
            transport: $transport,
            monthlyLimit: $monthlyLimit,
            provider: 'groq-fake',
            model: 'openai/gpt-oss-120b',
            promptVersion: StructuredQuestionPromptBuilder::PROMPT_VERSION,
            structuredMode: true,
        );
        $this->app->instance(QuestionGenerator::class, $generator);
    }

    private function makeKariWithEvidence(
        Project $project,
        Import $import,
        string $code,
        string $filePath,
        int $line,
        string $snippet,
        string $description,
        ?string $docTitle = null,
        ?string $docContent = null,
        string $sourceType = Kari::SOURCE_CANDIDATE_ADOPTED,
    ): Kari {
        $kari = Kari::factory()->create([
            'project_id' => $project->id,
            'code' => $code,
            'description' => $description,
            'status' => KariStatus::Unasked,
            'first_import_id' => $import->id,
            'source_type' => $sourceType,
        ]);
        KariLocation::query()->create([
            'import_id' => $import->id,
            'kari_id' => $kari->id,
            'file_path' => $filePath,
            'line' => $line,
            'snippet' => $snippet,
            'snippet_hash' => hash('sha256', $snippet),
            'description' => $description,
            'marker_present' => $sourceType === Kari::SOURCE_MARKER,
        ]);
        if ($sourceType === Kari::SOURCE_CANDIDATE_ADOPTED) {
            $run = GraphRun::latestPublished($import->id) ?? GraphRun::factory()->create([
                'import_id' => $import->id, 'status' => 'succeeded', 'coverage_status' => 'partial', 'coverage_detail' => ['fixture' => true],
            ]);
            preg_match('/self::(\\w+)|\\$(yenPerHour|nightRate)/', $snippet, $match);
            $candidate = $run->reviewCandidates()->forceCreate([
                'file_path' => $filePath, 'file_path_sha256' => hash('sha256', $filePath),
                'start_line' => $line, 'end_line' => $line, 'start_offset' => $line * 100, 'end_offset' => $line * 100 + strlen($snippet),
                'constant_name' => $match[1] ?: $match[2], 'operator' => match ($code) {
                    'C-001' => '%','C-002' => '>=','C-005' => '>','C-006' => '<',default => '*'
                },
                'side' => 'right', 'snippet' => $snippet, 'content_sha256' => hash('sha256', $snippet),
                'g7_verified' => true, 'g7_outcome' => 'candidate', 'overlaps_kari_code' => $code, 'overlap_reason' => 'adopted_as_kari',
            ]);
            $kari->update(['source_import_id' => $import->id, 'source_candidate_id' => $candidate->id, 'source_commit_sha' => $import->commit_sha]);
        }
        if ($docTitle !== null && $docContent !== null) {
            $docPath = "docs/issues/{$code}.md";
            ImportEvidenceDocument::query()->create([
                'import_id' => $import->id,
                'path' => $docPath,
                'path_sha256' => hash('sha256', $docPath),
                'doc_kind' => 'issue',
                'title' => $docTitle,
                'content' => $docContent,
                'content_sha256' => hash('sha256', $docContent),
                'declared_version' => 'v1',
                'declared_scope' => 'hall-booking',
            ]);
        }

        return $kari;
    }

    public function test_direct_template_vs_fake_ai_v31_budget_stale_and_suppression_flow(): void
    {
        Cache::flush();
        config(['ai.prompt_mode' => 'structured']);

        $user = User::factory()->create();
        $project = Project::factory()->create();
        $project->members()->attach($user->id);
        $import = Import::factory()->create([
            'project_id' => $project->id,
            'status' => ImportStatus::Succeeded,
            'commit_sha' => str_repeat('a', 40),
            'declared_version' => 'v1',
            'declared_scope' => 'hall-booking',
        ]);

        // 1. Simple SLOT_MINUTES -> direct_template (0 API calls, 0 budget)
        $slotKari = $this->makeKariWithEvidence(
            $project, $import, 'C-001',
            'app/ReservationRules.php', 24,
            'if ($reservation->minutes() % self::SLOT_MINUTES !== 0) {',
            '予約刻み幅が未決のため暫定で 30 分刻みにしている。',
            'Issue #101: 予約刻み幅（`SLOT_MINUTES`）が未決のため仮置き',
            '予約枠の正式な刻み幅（何分単位か）が未決のため、暫定で 30 分刻みにしている。',
        );

        // 2. Simple MAX_ACTIVE -> direct_template (0 API calls, 0 budget)
        $maxKari = $this->makeKariWithEvidence(
            $project, $import, 'C-002',
            'app/ReservationRules.php', 38,
            'if ($activeCount >= self::MAX_ACTIVE_PER_CUSTOMER) {',
            '1人が同時に保持できる予約件数の上限が未決のため、暫定で 3 件にしている。',
            'Issue #103: 同時予約件数上限（`MAX_ACTIVE_PER_CUSTOMER`）が未決',
            '1人が同時に保持できる予約件数の上限が未決のため、暫定で 3 件にしている。',
        );

        // 3. Complex HOURLY_PRICE (部屋別) -> use_ai (v3.1, consumes 1 monthly budget)
        $priceKari = $this->makeKariWithEvidence(
            $project, $import, 'C-003',
            'app/PriceCalculator.php', 13,
            'return (int) ceil($reservation->minutes() / 60 * $yenPerHour);',
            '部屋別の料金表が未受領のため、1時間あたり単価を仮で 1,000 円にしている。',
            'Issue #102: 1時間あたり料金単価（`PriceCalculator` / `$yenPerHour`）が未決',
            '部屋別の料金表が未受領のため、仮置きで 1,000 円としている。',
        );

        // 4. Another complex case to verify monthly budget = 1 blocks 2nd AI call
        $priceKari2 = $this->makeKariWithEvidence(
            $project, $import, 'C-004',
            'app/PriceCalculator.php', 25,
            'return (int) ceil($reservation->minutes() / 60 * $nightRate);',
            '部屋別の夜間料金表が未受領のため、1時間あたり単価を仮で 1,500 円にしている。',
            'Issue #104: 夜間料金単価が未決',
            '部屋別の夜間料金表が未受領のため、仮置きで 1,500 円としている。',
        );

        // 5. Suppressed formal_agreed & insufficient_evidence controls
        $agreedKari = $this->makeKariWithEvidence(
            $project, $import, 'C-005',
            'app/ReservationRules.php', 34,
            'if ($days > self::MAX_DAYS_AHEAD) {',
            '顧客合意済みで正式に 30 日先までに確定している。',
        );
        $insufficientKari = $this->makeKariWithEvidence(
            $project, $import, 'C-006',
            'app/ReservationRules.php', 29,
            'if ($hour < self::OPEN_HOUR) {',
            '開始時刻の境界チェック。',
        );

        // 6. Legacy marked KARI Q-001 (no evidence docs)
        $legacyQ001 = $this->makeKariWithEvidence(
            $project, $import, 'Q-001',
            'app/ReservationRules.php', 13,
            'public const SLOT_MINUTES = 30;',
            '予約できる時間の単位が分からないので、ひとまず 30 分刻みにしている',
            sourceType: Kari::SOURCE_MARKER,
        );

        $calls = 0;
        $this->bindFakeGenerator(function (): QuestionDraftReply {
            return new QuestionDraftReply(
                content: json_encode([
                    'outcome' => 'question_needed',
                    'draft_question' => '部屋ごとの1時間あたりの料金（円）をご教示ください。',
                    'suggested_options' => [],
                    'no_question_reason' => null,
                    'warnings' => [],
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                inputTokens: 930,
                outputTokens: 120,
            );
        }, monthlyLimit: 1, callCount: $calls);

        // SLOT_MINUTES: direct_template (0 API calls)
        $slotRes = $this->actingAs($user)
            ->postJson("/api/karis/{$slotKari->id}/questions/generate")
            ->assertCreated()
            ->assertJsonPath('data.generation_source', 'decision_direct_template')
            ->assertJsonPath('data.external_ai_called', false)
            ->assertJsonPath('data.generation_provider', DecisionQuestionComposer::DIRECT_PROVIDER)
            ->assertJsonPath('data.decision_spec.route_mode', 'direct_template')
            ->assertJsonPath('data.decision_spec.unit', '分');
        self::assertSame(0, $calls);
        self::assertStringContainsString('何分刻みにしますか', (string) $slotRes->json('data.body'));

        // MAX_ACTIVE: direct_template (0 API calls)
        $maxRes = $this->actingAs($user)
            ->postJson("/api/karis/{$maxKari->id}/questions/generate")
            ->assertCreated()
            ->assertJsonPath('data.generation_source', 'decision_direct_template')
            ->assertJsonPath('data.external_ai_called', false)
            ->assertJsonPath('data.decision_spec.unit', '件');
        self::assertSame(0, $calls);
        self::assertStringContainsString('1人あたり', (string) $maxRes->json('data.body'));
        self::assertStringContainsString('同時', (string) $maxRes->json('data.body'));

        // HOURLY_PRICE: complex -> Fake AI v3.1 (calls = 1, consumes monthlyLimit=1)
        $priceRes = $this->actingAs($user)
            ->postJson("/api/karis/{$priceKari->id}/questions/generate")
            ->assertCreated()
            ->assertJsonPath('data.generation_source', 'ai_v3_1')
            ->assertJsonPath('data.external_ai_called', true)
            ->assertJsonPath('data.generation_prompt_version', CompactV31QuestionPromptBuilder::PROMPT_VERSION)
            ->assertJsonPath('data.decision_spec.route_mode', 'use_ai');
        self::assertSame(1, $calls);
        self::assertSame('部屋ごとの1時間あたりの料金（円）をご教示ください。', $priceRes->json('data.body'));

        // 2nd complex case hits 503 budget_exceeded (limit=1 exhausted by HOURLY_PRICE)
        $this->actingAs($user)
            ->postJson("/api/karis/{$priceKari2->id}/questions/generate")
            ->assertStatus(503)
            ->assertJsonPath('ai_status', 'budget_exceeded');
        self::assertSame(1, $calls);

        // Legacy marked KARI Q-001 STILL works without consuming AI budget!
        $legacyRes = $this->actingAs($user)
            ->postJson("/api/karis/{$legacyQ001->id}/questions/generate")
            ->assertCreated()
            ->assertJsonPath('data.external_ai_called', false);
        self::assertStringNotContainsString('Q-001', (string) $legacyRes->json('data.body'));
        self::assertStringNotContainsString('SLOT_MINUTES', (string) $legacyRes->json('data.body'));
        self::assertSame(1, $calls);

        // Suppressed cases return 200 no_question with 0 API calls
        $this->actingAs($user)
            ->postJson("/api/karis/{$agreedKari->id}/questions/generate")
            ->assertOk()
            ->assertJsonPath('ai_status', 'no_question')
            ->assertJsonPath('decision_spec.route_mode', 'developer_only');
        $this->actingAs($user)
            ->postJson("/api/karis/{$insufficientKari->id}/questions/generate")
            ->assertOk()
            ->assertJsonPath('ai_status', 'no_question')
            ->assertJsonPath('decision_spec.route_mode', 'developer_only');
        self::assertSame(1, $calls);

        // Decision overrides edit updates draft_version; old draft_version is rejected (409 draft_changed)
        $slotQuestionId = (int) $slotRes->json('data.id');
        $oldVersion = (string) $slotRes->json('data.draft_version');
        $editedRes = $this->actingAs($user)
            ->postJson("/api/karis/{$slotKari->id}/questions/generate", [
                'draft_version' => $oldVersion,
                'decision_overrides' => [
                    'subject' => '会議室の予約刻み幅',
                    'unit' => '分',
                    'scope' => ['平日'],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.decision_spec.subject', '会議室の予約刻み幅')
            ->assertJsonPath('data.decision_spec.developer_edited', true);
        $newVersion = (string) $editedRes->json('data.draft_version');
        self::assertNotSame($oldVersion, $newVersion);
        self::assertStringContainsString('平日の会議室の予約刻み幅', (string) $editedRes->json('data.body'));

        // Old draft_version rejected on send / update / generate
        $this->actingAs($user)
            ->postJson("/api/questions/{$slotQuestionId}/send", ['draft_version' => $oldVersion])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'draft_changed');

        // Modifying KARI info changes draft_version (409 draft_changed for old version)
        // and sets ai_stale=true (409 ai_stale for fresh version unless accept_stale=true)
        $this->actingAs($user)
            ->patchJson("/api/karis/{$slotKari->id}", ['reason' => '顧客都合の仮値であることを追記'])
            ->assertOk();
        $this->actingAs($user)
            ->postJson("/api/questions/{$slotQuestionId}/send", ['draft_version' => $newVersion])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'draft_changed');

        $fresh = $this->actingAs($user)
            ->getJson("/api/questions/{$slotQuestionId}")
            ->assertOk()
            ->assertJsonPath('data.ai_stale', true);
        $freshVersion = (string) $fresh->json('data.draft_version');
        $this->actingAs($user)
            ->postJson("/api/questions/{$slotQuestionId}/send", ['draft_version' => $freshVersion])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'ai_stale');
        $this->actingAs($user)
            ->postJson("/api/questions/{$slotQuestionId}/send", [
                'draft_version' => $freshVersion,
                'accept_stale' => true,
            ])
            ->assertOk()
            ->assertJsonMissingPath('data.answer_url')
            ->assertJsonStructure(['data' => ['answer_url_expires_at']]);
    }
}
