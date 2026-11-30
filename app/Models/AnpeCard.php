<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A job seeker's card. Version 1 carries a signed QR token only. */
class AnpeCard extends Model
{
    protected $table = 'anpe_cards';

    protected $guarded = ['id'];

    protected $casts = [
        'date_emission' => 'date',
        'date_expiration' => 'date',
    ];

    public function jobSeeker(): BelongsTo
    {
        return $this->belongsTo(JobSeeker::class);
    }
}
