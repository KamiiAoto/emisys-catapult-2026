<?php

namespace Database\Seeders;

use App\Enums\AiRequestStatus;
use App\Enums\ImportStatus;
use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use App\Enums\QuestionStatus;
use App\Models\Answer;
use App\Models\Import;
use App\Models\Kari;
use App\Models\KariStatusHistory;
use App\Models\Project;
use App\Models\Question;
use App\Models\User;
use App\Queries\KariInputHash;
use App\Support\AnswerLink;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * ダミーデータ（D1 #12）。
 *
 * サンプルの「会議室の予約アプリ」（samples/reservation-app）の目印 10 個を 1 回取り込んだ形にし、
 * 仮置きの状態がひととおりそろうようにする：
 *   Q-001 回答待ち（質問を送った）／Q-002 回答済み・未修正／Q-003 修正済み／Q-004 質問の下書きあり（AI の案）／残りは未質問
 * もう 1 つ、まだ取り込んでいないプロジェクトも作る（API 5-3 の「まだ取り込んでいない」形）。
 *
 * 回答フォームを手で試すときの URL は、会議室の予約アプリが `/answer#demo-token`（答えられるのは Q-001 の質問）。
 *
 * 時刻は、シードした前日の流れ（9 時にプロジェクトを作る → 10 時に取り込む → 11 時から質問を送る…）にそろえる。
 * 動いている間だけ「今」をその時刻にするので、created_at・updated_at も sent_at・履歴の時刻と前後が合う（P1 #140）。
 *
 * デモ（P1 #41）では `make demo` で何度でもこの状態に戻す。お客様の回答は samples/reservation-app の README と
 * fixed/ の直した値に合わせる（DemoSeederTest で確かめる）。`.env` の DEMO_GITHUB_IDS の人もメンバーに入る。
 */
class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    private const DEMO_TOKEN = 'demo-token';

    private const SAMPLE = 'samples/reservation-app/expected/marked.json';

    /**
     * 送った質問の中身（仮置きの番号ごと）：理由・ほかの候補・質問の文・選択肢・お客様の答え（選んだ記号と自由記述）
     *
     * @var array<string, array{reason: string, alternatives: string, body: string, options: list<string>, answer: array{0: string, 1: string}}>
     */
    private const SENT = [
        'Q-001' => [
            'reason' => '予約の単位を聞いていないため',
            'alternatives' => '15 分刻み、60 分刻み',
            'body' => '会議室の予約は、何分刻みで受け付けますか？',
            'options' => ['30 分刻み', '15 分刻み', '60 分刻み'],
            'answer' => ['B', '細かく区切って、空き時間を使いやすくしたいです。'],
        ],
        'Q-002' => [
            'reason' => '営業時間を聞いていないため',
            'alternatives' => '10 時〜20 時、24 時間',
            'body' => '会議室を予約できる時間帯は、何時から何時までですか？',
            'options' => ['9 時〜18 時', '10 時〜20 時', '24 時間'],
            'answer' => ['B', '夕方の会議が多いので、20 時まで使えるようにしてください。'],
        ],
        'Q-003' => [
            'reason' => '何日先まで予約できるかを聞いていないため',
            'alternatives' => '14 日先、60 日先',
            'body' => '会議室は、何日先まで予約できるようにしますか？',
            'options' => ['30 日先まで', '14 日先まで', '60 日先まで'],
            'answer' => ['C', '2 か月先の定例を先に押さえたいです。'],
        ],
    ];

    public function run(): void
    {
        // シードした前日の 10 時を基準にする（P1 #41）。日付を決め打ちにすると、回答リンクの期限（14 日）が
        // 過ぎた後の make demo で、Q-001 の質問が期限切れで回答フォームに出ず、デモで回答できない。
        // 前日にするのは、送信・回答・修正済み・AI の下書きの時刻（基準から 4 時間半後まで）を、いつ打っても過去にするため。
        $now = Carbon::yesterday()->setTime(10, 0);

        $realNow = Carbon::getTestNow();
        try {
            $this->seedAt($now);
        } finally {
            // シードの後は、本当の「今」（テストで時刻を動かしているときは、その時刻）に戻す
            Carbon::setTestNow($realNow);
        }
    }

    /**
     * デモの流れの時刻に合わせて作る。各段の最初に clock() で「今」を進める
     */
    private function seedAt(Carbon $now): void
    {
        $this->clock($now->copy()->subHour());

        $taro = User::create([
            'name' => '開発 太郎',
            'email' => 'taro@example.com',
            'github_id' => 1001,
            'github_login' => 'taro-dev',
        ]);
        $hanako = User::create([
            'name' => '開発 花子',
            'email' => 'hanako@example.com',
            'github_id' => 1002,
            'github_login' => 'hanako-dev',
        ]);

        $project = Project::create([
            'name' => '会議室の予約アプリ',
            'description' => '社内の会議室を、空いている時間から予約するアプリ',
            'repository_url' => 'https://github.com/example/reservation-app',
            'created_by' => $taro->id,
        ]);
        $project->members()->attach([$taro->id, $hanako->id]);
        // デモでいつも同じ URL を開けるように、決まった文字にする
        $project->forceFill(['answer_token' => self::DEMO_TOKEN, 'answer_token_hash' => AnswerLink::hash(self::DEMO_TOKEN)])->save();

        $notImported = Project::create([
            'name' => '備品の貸し出し管理',
            'description' => null,
            'repository_url' => null,
            'created_by' => $hanako->id,
        ]);
        $notImported->members()->attach([$hanako->id]);
        $notImported->renewAnswerLink();

        $this->addDemoMembers([$project, $notImported]);

        $this->clock($now);
        $import = $this->importSample($project, $taro, $now);

        $karis = $project->karis()->get()->keyBy('code');

        $this->asked($karis['Q-001'], $taro, $now->copy()->addHour());
        $this->answered($karis['Q-002'], $taro, $now->copy()->addHours(2));
        $this->fixed($karis['Q-003'], $hanako, $now->copy()->addHours(3));
        $this->draftByAi($karis['Q-004'], $hanako, $now->copy()->addHours(4)->addMinutes(30));

        $this->command?->info("ダミーデータ：プロジェクト 2 件、取込み #{$import->id}、仮置き {$karis->count()} 件");
    }

    /**
     * この後に作る・直す行の created_at・updated_at を、デモの流れのこの時刻にする（シーダーの中だけ）
     */
    private function clock(Carbon $at): void
    {
        Carbon::setTestNow($at);
    }

    /**
     * `.env` の DEMO_GITHUB_IDS に書いた人を、ダミーの 2 つのプロジェクトのメンバーにする（P1 #41）。
     * DB を作り直すたびに、手で自分をメンバーに足さなくてよいようにする。
     * GitHub でログインすると github_id でこの行が見つかり、名前などは本物に上書きされる。
     *
     * @param  list<Project>  $projects
     */
    private function addDemoMembers(array $projects): void
    {
        /** @var list<int> $ids */
        $ids = config('demo.member_github_ids');

        foreach ($ids as $githubId) {
            $user = User::firstOrCreate(
                ['github_id' => $githubId],
                ['name' => "デモの開発者（{$githubId}）", 'github_login' => "demo-{$githubId}"],
            );
            foreach ($projects as $project) {
                $project->members()->syncWithoutDetaching([$user->id]);
            }
        }
    }

    /**
     * 目印 10 個を 1 回取り込んだ形にする（docs/db.md §4 の 1・3）。
     */
    private function importSample(Project $project, User $by, Carbon $at): Import
    {
        /** @var array{markers: list<array{code: string, file: string, line: int, snippet: string, snippet_hash: string, description: string}>, warnings: list<array<string, mixed>>} $sample */
        $sample = json_decode((string) file_get_contents(base_path(self::SAMPLE)), true, flags: JSON_THROW_ON_ERROR);

        $import = Import::create([
            'project_id' => $project->id,
            'imported_by' => $by->id,
            'source_type' => 'git',
            'source' => $project->repository_url,
            'commit_sha' => '53eb9cc8a1b2c3d4e5f60718293a4b5c6d7e8f90',
            'manifest_sha256' => hash('sha256', 'reservation-app/marked'),
            'status' => ImportStatus::Succeeded,
            'warnings' => $sample['warnings'],
        ]);

        foreach ($sample['markers'] as $m) {
            $kari = Kari::create([
                'project_id' => $project->id,
                'code' => $m['code'],
                'description' => $m['description'],
                'status' => KariStatus::Unasked,
                'first_import_id' => $import->id,
            ]);
            $kari->locations()->create([
                'import_id' => $import->id,
                'file_path' => $m['file'],
                'line' => $m['line'],
                'snippet' => $m['snippet'],
                'snippet_hash' => $m['snippet_hash'],
                'description' => $m['description'],
                'marker_present' => true,
            ]);
            $this->history($kari, null, KariStatus::Unasked, KariStatusCause::Import, null, $at, import: $import);
        }

        return $import;
    }

    /**
     * 質問を送って、回答を待っている（unasked → asked）。
     */
    private function asked(Kari $kari, User $by, Carbon $at): Question
    {
        $this->clock($at);
        $sent = self::SENT[$kari->code];
        $kari->update([
            'reason' => $sent['reason'],
            'alternatives' => $sent['alternatives'],
            'status' => KariStatus::Asked,
        ]);

        $question = $kari->questions()->create([
            'body' => $sent['body'],
            'status' => QuestionStatus::Sent,
            'created_by' => $by->id,
            'sent_by' => $by->id,
            'sent_at' => $at,
            'answer_token_expires_at' => $at->copy()->addDays(AnswerLink::EXPIRES_IN_DAYS),
        ]);
        foreach ($sent['options'] as $i => $body) {
            $question->options()->create(['label' => chr(ord('A') + $i), 'body' => $body, 'sort_order' => $i]);
        }

        $this->history($kari, KariStatus::Unasked, KariStatus::Asked, KariStatusCause::QuestionSent, $by, $at);

        return $question;
    }

    /**
     * 回答が来たが、まだコードを直していない（asked → answered）。回答が入ったら質問は終わり。
     */
    private function answered(Kari $kari, User $by, Carbon $at): Question
    {
        $question = $this->asked($kari, $by, $at);
        $this->clock($at->copy()->addMinutes(30));
        $question->update(['status' => QuestionStatus::Closed]);

        [$label, $body] = self::SENT[$kari->code]['answer'];
        Answer::create([
            'question_id' => $question->id,
            'question_option_id' => $question->options()->where('label', $label)->value('id'),
            'body' => $body,
            'respondent_name' => 'エミシス 担当者',
        ]);
        $kari->update(['status' => KariStatus::Answered]);
        $this->history($kari, KariStatus::Asked, KariStatus::Answered, KariStatusCause::Answered, null, $at->copy()->addMinutes(30));

        return $question;
    }

    /**
     * 回答どおりに直して「修正済み」にした（answered → fixed）。
     */
    private function fixed(Kari $kari, User $by, Carbon $at): void
    {
        $this->answered($kari, $by, $at);
        $this->clock($at->copy()->addHour());
        $kari->update(['status' => KariStatus::Fixed]);
        $this->history($kari, KariStatus::Answered, KariStatus::Fixed, KariStatusCause::Manual, $by, $at->copy()->addHour(), '回答どおりに直した');
    }

    /**
     * AI の案で質問の下書きを作った（まだ送っていない。状態は unasked のまま）。
     */
    private function draftByAi(Kari $kari, User $by, Carbon $at): void
    {
        $this->clock($at);
        $kari->update(['reason' => 'キャンセルの期限を聞いていないため', 'alternatives' => '当日の朝 9:00 まで']);

        $aiBody = 'キャンセルは、利用日の何日前の何時まで受け付けますか？';
        $options = ['利用日の前日 23:59 まで', '利用日の当日 9:00 まで'];

        $request = $kari->aiRequests()->create([
            'requested_by' => $by->id,
            'status' => AiRequestStatus::Candidate,
            'provider' => 'fake',
            'model' => 'fake',
            'prompt_version' => 'v1',
            // 7-5 の ai_stale と同じ決まりで作る（作った直後なので false になる）。正式な決まりは A1・A2 で決める
            'input_hash' => KariInputHash::of($kari),
            'input_tokens' => 320,
            'output_tokens' => 85,
            'response' => [
                'body' => $aiBody,
                'options' => array_map(fn ($o) => ['label' => $o], $options),
                'warnings' => ['キャンセル料をいくらにするかは、この質問には入れていません。'],
            ],
        ]);

        $question = $kari->questions()->create([
            'ai_request_id' => $request->id,
            'ai_body' => $aiBody,
            'body' => $aiBody,
            'status' => QuestionStatus::Draft,
            'created_by' => $by->id,
        ]);
        $request->update(['question_id' => $question->id]);
        foreach ($options as $i => $body) {
            $question->options()->create(['label' => chr(ord('A') + $i), 'body' => $body, 'sort_order' => $i]);
        }
    }

    private function history(Kari $kari, ?KariStatus $from, KariStatus $to, KariStatusCause $cause, ?User $by, Carbon $at, ?string $note = null, ?Import $import = null): void
    {
        $history = new KariStatusHistory([
            'kari_id' => $kari->id,
            'from_status' => $from,
            'to_status' => $to,
            'cause' => $cause,
            'changed_by' => $by?->id,
            'import_id' => $import?->id,
            'note' => $note,
        ]);
        $history->created_at = $at;
        $history->updated_at = $at;
        $history->save();
    }
}
