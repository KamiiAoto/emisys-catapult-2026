<?php

namespace Tests\Feature\Api;

use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Models\Kari;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\AssertsApiExample;
use Tests\TestCase;

/**
 * B3 #22：理由とほかの候補を直す（6-3）・修正済みにする・取り消す（6-4）
 */
class KariUpdateApiTest extends TestCase
{
    use AssertsApiExample;
    use RefreshDatabase;

    // ---- 6-3 理由とほかの候補 ----

    #[Test]
    public function 送った項目だけ直し_詳細の形で返す(): void
    {
        [$me, $kari] = $this->kariOf(['reason' => '前の理由', 'alternatives' => '前の候補']);

        $response = $this->actingAs($me)->patchJson("/api/karis/{$kari->id}", ['reason' => '新しい理由']);

        $response->assertOk()
            ->assertJsonPath('data.reason', '新しい理由')
            ->assertJsonPath('data.alternatives', '前の候補');
        $this->assertMatchesApiExample('karis/show', $response);
        $this->assertSame('新しい理由', $kari->refresh()->reason);
    }

    #[Test]
    public function 空文字を送ると消え_空文字で返る(): void
    {
        [$me, $kari] = $this->kariOf(['reason' => '前の理由', 'alternatives' => '前の候補']);

        $this->actingAs($me)->patchJson("/api/karis/{$kari->id}", ['reason' => '', 'alternatives' => ''])
            ->assertOk()
            ->assertJsonPath('data.reason', '')
            ->assertJsonPath('data.alternatives', '');
    }

    #[Test]
    public function 番号と説明と状態は_この_api_では変わらない(): void
    {
        [$me, $kari] = $this->kariOf(['code' => 'Q-001', 'description' => '目印の説明', 'status' => KariStatus::Unasked]);

        $this->actingAs($me)->patchJson("/api/karis/{$kari->id}", [
            'code' => 'Q-999',
            'description' => '画面から書き換え',
            'status' => 'fixed',
            'reason' => '理由',
        ])->assertOk();

        $kari->refresh();
        $this->assertSame(['Q-001', '目印の説明', KariStatus::Unasked], [$kari->code, $kari->description, $kari->status]);
        $this->assertSame(1, $kari->statusHistories()->count());
    }

    #[Test]
    public function 理由が文字でなければ_422(): void
    {
        [$me, $kari] = $this->kariOf();

        $this->actingAs($me)->patchJson("/api/karis/{$kari->id}", ['reason' => ['配列']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason']);
    }

    #[Test]
    public function メンバーでない人は_中身が正しくなくても_403(): void
    {
        [, $kari] = $this->kariOf();
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->patchJson("/api/karis/{$kari->id}", ['reason' => ['配列']])->assertForbidden();
        $this->actingAs($stranger)->patchJson("/api/karis/{$kari->id}/status", ['status' => 'asked'])->assertForbidden();
    }

    // ---- 6-4 状態 ----

    #[Test]
    public function 回答済み_未修正を修正済みにすると_履歴に変えた人とメモが残る(): void
    {
        [$me, $kari] = $this->kariOf(['status' => KariStatus::Answered]);

        $response = $this->actingAs($me)->patchJson("/api/karis/{$kari->id}/status", [
            'status' => 'fixed',
            'note' => '15 分刻みに直した',
        ]);

        $response->assertOk()->assertJsonPath('data.status', 'fixed');
        $this->assertMatchesApiExample('karis/show', $response);
        $this->assertSame(
            ['from_status' => 'answered', 'to_status' => 'fixed', 'cause' => 'manual', 'changed_by' => ['id' => $me->id, 'name' => $me->name], 'note' => '15 分刻みに直した'],
            array_intersect_key($response->json('data.history.0'), array_flip(['from_status', 'to_status', 'cause', 'changed_by', 'note'])),
        );
        $this->assertSame(KariStatus::Fixed, $kari->refresh()->status);
    }

    #[Test]
    public function 修正済みを取り消すと_回答済み_未修正に戻る_メモは省いてよい(): void
    {
        [$me, $kari] = $this->kariOf(['status' => KariStatus::Fixed]);

        $this->actingAs($me)->patchJson("/api/karis/{$kari->id}/status", ['status' => 'answered'])
            ->assertOk()
            ->assertJsonPath('data.status', 'answered')
            ->assertJsonPath('data.history.0.from_status', 'fixed')
            ->assertJsonPath('data.history.0.note', '');
    }

    #[Test]
    public function 今の状態から移れなければ_409_で履歴も増えない(): void
    {
        $cases = [
            // [今の状態, 送る status]
            [KariStatus::Unasked, 'fixed'],
            [KariStatus::Asked, 'fixed'],
            [KariStatus::Fixed, 'fixed'],
            [KariStatus::Answered, 'answered'],
            [KariStatus::Unasked, 'answered'],
        ];
        foreach ($cases as [$current, $to]) {
            [$me, $kari] = $this->kariOf(['status' => $current]);

            $this->actingAs($me)->patchJson("/api/karis/{$kari->id}/status", ['status' => $to])
                ->assertConflict()
                ->assertJsonStructure(['message']);

            $this->assertSame($current, $kari->refresh()->status, "{$current->value} → {$to}");
            $this->assertSame(1, $kari->statusHistories()->count(), "{$current->value} → {$to}");
        }
    }

    #[Test]
    public function 未質問と回答待ちは送れず_422(): void
    {
        [$me, $kari] = $this->kariOf(['status' => KariStatus::Answered]);

        foreach (['unasked', 'asked', 'closed', ''] as $status) {
            $this->actingAs($me)->patchJson("/api/karis/{$kari->id}/status", ['status' => $status])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['status']);
        }
        $this->assertSame(KariStatus::Answered, $kari->refresh()->status);
    }

    // ---- 手伝い ----

    /**
     * 自分がメンバーのプロジェクトの仮置き（取込みの履歴を 1 行持つ）
     *
     * @param  array<string, mixed>  $attributes
     * @return array{0: User, 1: Kari}
     */
    private function kariOf(array $attributes = []): array
    {
        $me = User::factory()->create();
        $project = Project::factory()->create();
        $project->members()->attach($me);
        $kari = Kari::factory()->create(['project_id' => $project->id, ...$attributes]);
        $kari->statusHistories()->create(['to_status' => $kari->status, 'cause' => KariStatusCause::Import]);

        return [$me, $kari];
    }
}
