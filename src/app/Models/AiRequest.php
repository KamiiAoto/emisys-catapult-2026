<?php

namespace App\Models;

use App\Enums\AiRequestStatus;
use Database\Factories\AiRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * AI を呼んだ記録（古くなったかの判定・費用の上限）。秘密値は入れない
 *
 * @property AiRequestStatus $status casts() で enum にする（PHPStan がマイグレーションの string と読まないように書く）
 * @property array<string, mixed>|null $response
 */
#[Fillable(['kari_id', 'question_id', 'requested_by', 'status', 'provider', 'model', 'prompt_version', 'input_hash', 'input_tokens', 'output_tokens', 'response'])]
class AiRequest extends Model
{
    /** @use HasFactory<AiRequestFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => AiRequestStatus::class,
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'response' => 'array',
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
     * @return BelongsTo<Question, $this>
     */
    public function question(): BelongsTo
    {
        return $this->belongsTo(Question::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * この案を今の下書きに使っている質問（questions.ai_request_id）
     *
     * @return HasMany<Question, $this>
     */
    public function draftQuestions(): HasMany
    {
        return $this->hasMany(Question::class, 'ai_request_id');
    }
}
