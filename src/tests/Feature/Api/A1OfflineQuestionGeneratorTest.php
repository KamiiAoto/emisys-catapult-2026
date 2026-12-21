<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Ai\QuestionDraftReply;
use App\Ai\QuestionDraftTransport;
use App\Ai\QuestionGenerator;
use App\Ai\ValidatedQuestionGenerator;
use App\Enums\AiRequestStatus;
use App\Models\AiRequest;
use App\Models\Import;
use App\Models\Kari;
use App\Models\KariLocation;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

final class A1OfflineQuestionGeneratorTest extends TestCase
{
    use RefreshDatabase;

    private const RESPONSE = '{"draft_question":"何分刻みにしますか？","suggested_options":[{"label":"15分刻み","value":"15","kind":"suggested"}],"warnings":[]}';

    public function test_only_description_and_snippet_reach_fake_and_generation_is_saved(): void
    {
        [$user, $kari] = $this->fixture();
        $transport = $this->bindFake(self::RESPONSE);
        $this->actingAs($user)->postJson($this->url($kari))->assertCreated()
            ->assertJsonPath('data.body', '何分刻みにしますか？')
            ->assertJsonPath('data.options.0.label', 'A')
            ->assertJsonPath('data.options.0.body', '15分刻み')
            ->assertJsonPath('data.status', 'draft');

        self::assertSame([['description' => '予約間隔を確かめる', 'snippet' => '$minutes = 15;']], $transport->inputs);
        $record = $kari->aiRequests()->sole();
        self::assertSame(AiRequestStatus::Candidate, $record->status);
        self::assertSame('test-model', $record->model);
        self::assertSame('fixture-v1', $record->prompt_version);
        self::assertNotNull($record->input_hash);
        self::assertNull($record->input_tokens);
        self::assertSame('15', $record->response['suggested_options'][0]['value']);
        self::assertSame($record->id, $kari->questions()->sole()->ai_request_id);
    }

    public function test_invalid_model_responses_preserve_existing_draft_and_options(): void
    {
        [$user, $kari] = $this->fixture();
        $fake = $this->bindFake(self::RESPONSE);
        $first = $this->actingAs($user)->postJson($this->url($kari))->assertCreated();
        $question = $kari->questions()->sole();
        $originalOptions = $question->options()->get()->toArray();

        foreach ([
            '{',
            '{"draft_question":"Q","suggested_options":{},"warnings":[]}',
            '{"draft_question":"Q","suggested_options":[],"warnings":[],"extra":true}',
            '{"draft_question":"Q","suggested_options":[{"label":"A","value":false,"kind":"suggested"}],"warnings":[]}',
            '{"draft_question":"Q","suggested_options":[],"warnings":[null]}',
            '{"draft_question":"　","suggested_options":[],"warnings":[]}',
        ] as $invalid) {
            $fake->response = $invalid;
            $this->postJson($this->url($kari), ['draft_version' => $first->json('data.draft_version')])
                ->assertStatus(503)->assertJsonPath('ai_status', 'invalid_output');
            self::assertSame($question->body, $question->fresh()->body);
            self::assertSame($question->ai_request_id, $question->fresh()->ai_request_id);
            self::assertSame($originalOptions, $question->options()->get()->toArray());
        }
        self::assertSame(6, $kari->aiRequests()->where('status', 'invalid_output')->count());
    }

    public function test_ambiguous_or_missing_snippet_never_reaches_transport(): void
    {
        [$user, $kari] = $this->fixture();
        $fake = $this->bindFake(self::RESPONSE);
        $location = $kari->locations()->sole();
        KariLocation::factory()->create(['kari_id' => $kari->id, 'import_id' => $location->import_id]);
        $this->actingAs($user)->postJson($this->url($kari))
            ->assertStatus(503)->assertJsonPath('ai_status', 'invalid_input');
        $kari->locations()->whereKeyNot($location->id)->delete();
        $location->update(['snippet' => '$x = 1;'."\n".'$y = 2;']);
        $this->postJson($this->url($kari))
            ->assertStatus(503)->assertJsonPath('ai_status', 'invalid_input');

        self::assertSame([], $fake->inputs);
        self::assertSame(0, $kari->questions()->count());
    }

    public function test_monthly_limit_counts_only_this_project_and_japan_month(): void
    {
        [$user, $kari] = $this->fixture();
        [, $other] = $this->fixture();
        $this->travelTo(now('UTC')->setDate(2026, 12, 31)->setTime(15, 30));
        $fake = $this->bindFake(self::RESPONSE, 1);
        foreach ([
            [$kari, 'candidate', '2026-12-31 23:59:59'],
            [$other, 'candidate', '2027-01-01 00:00:00'],
            [$kari, 'budget_exceeded', '2027-01-01 00:00:00'],
        ] as [$target, $status, $at]) {
            AiRequest::factory()->create(['kari_id' => $target->id, 'status' => $status, 'created_at' => $at]);
        }
        $first = $this->actingAs($user)->postJson($this->url($kari))->assertCreated();
        $question = $kari->questions()->sole();
        $this->postJson($this->url($kari), ['draft_version' => $first->json('data.draft_version')])
            ->assertStatus(503)->assertJsonPath('ai_status', 'budget_exceeded');
        self::assertCount(1, $fake->inputs);
        self::assertSame($question->ai_request_id, $question->fresh()->ai_request_id);
    }

    public function test_transport_failure_does_not_create_a_draft(): void
    {
        [$user, $kari] = $this->fixture();
        $fake = $this->bindFake(self::RESPONSE);
        $fake->fail = true;
        $this->actingAs($user)->postJson($this->url($kari))
            ->assertStatus(503)->assertJsonPath('ai_status', 'provider_error');
        self::assertSame(0, $kari->questions()->count());
        self::assertNull($kari->aiRequests()->sole()->response);
    }

    /** @return array{User, Kari} */
    private function fixture(): array
    {
        $user = User::factory()->create();
        $project = Project::factory()->create();
        $project->members()->attach($user);
        $import = Import::factory()->create(['project_id' => $project->id]);
        $kari = Kari::factory()->create([
            'project_id' => $project->id,
            'first_import_id' => $import->id,
            'description' => '予約間隔を確かめる',
            'reason' => 'internal reason',
            'alternatives' => 'internal alternatives',
        ]);
        KariLocation::factory()->create([
            'kari_id' => $kari->id,
            'import_id' => $import->id,
            'file_path' => 'app/InternalOnly.php',
            'snippet' => '$minutes = 15;',
        ]);

        return [$user, $kari];
    }

    private function bindFake(string $response, int $limit = 20): RecordingDraftTransport
    {
        $fake = new RecordingDraftTransport($response);
        $this->instance(QuestionGenerator::class, new ValidatedQuestionGenerator($fake, $limit, 'fake', 'test-model', 'fixture-v1'));

        return $fake;
    }

    private function url(Kari $kari): string
    {
        return "/api/karis/{$kari->id}/questions/generate";
    }
}

final class RecordingDraftTransport implements QuestionDraftTransport
{
    /** @var list<array{description: string, snippet: string}> */
    public array $inputs = [];

    public bool $fail = false;

    public ?int $inputTokens = null;

    public ?int $outputTokens = null;

    public function __construct(public string $response) {}

    public function request(array $input): QuestionDraftReply
    {
        $this->inputs[] = $input;
        if ($this->fail) {
            throw new RuntimeException('fake transport failure');
        }

        return new QuestionDraftReply($this->response, $this->inputTokens, $this->outputTokens);
    }
}
