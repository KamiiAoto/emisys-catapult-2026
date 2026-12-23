<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 取込み版に紐づく根拠文書（README / docs / specs / PR・Issue・議事メモ）
 *
 * @property array<string, mixed>|null $metadata_json
 */
#[Fillable([
    'import_id',
    'path',
    'path_sha256',
    'doc_kind',
    'title',
    'content',
    'content_sha256',
    'declared_version',
    'declared_scope',
    'metadata_json',
])]
class ImportEvidenceDocument extends Model
{
    protected function casts(): array
    {
        return [
            'metadata_json' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Import, $this>
     */
    public function import(): BelongsTo
    {
        return $this->belongsTo(Import::class);
    }
}
