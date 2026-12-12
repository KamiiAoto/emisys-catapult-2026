<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * お客様用の回答リンク（docs/api.md 7-4・8 章）。リンクの元の文字は返事の中だけで出し、DB にはハッシュだけを持つ。
 *
 * 発行の細かい決まり（期限の長さなど）は B6（#25）で決める。B6 で直すときは、このクラスを直す
 */
final class AnswerLink
{
    /** 期限の長さ（日）。仮。docs/api.md 9 章「回答リンクの期限の長さ」が決まったら直す */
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

    public function url(): string
    {
        return rtrim((string) config('app.url'), '/').'/answer/'.$this->token;
    }
}
