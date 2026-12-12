<?php

namespace App\Models;

use App\Enums\QuestionStatus;
use Database\Factories\QuestionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * お客様への質問。AI の案（ai_body）と送った文（body）を分けて持つ。送信＝承認
 *
 * @property QuestionStatus $status casts() で enum にする（PHPStan がマイグレーションの string と読まないように書く）
 * @property Carbon|null $sent_at
 * @property Carbon|null $answer_token_expires_at
 */
#[Fillable(['kari_id', 'ai_request_id', 'ai_body', 'body', 'dev_note', 'status', 'created_by', 'sent_by', 'sent_at', 'answer_token_hash', 'answer_token_expires_at'])]
#[Hidden(['answer_token_hash'])]
class Question extends Model
{
    /** @use HasFactory<QuestionFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => QuestionStatus::class,
            'sent_at' => 'datetime',
            'answer_token_expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Kari, $this>
     */
    public function kari(): BelongsTo
    {
        return $this->belongsTo(Kari::class);
    }

    /**
     * 今の下書きに使っている AI 案（ai_stale はこの input_hash と比べる）
     *
     * @return BelongsTo<AiRequest, $this>
     */
    public function aiRequest(): BelongsTo
    {
        return $this->belongsTo(AiRequest::class);
    }

    /**
     * この質問のために AI を呼んだ記録
     *
     * @return HasMany<AiRequest, $this>
     */
    public function aiRequests(): HasMany
    {
        return $this->hasMany(AiRequest::class);
    }

    /**
     * 選択肢（下書きの間から持つ。並び順どおり）
     *
     * @return HasMany<QuestionOption, $this>
     */
    public function options(): HasMany
    {
        return $this->hasMany(QuestionOption::class)->orderBy('sort_order');
    }

    /**
     * 回答（1 往復なので 1 つ）
     *
     * @return HasOne<Answer, $this>
     */
    public function answer(): HasOne
    {
        return $this->hasOne(Answer::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * 送った人（承認した人）
     *
     * @return BelongsTo<User, $this>
     */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}
