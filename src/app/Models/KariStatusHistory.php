<?php

namespace App\Models;

use App\Enums\KariStatus;
use App\Enums\KariStatusCause;
use Database\Factories\KariStatusHistoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * 仮置きの状態を、いつ・誰が・なぜ変えたか（docs/db.md §6）
 *
 * casts() で enum にする列（PHPStan がマイグレーションの string と読まないように書く）
 *
 * @property KariStatus|null $from_status 最初の行（取込みで作った）だけ null
 * @property KariStatus $to_status
 * @property KariStatusCause $cause
 */
#[Fillable(['kari_id', 'from_status', 'to_status', 'cause', 'changed_by', 'import_id', 'note'])]
class KariStatusHistory extends Model
{
    /** @use HasFactory<KariStatusHistoryFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'from_status' => KariStatus::class,
            'to_status' => KariStatus::class,
            'cause' => KariStatusCause::class,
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
     * 変えた人（自動のときは空）
     *
     * @return BelongsTo<User, $this>
     */
    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }

    /**
     * 状態を変えた取込み（取込みで変わったときだけ。#282 より前の履歴は、取込みで変わった行も空）
     *
     * @return BelongsTo<Import, $this>
     */
    public function import(): BelongsTo
    {
        return $this->belongsTo(Import::class);
    }
}
