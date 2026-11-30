<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A job seeker's profile, attached to a user account. */
class JobSeeker extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = ['date_naissance' => 'date'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function qualificationLevel(): BelongsTo
    {
        return $this->belongsTo(QualificationLevel::class);
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    public function cards(): HasMany
    {
        return $this->hasMany(AnpeCard::class);
    }
}
