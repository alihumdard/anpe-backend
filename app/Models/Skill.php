<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Reference data, seeded once and edited by an administrator. */
class Skill extends Model
{
    protected $table = 'skills';

    protected $fillable = ['nom', 'sector_id'];
}
