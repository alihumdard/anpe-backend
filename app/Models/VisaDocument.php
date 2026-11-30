<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A piece supplied against a visa file. */
class VisaDocument extends Model
{
    protected $guarded = ['id'];

    public function visaApplication(): BelongsTo
    {
        return $this->belongsTo(VisaApplication::class);
    }
}
