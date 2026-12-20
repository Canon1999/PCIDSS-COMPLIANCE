<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssessmentResult extends Model
{
    protected $fillable = ['assessment_id', 'pci_control_id', 'status', 'notes'];

    public function assessment(): BelongsTo
    {
        return $this->belongsTo(Assessment::class);
    }

    public function control(): BelongsTo
    {
        return $this->belongsTo(PciControl::class, 'pci_control_id');
    }
}
