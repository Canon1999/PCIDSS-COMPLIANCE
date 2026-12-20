<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RemediationEvent extends Model
{
    public $timestamps = false;
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'due_on' => 'date'];
    }
}
