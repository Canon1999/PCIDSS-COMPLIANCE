<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Institution extends Model
{
    protected $fillable = ['name', 'institution_type', 'status', 'notes'];

    public function assessments(): HasMany
    {
        return $this->hasMany(Assessment::class);
    }
}
