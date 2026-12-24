<?php

declare(strict_types=1);

namespace App\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;

/**
 * AI を呼んでよい 1 日の回数（日本時間の 0 時から）。利用者ごとと、アプリ全体の 2 つを持つ（O3 #36）。
 * Groq の無料枠は組織全体で 1 日 100 回なので、1 人がプロジェクトを増やしても使い切れないようにする。
 * 「見てから足す」と、同時に来た頼みが同じ数を見て通ってしまう。先に 1 足し、超えていたら戻す
 */
final readonly class DailyAiLimit
{
    public function __construct(
        private int $userId,
        private int $perUser,
        private int $total,
    ) {}

    /** 枠を 1 つ取る。取れなければ false（数は増えない） */
    public function reserve(): bool
    {
        [$user, $total] = $this->keys();
        if (! $this->take($user, $this->perUser)) {
            return false;
        }
        if (! $this->take($total, $this->total)) {
            Cache::decrement($user);

            return false;
        }

        return true;
    }

    /** 送らずに終わったときに、取った枠を返す */
    public function release(): void
    {
        foreach ($this->keys() as $key) {
            Cache::decrement($key);
        }
    }

    private function take(string $key, int $limit): bool
    {
        Cache::add($key, 0, CarbonImmutable::now()->addDays(2));
        if ((int) Cache::increment($key) > $limit) {
            Cache::decrement($key);

            return false;
        }

        return true;
    }

    /** @return array{string, string} 利用者の数と、全体の数を置くキャッシュのキー */
    private function keys(): array
    {
        $day = CarbonImmutable::now('Asia/Tokyo')->format('Y-m-d');

        return ["ai-daily:user:{$this->userId}:{$day}", "ai-daily:total:{$day}"];
    }
}
