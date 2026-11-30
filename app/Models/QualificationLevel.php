<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Reference data, seeded once and edited by an administrator. */
class QualificationLevel extends Model
{
    protected $table = 'qualification_levels';

    protected $fillable = ['code', 'nom', 'rang'];
}
