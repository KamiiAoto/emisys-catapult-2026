<?php

namespace App\Support;

use App\Enums\AnswerLinkGoneReason;
use App\Enums\QuestionStatus;
use App\Exceptions\AnswerLinkGoneException;
use App\Models\Question;
use Illuminate\Support\Carbon;

/**
 * お客様用の回答リンク（docs/api.md 7-4・8 章）。リンクの元の文字は返事の中だけで出し、DB にはハッシュだけを持つ。
 *
 * 使う側は find() で質問を探し、ensureUsable() で使えるかを確かめる。
 * 8-2（回答する）のように行をロックするときは、ロックして読み直した質問をもう一度 ensureUsable() に渡す
 */
final class AnswerLink
{
    /** 期限の長さ（日）。切れたら、取り下げて作り直す（docs/api.md 7-4・8 章） */
    public const EXPIRES_IN_DAYS = 14;

    /**
     * @param  string  $token  リンクに入れる文字（推測されにくい 64 文字）
     * @param  string  $hash  DB に入れる SHA-256（answer_token_hash）
     */
    private function __construct(
        public readonly string $token,
        public readonly string $hash,
        public readonly Carbon $expiresAt,
    ) {}

    public static function issue(): self
    {
        $token = bin2hex(random_bytes(32));

        return new self($token, self::hash($token), Carbon::now()->addDays(self::EXPIRES_IN_DAYS));
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * リンクの文字から質問を探す。無ければ 404。使えるリンクかは見ない（ensureUsable() で確かめる）
     */
    public static function find(string $token): Question
    {
        return Question::query()->where('answer_token_hash', self::hash($token))->first()
            ?? abort(404, 'このリンクは見つかりません。');
    }

    /**
     * 今このリンクで回答できるかを確かめる。回答済み・取り下げ・期限切れなら 410。
     * 回答済みと取り下げを先に見る（期限も切れていたときに、お客様に「期限切れ」と出さないため）
     */
    public static function ensureUsable(Question $question): void
    {
        if ($question->status !== QuestionStatus::Sent) {
            throw new AnswerLinkGoneException(
                $question->answer()->exists() ? AnswerLinkGoneReason::Answered : AnswerLinkGoneReason::Closed,
            );
        }
        if ($question->answer_token_expires_at === null || $question->answer_token_expires_at->lte(now())) {
            throw new AnswerLinkGoneException(AnswerLinkGoneReason::Expired);
        }
    }

    public function url(): string
    {
        return rtrim((string) config('app.url'), '/').'/answer/'.$this->token;
    }
}
