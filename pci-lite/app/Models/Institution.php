<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Institution extends Model
{
    protected $fillable = ['name', 'institution_type', 'status', 'notes'];

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'institution_user')->withTimestamps();
    }

    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if ($user === null || $user->getKey() === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas('members', fn (Builder $members) =>
            $members->whereKey($user->getKey())
        );
    }

    public function assessments(): HasMany
    {
        return $this->hasMany(Assessment::class);
    }
}
