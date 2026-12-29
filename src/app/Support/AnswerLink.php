<?php

namespace App\Support;

use App\Enums\AnswerLinkGoneReason;
use App\Enums\QuestionStatus;
use App\Exceptions\AnswerLinkGoneException;
use App\Models\Project;
use App\Models\Question;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * お客様用の回答リンク（docs/api.md 5-8・8 章）。1 つのプロジェクトに 1 つで、作り直すとき以外は変わらない。
 *
 * 使う側は find() でプロジェクトを探し、答える質問を ensureUsable() で確かめる。
 * 8-2（回答する）のように行をロックするときは、ロックして読み直した質問をもう一度 ensureUsable() に渡す
 */
final class AnswerLink
{
    /** 回答ページが、リンクの文字を入れて送るヘッダー（docs/api.md 8 章） */
    public const HEADER = 'X-Answer-Token';

    /** 質問に答えられる長さ（日）。切れたら、取り下げて作り直す（docs/api.md 7-4・8 章） */
    public const EXPIRES_IN_DAYS = 14;

    /**
     * @param  string  $token  リンクに入れる文字（推測されにくい 64 文字）
     * @param  string  $hash  リンクから探すときに使う SHA-256（projects.answer_token_hash）
     */
    private function __construct(
        public readonly string $token,
        public readonly string $hash,
    ) {}

    public static function issue(): self
    {
        $token = bin2hex(random_bytes(32));

        return new self($token, self::hash($token));
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * ヘッダーの文字からプロジェクトを探す。ヘッダーが無ければ 404
     */
    public static function fromRequest(Request $request): Project
    {
        return self::find((string) $request->header(self::HEADER));
    }

    /**
     * リンクの文字からプロジェクトを探す。無ければ（作り直す前の古いリンクも）404
     */
    public static function find(string $token): Project
    {
        return Project::query()->where('answer_token_hash', self::hash($token))->first()
            ?? abort(404, 'このリンクは見つかりません。');
    }

    /**
     * 今この質問に回答できるかを確かめる。回答済み・取り下げ・期限切れなら 410
     */
    public static function ensureUsable(Question $question): void
    {
        $reason = self::goneReason($question);
        if ($reason !== null) {
            throw new AnswerLinkGoneException($reason);
        }
    }

    /**
     * 送った質問に、今は回答できない理由。回答できるなら null。
     * 回答済みと取り下げを先に見る（期限も切れていたときに、お客様に「期限切れ」と出さないため）
     */
    public static function goneReason(Question $question): ?AnswerLinkGoneReason
    {
        if ($question->status !== QuestionStatus::Sent) {
            return $question->answer !== null ? AnswerLinkGoneReason::Answered : AnswerLinkGoneReason::Closed;
        }

        return $question->answer_token_expires_at === null || $question->answer_token_expires_at->lte(now())
            ? AnswerLinkGoneReason::Expired
            : null;
    }

    /**
     * 今送った質問の期限
     */
    public static function expiresAt(): Carbon
    {
        return Carbon::now()->addDays(self::EXPIRES_IN_DAYS);
    }

    /**
     * 文字は「#」の後ろに置く。ブラウザは「#」から後ろをサーバへ送らないので、アクセスログに残らない（#244）
     */
    public static function url(string $token): string
    {
        return rtrim((string) config('app.url'), '/').'/answer#'.$token;
    }
}
