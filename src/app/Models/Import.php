<?php

namespace App\Models;

use App\Enums\ImportStatus;
use Database\Factories\ImportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * 取込み 1 回ごとの記録。失敗しても行を残す（docs/db.md §4）
 *
 * @property ImportStatus $status casts() で enum にする（PHPStan がマイグレーションの string と読まないように書く）
 */
#[Fillable(['project_id', 'imported_by', 'source_type', 'source', 'commit_sha', 'manifest_sha256', 'status', 'warnings', 'error_message', 'declared_version', 'declared_scope'])]
class Import extends Model
{
    /** @use HasFactory<ImportFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => ImportStatus::class,
            'warnings' => 'array',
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
     * 取り込んだ人（この人のトークンで読む）
     *
     * @return BelongsTo<User, $this>
     */
    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    /**
     * @return HasMany<KariLocation, $this>
     */
    public function kariLocations(): HasMany
    {
        return $this->hasMany(KariLocation::class);
    }

    /**
     * @return HasMany<GraphRun, $this>
     */
    public function graphRuns(): HasMany
    {
        return $this->hasMany(GraphRun::class);
    }

    /**
     * 同じプロジェクトの仮置きの、状態の履歴（どの取込みで変わったかは持っていないので、日時で絞る）
     *
     * @return HasManyThrough<KariStatusHistory, Kari, $this>
     */
    public function kariStatusHistories(): HasManyThrough
    {
        return $this->hasManyThrough(KariStatusHistory::class, Kari::class, 'project_id', 'kari_id', 'project_id', 'id');
    }

    /**
     * この取込みで初めて見つかった仮置き
     *
     * @return HasMany<Kari, $this>
     */
    public function firstKaris(): HasMany
    {
        return $this->hasMany(Kari::class, 'first_import_id');
    }

    /**
     * この取込み版から索引化した根拠文書（README / docs / specs / PR・Issue・議事メモ）
     *
     * @return HasMany<ImportEvidenceDocument, $this>
     */
    public function evidenceDocuments(): HasMany
    {
        return $this->hasMany(ImportEvidenceDocument::class);
    }
}
