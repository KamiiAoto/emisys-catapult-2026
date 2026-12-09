<?php

namespace App\Models;

use Database\Factories\GraphRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 取込みごとのコード構造グラフ（列の細部は G1 #29 で足す）
 */
#[Fillable(['import_id', 'status'])]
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
}
