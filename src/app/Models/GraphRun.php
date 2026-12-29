<?php

namespace App\Models;

use Database\Factories\GraphRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 取込みごとのコード構造グラフ
 *
 * @property array<string, mixed>|null $coverage_detail
 */
#[Fillable(['import_id', 'status', 'extractor_version', 'coverage_status', 'coverage_detail', 'candidate_scan_status'])]
class GraphRun extends Model
{
    /** @use HasFactory<GraphRunFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<Import, $this>
     */
    public function import(): BelongsTo
    {
        return $this->belongsTo(Import::class);
    }

    /**
     * @return HasMany<GraphNode, $this>
     */
    public function nodes(): HasMany
    {
        return $this->hasMany(GraphNode::class);
    }

    /**
     * @return HasMany<GraphEdge, $this>
     */
    public function edges(): HasMany
    {
        return $this->hasMany(GraphEdge::class);
    }

    /**
     * @return HasMany<GraphKariLink, $this>
     */
    public function kariLinks(): HasMany
    {
        return $this->hasMany(GraphKariLink::class);
    }

    /**
     * @return HasMany<GraphReviewCandidate, $this>
     */
    public function reviewCandidates(): HasMany
    {
        return $this->hasMany(GraphReviewCandidate::class);
    }

    protected function casts(): array
    {
        return ['coverage_detail' => 'array'];
    }

    /**
     * 読む側が使う run（docs/db.md §3）。終わった順ではなく、id が一番大きいものを選ぶ
     */
    public static function latestPublished(int $importId): ?self
    {
        return self::query()->where('import_id', $importId)->where('status', 'succeeded')
            ->where('extractor_version', '!=', 'legacy')
            ->whereIn('coverage_status', ['complete_for_declared_scope', 'partial'])
            ->whereNotNull('coverage_detail')->orderByDesc('id')->first();
    }
}
