<?php

namespace Tests\Concerns;

use App\Models\Question;
use App\Models\User;
use App\Queries\DraftState;
use Illuminate\Testing\TestResponse;

/**
 * 7-4 送るを、画面（F4）と同じく今の下書きの draft_version を付けて呼ぶ（docs/api.md 7-4。#115 の東海さんの 2）
 */
trait SendsQuestion
{
    /**
     * @param  array<string, mixed>  $extra  accept_stale など、足したい項目
     */
    protected function sendQuestion(User $user, Question $question, array $extra = []): TestResponse
    {
        return $this->actingAs($user)->postJson("/api/questions/{$question->id}/send", [
            'draft_version' => self::draftVersionOf($question),
            ...$extra,
        ]);
    }

    /**
     * 今の DB の中身から作った draft_version（7-5 で画面が受け取る値と同じ）。下書きでなければ ""
     */
    protected static function draftVersionOf(Question $question): string
    {
        return DraftState::of($question->fresh() ?? $question)->version;
    }
}
