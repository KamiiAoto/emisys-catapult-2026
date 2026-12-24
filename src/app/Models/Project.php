<?php

namespace App\Models;

use App\Enums\ImportStatus;
use App\Enums\QuestionStatus;
use App\Support\AnswerLink;
use Database\Factories\ProjectFactory;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Crypt;

/**
 * お客様の案件。取り込む GitHub のリポジトリ（docs/db.md §2）
 *
 * answer_token はお客様用の回答リンクの文字。暗号化して保存し、メンバーにだけ URL の形で見せる
 */
#[Hidden(['answer_token', 'answer_token_hash'])]
#[Fillable(['name', 'description', 'repository_url', 'created_by'])]
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'answer_token' => 'encrypted',
        ];
    }

    /**
     * お客様用の回答リンクを新しくする。前のリンクは使えなくなる（docs/api.md 5-8）
     */
    public function renewAnswerLink(): void
    {
        $link = AnswerLink::issue();
        // 保存のとき、変わったかを比べるために前の値も復号される。APP_KEY が変わって読めない値でも作り直せるように、無かったことにする
        $this->original['answer_token'] = null;
        $this->forceFill(['answer_token' => $link->token, 'answer_token_hash' => $link->hash])->save();
    }

    /**
     * お客様用の回答リンクがまだ無ければ作る。本番の切り替え中に、前の版のコードが作ったプロジェクトには無いため（#231）。
     * 同時に 2 つ来ても 1 つだけ作る（まだ無い行だけを埋めて、入った値を読み直す）
     */
    public function ensureAnswerLink(): void
    {
        if ($this->answer_token_hash !== null) {
            return;
        }
        $link = AnswerLink::issue();
        static::query()->whereKey($this->getKey())->whereNull('answer_token_hash')->update([
            'answer_token' => Crypt::encryptString($link->token),
            'answer_token_hash' => $link->hash,
        ]);
        $this->refresh();
    }

    /**
     * お客様用の回答リンク。まだ無いとき・APP_KEY が変わって読めないときは空文字（作り直せば、また見られる）
     */
    public function answerUrl(): string
    {
        try {
            $token = $this->getAttribute('answer_token');
        } catch (DecryptException) {
            return '';
        }

        return is_string($token) ? AnswerLink::url($token) : '';
    }

    /**
     * 作った人（記録として残す。作った人も members に入る）
     *
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * メンバー（project_user）
     *
     * @return BelongsToMany<User, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }

    public function hasMember(User $user): bool
    {
        return $this->members()->whereKey($user->getKey())->exists();
    }

    /**
     * @return HasMany<Import, $this>
     */
    public function imports(): HasMany
    {
        return $this->hasMany(Import::class);
    }

    /**
     * 最後に成功した取込み（警告の計算で使う。docs/api.md 2 章「仮置きの警告」）
     *
     * @return HasOne<Import, $this>
     */
    public function latestSucceededImport(): HasOne
    {
        return $this->hasOne(Import::class)->ofMany(
            ['id' => 'max'],
            fn ($q) => $q->where('status', ImportStatus::Succeeded->value),
        );
    }

    /**
     * @return HasMany<Kari, $this>
     */
    public function karis(): HasMany
    {
        return $this->hasMany(Kari::class);
    }

    /**
     * 今お客様が答えられる質問（回答待ちで期限内）を、送った順で（docs/api.md 8-1）
     *
     * @return HasManyThrough<Question, Kari, $this>
     */
    public function openQuestions(): HasManyThrough
    {
        return $this->hasManyThrough(Question::class, Kari::class)
            ->where('questions.status', QuestionStatus::Sent->value)
            ->where('questions.answer_token_expires_at', '>', now())
            ->orderBy('questions.sent_at')
            ->orderBy('questions.id');
    }

    /**
     * お客様に送ったことのある質問（下書き以外）。docs/api.md 8-1 の gone_questions を作るときに使う
     *
     * @return HasManyThrough<Question, Kari, $this>
     */
    public function sentQuestions(): HasManyThrough
    {
        return $this->hasManyThrough(Question::class, Kari::class)
            ->where('questions.status', '!=', QuestionStatus::Draft->value)
            ->orderBy('questions.id');
    }
}
