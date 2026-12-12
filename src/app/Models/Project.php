<?php

namespace App\Models;

use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * お客様の案件。取り込む GitHub のリポジトリ（docs/db.md §2）
 */
#[Fillable(['name', 'description', 'repository_url', 'created_by'])]
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory;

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
     * この人がメンバーか（docs/api.md 1 章「権限」）。B1（#20）で ProjectPolicy ができたら、そちらに寄せる
     */
    public function hasMember(?User $user): bool
    {
        return $user !== null && $this->members()->whereKey($user->getKey())->exists();
    }

    /**
     * @return HasMany<Import, $this>
     */
    public function imports(): HasMany
    {
        return $this->hasMany(Import::class);
    }

    /**
     * @return HasMany<Kari, $this>
     */
    public function karis(): HasMany
    {
        return $this->hasMany(Kari::class);
    }
}
