<?php

namespace App\Models;

use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use Database\Factories\KariFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * 仮置き。目印の番号 1 つにつき 1 行（docs/db.md §2）。状態を変える処理は B3 #22 で 1 か所にまとめ、そこで必ず履歴を 1 行足す
 *
 * @property KariStatus $status casts() で enum にする（PHPStan がマイグレーションの string と読まないように書く）
 * @property Carbon|null $adopted_at
 */
#[Fillable([
    'project_id',
    'code',
    'description',
    'reason',
    'alternatives',
    'status',
    'first_import_id',
    'source_type',
    'source_candidate_id',
    'source_import_id',
    'source_commit_sha',
    'adopted_by',
    'adopted_at',
    'reconcile_status',
    'reconcile_note',
    'reconcile_import_id',
    'reconcile_commit_sha',
])]
class Kari extends Model
{
    public const SOURCE_MARKER = 'marker';

    public const SOURCE_CANDIDATE_ADOPTED = 'candidate_adopted';

    /** @use HasFactory<KariFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => KariStatus::class,
            'adopted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * 初めて見つけた取込み
     *
     * @return BelongsTo<Import, $this>
     */
    public function firstImport(): BelongsTo
    {
        return $this->belongsTo(Import::class, 'first_import_id');
    }

    /**
     * 取込みごとの場所
     *
     * @return HasMany<KariLocation, $this>
     */
    public function locations(): HasMany
    {
        return $this->hasMany(KariLocation::class);
    }

    /**
     * @return HasMany<KariStatusHistory, $this>
     */
    public function statusHistories(): HasMany
    {
        return $this->hasMany(KariStatusHistory::class);
    }

    /**
     * @return HasMany<Question, $this>
     */
    public function questions(): HasMany
    {
        return $this->hasMany(Question::class);
    }

    /**
     * いちばん新しい質問（仮置き一覧の latest_question。docs/api.md 6-1）
     *
     * @return HasOne<Question, $this>
     */
    public function latestQuestion(): HasOne
    {
        return $this->hasOne(Question::class)->latestOfMany();
    }

    /**
     * @return HasMany<AiRequest, $this>
     */
    public function aiRequests(): HasMany
    {
        return $this->hasMany(AiRequest::class);
    }

    /**
     * 状態を変え、履歴を 1 行足す（必須条件1 履歴保持。docs/api.md 2 章）。状態を変えるときは必ずここを通す。
     * どの移り方が許されるか（409 にするか）は、呼ぶ側（6-4・7-4・7-6・8-2）が確かめる。
     * 呼ぶ側のトランザクションの中で呼ぶ（状態と履歴が片方だけ残らないように）。
     * 取込みで変えるときは、その取込みを $import に渡す（取込みごとの「修正済み」の数に使う）。
     */
    public function changeStatus(KariStatus $to, KariStatusCause $cause, ?User $by = null, ?string $note = null, ?Import $import = null): KariStatusHistory
    {
        $from = $this->status;
        $this->status = $to;
        $this->save();

        return $this->statusHistories()->create([
            'from_status' => $from,
            'to_status' => $to,
            'cause' => $cause,
            'changed_by' => $by?->getKey(),
            'import_id' => $import?->getKey(),
            'note' => $note,
        ]);
    }
}
