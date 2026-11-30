<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Reference data, seeded once and edited by an administrator. */
class Sector extends Model
{
    protected $table = 'sectors';

    protected $fillable = ['code', 'nom'];
}
