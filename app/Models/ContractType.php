<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Reference data, seeded once and edited by an administrator. */
class ContractType extends Model
{
    protected $table = 'contract_types';

    protected $fillable = ['code', 'nom'];
}
