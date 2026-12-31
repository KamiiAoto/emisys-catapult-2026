<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 参考事例に対する「役立った / 役立たなかった」の評価履歴（追記専用）。
 * 候補採否・仕様決定・コード反映や正式値とは独立して記録する。
 */
#[Fillable([
    'review_precedent_id',
    'project_id',
    'source_candidate_id',
    'recorded_by',
    'verdict',
    'reason',
    'created_at',
])]
class ReviewPrecedentFeedback extends Model
{
    public const UPDATED_AT = null;

    public const VERDICTS = ['helpful', 'not_helpful'];

    protected $table = 'review_precedent_feedbacks';

    /**
     * @return BelongsTo<ReviewPrecedent, $this>
     */
    public function precedent(): BelongsTo
    {
        return $this->belongsTo(ReviewPrecedent::class, 'review_precedent_id');
    }
}
