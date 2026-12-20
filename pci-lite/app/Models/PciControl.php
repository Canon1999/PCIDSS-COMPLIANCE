<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PciControl extends Model
{
    protected $fillable = [
        'requirement_number', 'control_code', 'title', 'description', 'category',
    ];

    public function results(): HasMany
    {
        return $this->hasMany(AssessmentResult::class);
    }
}
