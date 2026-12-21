<?php

namespace Tests\Feature\Api;

use App\Ai\GeneratedQuestion;
use App\Ai\QuestionDraftReply;
use App\Ai\QuestionDraftTransport;
use App\Ai\QuestionGenerationInput;
use App\Ai\QuestionGenerator;
use App\Ai\ValidatedQuestionGenerator;
use App\Enums\AiRequestStatus;
use App\Enums\ImportStatus;
use App\Enums\QuestionStatus;
use App\Models\Import;
use App\Models\Kari;
use App\Models\KariLocation;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use App\Queries\KariInputHash;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\SendsQuestion;
use Tests\TestCase;

/**
 * A2 #134：AI に渡す説明と 1 行と、記録する指紋（input_hash）を、仮置きの同じ 1 回の読み取りから作る（docs/api.md 7-1）
 */
class QuestionGenerationInputTest extends TestCase
{
    use RefreshDatabase;
    use SendsQuestion;

    #[Test]
    public function 読み取った直後にコードの_1_行が変わっても_ai_に渡す物と指紋は同じ時点の物(): void
    {
        [$me, $kari] = $this->kariOf();
        $location = $this->locationOf($kari);
        $before = KariInputHash::of($kari);
        $transport = $this->fakeTransport();

        // 場所を初めて読んだ直後に、ほかの取込みが 1 行を書き換えた形
        $changed = false;
        DB::listen(function (QueryExecuted $query) use (&$changed, $location) {
            if (! $changed && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'kari_locations')) {
                $changed = true;
                DB::table('kari_locations')->where('id', $location->id)->update(['snippet' => '$minutes = 30;']);
            }
        });

        $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate")
            ->assertConflict()->assertJsonPath('reason', 'changed_during_generation');

        $this->assertTrue($changed);
        $this->assertSame([['description' => '予約間隔を確かめる', 'snippet' => '$minutes = 15;']], $transport->inputs);
        $this->assertSame($before, $kari->aiRequests()->sole()->input_hash);
        $this->assertNotSame($before, KariInputHash::of($kari));
        $this->assertSame(0, $kari->questions()->count());
    }

    /**
     * @return iterable<string, array{Closure(self, Kari): mixed}>
     */
    public static function 選べない場所(): iterable
    {
        yield '場所が無い' => [fn (self $test, Kari $kari) => null];
        yield '2 か所にある' => [function (self $test, Kari $kari) {
            $test->locationOf($kari);
            $test->locationOf($kari, ['line' => 99]);
        }];
        yield '目印だけ消えている' => [fn (self $test, Kari $kari) => $test->locationOf($kari, ['marker_present' => false])];
        yield '成功した取込みに無い' => [fn (self $test, Kari $kari) => $test->locationOf($kari, [
            'import_id' => Import::factory()->create(['project_id' => $kari->project_id, 'status' => ImportStatus::Failed])->id,
        ])];
    }

    /**
     * @param  Closure(self, Kari): mixed  $locate
     */
    #[Test]
    #[DataProvider('選べない場所')]
    public function 送る_1_行を_1_つに選べなければ_生成器を呼ばずに_invalid_input(Closure $locate): void
    {
        [$me, $kari] = $this->kariOf();
        $locate($this, $kari);
        $draft = Question::factory()->create([
            'kari_id' => $kari->id, 'created_by' => $me->id, 'status' => QuestionStatus::Draft, 'body' => '手で書いた文',
        ]);
        $generator = $this->fakeGenerator();

        $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate", ['draft_version' => self::draftVersionOf($draft)])
            ->assertStatus(503)->assertJsonPath('ai_status', 'invalid_input');

        $this->assertSame([], $generator->calls);
        $record = $kari->aiRequests()->sole();
        $this->assertSame([AiRequestStatus::InvalidInput, null], [$record->status, $record->input_hash]);
        $draft->refresh();
        $this->assertSame(['手で書いた文', null], [$draft->body, $draft->ai_request_id]);
    }

    #[Test]
    public function 生成器には説明と_1_行と_上限を数えるプロジェクトを渡す(): void
    {
        [$me, $kari] = $this->kariOf();
        $this->locationOf($kari);
        // 前の取込みの場所と、後から失敗した取込みは見ない（最後に見つかった、成功した取込みの 1 行だけを使う）
        $old = Import::factory()->create(['project_id' => $kari->project_id]);
        $new = Import::factory()->create(['project_id' => $kari->project_id]);
        $failed = Import::factory()->create(['project_id' => $kari->project_id, 'status' => ImportStatus::Failed]);
        $this->locationOf($kari, ['import_id' => $old->id, 'snippet' => '$minutes = 20;']);
        $this->locationOf($kari, ['import_id' => $new->id, 'snippet' => '$minutes = 45;']);
        $this->locationOf($kari, ['import_id' => $failed->id, 'snippet' => '$minutes = 60;']);
        $generator = $this->fakeGenerator();

        $this->actingAs($me)->postJson("/api/karis/{$kari->id}/questions/generate")->assertCreated();

        $this->assertEquals([[new QuestionGenerationInput('予約間隔を確かめる', '$minutes = 45;'), $kari->project_id]], $generator->calls);
        $this->assertSame(KariInputHash::of($kari), $kari->aiRequests()->sole()->input_hash);
    }

    /**
     * 本物の検証（ValidatedQuestionGenerator）を通して、AI の API に送る物を覚える
     */
    private function fakeTransport(): object
    {
        $transport = new class implements QuestionDraftTransport
        {
            /** @var list<array{description: string, snippet: string}> */
            public array $inputs = [];

            public function request(array $input): QuestionDraftReply
            {
                $this->inputs[] = $input;

                return new QuestionDraftReply('{"draft_question":"何分刻みにしますか？","suggested_options":[],"warnings":[]}');
            }
        };
        $this->app->instance(QuestionGenerator::class, new ValidatedQuestionGenerator($transport, 100, 'fake', 'fake', 'test'));

        return $transport;
    }

    /**
     * 呼ばれた時の引数を覚えて、すぐに案を返す生成器
     */
    private function fakeGenerator(): object
    {
        $generator = new class implements QuestionGenerator
        {
            /** @var list<array{QuestionGenerationInput, int}> */
            public array $calls = [];

            public function generate(QuestionGenerationInput $input, int $projectId): GeneratedQuestion
            {
                $this->calls[] = [$input, $projectId];

                return new GeneratedQuestion(AiRequestStatus::Candidate, body: 'AI の案');
            }
        };
        $this->app->instance(QuestionGenerator::class, $generator);

        return $generator;
    }

    /**
     * メンバーの人と、そのプロジェクトの未質問の仮置き（場所はまだ無い）
     *
     * @return array{User, Kari}
     */
    private function kariOf(): array
    {
        $me = User::factory()->create();
        $project = Project::factory()->create();
        $project->members()->attach($me);
        $import = Import::factory()->create(['project_id' => $project->id]);
        $kari = Kari::factory()->create([
            'project_id' => $project->id, 'first_import_id' => $import->id, 'description' => '予約間隔を確かめる',
        ]);

        return [$me, $kari];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function locationOf(Kari $kari, array $attributes = []): KariLocation
    {
        return KariLocation::factory()->create([
            'kari_id' => $kari->id, 'import_id' => $kari->first_import_id, 'snippet' => '$minutes = 15;', ...$attributes,
        ]);
    }
}
