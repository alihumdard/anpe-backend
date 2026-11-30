<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A job seeker's application to an offer.
 *
 * Every status change is appended to application_status_history rather than
 * overwriting the previous one, so the whole course of an application stays
 * readable.
 */
class Application extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        // A JSON column: without the cast, Eloquent hands the raw array to PDO.
        'score_detail' => 'array',
        'date_candidature' => 'datetime',
        'entretien_at' => 'datetime',
    ];

    public function jobSeeker(): BelongsTo
    {
        return $this->belongsTo(JobSeeker::class);
    }

    public function jobOffer(): BelongsTo
    {
        return $this->belongsTo(JobOffer::class);
    }

    public function history(): HasMany
    {
        return $this->hasMany(ApplicationStatusHistory::class);
    }
}
