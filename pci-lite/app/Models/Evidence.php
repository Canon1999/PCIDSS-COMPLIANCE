<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Evidence extends Model
{
    protected $fillable = [
        'assessment_id', 'pci_control_id', 'title', 'file_name',
        'file_path', 'evidence_type',
    ];

    protected $hidden = ['file_path'];

    protected function casts(): array
    {
        return ['validated' => 'boolean', 'reviewed_at' => 'datetime', 'scanned_at' => 'datetime',
            'retain_until' => 'datetime', 'retired_at' => 'datetime', 'purge_requested_at' => 'datetime',
            'purged_at' => 'datetime', 'retention_hold' => 'boolean', 'byte_size' => 'integer', 'version_number' => 'integer'];
    }

    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        return $query->whereHas('assessment', fn (Builder $parent) =>
            $parent->visibleTo($user)
        );
    }

    public function available(): bool
    {
        return $this->uploaded_by !== null && $this->scan_status === 'clean' && $this->retired_at === null && $this->purged_at === null
            && $this->sha256 !== null && $this->content_type !== null && $this->byte_size > 0;
    }

    public function successor()
    {
        return $this->hasOne(self::class, 'previous_evidence_id');
    }

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function control(): BelongsTo
    {
        return $this->belongsTo(PciControl::class, 'pci_control_id');
    }
}
