<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One step of the configurable visa circuit. */
class VisaWorkflowStep extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'automatique' => 'boolean',
        'obligatoire' => 'boolean',
    ];
}
