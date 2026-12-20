<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Assessment extends Model
{
    protected $fillable = [
        'institution_id', 'title', 'assessment_date', 'status', 'summary',
    ];

    protected function casts(): array
    {
        return ['assessment_date' => 'date'];
    }

    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        return $query->whereHas('institution', fn (Builder $parent) =>
            $parent->visibleTo($user)
        );
    }

    public function isVersioned(): bool
    {
        return ($this->framework_version ?? \App\Compliance\PciLiteFrameworkV1::LEGACY) !== \App\Compliance\PciLiteFrameworkV1::LEGACY;
    }

    public function catalog()
    {
        return PciControl::where('framework_version', $this->framework_version ?? \App\Compliance\PciLiteFrameworkV1::LEGACY)
            ->orderBy('requirement_number')->orderBy('control_code');
    }

    public function institution(): BelongsTo
    {
        return $this->belongsTo(Institution::class);
    }

    public function results(): HasMany
    {
        return $this->hasMany(AssessmentResult::class);
    }

    public function remediationTasks(): HasMany
    {
        return $this->hasMany(RemediationTask::class);
    }

    public function evidence(): HasMany
    {
        return $this->hasMany(Evidence::class);
    }
}
