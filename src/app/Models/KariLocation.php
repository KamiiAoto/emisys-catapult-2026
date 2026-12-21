<?php

namespace App\Models;

use Database\Factories\KariLocationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * 取込みごとの、目印の場所・抜粋・ハッシュ（docs/db.md §4）
 */
#[Fillable(['import_id', 'kari_id', 'file_path', 'line', 'snippet', 'snippet_hash', 'description', 'marker_present'])]
class KariLocation extends Model
{
    /** @use HasFactory<KariLocationFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'line' => 'integer',
            'marker_present' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Import, $this>
     */
    public function import(): BelongsTo
    {
        return $this->belongsTo(Import::class);
    }

    /**
     * @return BelongsTo<Kari, $this>
     */
    public function kari(): BelongsTo
    {
        return $this->belongsTo(Kari::class);
    }

    /**
     * @return HasMany<GraphKariLink, $this>
     */
    public function graphKariLinks(): HasMany
    {
        return $this->hasMany(GraphKariLink::class);
    }
}
