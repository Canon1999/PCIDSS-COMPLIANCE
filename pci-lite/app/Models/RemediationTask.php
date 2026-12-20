<?php

namespace App\Models;

use App\Services\ComplianceScoringService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class RemediationTask extends Model
{
    protected $guarded = ['*'];
    protected $hidden = ['evidence_digest'];

    protected function casts(): array
    {
        return ['due_on' => 'date', 'opened_at' => 'datetime', 'submitted_at' => 'datetime', 'verified_at' => 'datetime',
            'evidence_floor_id' => 'integer', 'revision' => 'integer', 'cycle' => 'integer', 'impact' => 'integer', 'likelihood' => 'integer'];
    }

    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        return $query->whereHas('assessment', fn ($q) => $q->visibleTo($user));
    }

    public function assessment() { return $this->belongsTo(Assessment::class); }
    public function control() { return $this->belongsTo(PciControl::class, 'pci_control_id'); }
    public function evidence() { return $this->belongsTo(Evidence::class); }
    public function events() { return $this->hasMany(RemediationEvent::class)->orderBy('id'); }

    public function riskScore(): ?int
    {
        return $this->likelihood >= 1 && $this->likelihood <= 5 && $this->impact >= 1 && $this->impact <= 5
            ? $this->likelihood * $this->impact : null;
    }

    public function severity(): string
    {
        return match (true) {
            $this->riskScore() === null => 'Unclassified',
            $this->riskScore() >= 20 => 'Critical',
            $this->riskScore() >= 12 => 'High',
            $this->riskScore() >= 5 => 'Medium',
            default => 'Low',
        };
    }

    public function closureValid(ComplianceScoringService $scoring): bool
    {
        $item = $this->evidence;
        return $this->status === 'Closed' && $this->verified_by !== null && $this->verified_at !== null
            && $item !== null && (int) $item->assessment_id === (int) $this->assessment_id
            && (int) $item->pci_control_id === (int) $this->pci_control_id
            && $item->id > $this->evidence_floor_id && $scoring->evidenceEligible($item)
            && $this->evidence_digest !== null && hash_equals($this->evidence_digest, (string) $item->sha256);
    }

    public function effectiveStatus(ComplianceScoringService $scoring): string
    {
        return $this->status === 'Closed' && ! $this->closureValid($scoring) ? 'Needs reassessment' : $this->status;
    }
}
