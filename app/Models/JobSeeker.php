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

    /** The field the seeker is looking for work in. */
    public function sector(): BelongsTo
    {
        return $this->belongsTo(Sector::class);
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    public function cards(): HasMany
    {
        return $this->hasMany(AnpeCard::class);
    }

    /*
     * CV sections. Loaded only on the detail view: a listing of sixty
     * profiles has no use for them.
     */

    public function experiences(): HasMany
    {
        return $this->hasMany(CvExperience::class);
    }

    public function educations(): HasMany
    {
        return $this->hasMany(CvEducation::class);
    }

    public function cvSkills(): HasMany
    {
        return $this->hasMany(CvSkill::class);
    }

    public function languages(): HasMany
    {
        return $this->hasMany(CvLanguage::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(SeekerDocument::class);
    }
}
