<?php

namespace App\Models;

use App\Enums\KariStatus;
use Database\Factories\KariFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 仮置き。目印の番号 1 つにつき 1 行（docs/db.md §2）。状態を変える処理は B3 #22 で 1 か所にまとめ、そこで必ず履歴を 1 行足す
 */
#[Fillable(['project_id', 'code', 'description', 'reason', 'alternatives', 'status', 'first_import_id'])]
class Kari extends Model
{
    /** @use HasFactory<KariFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => KariStatus::class,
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
     * @return HasMany<AiRequest, $this>
     */
    public function aiRequests(): HasMany
    {
        return $this->hasMany(AiRequest::class);
    }
}
