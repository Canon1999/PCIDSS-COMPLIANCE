<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Evidence extends Model
{
    protected $fillable = [
        'assessment_id', 'pci_control_id', 'title', 'file_name',
        'file_path', 'evidence_type',
    ];

    protected function casts(): array
    {
        return ['validated' => 'boolean', 'reviewed_at' => 'datetime'];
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
