<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A job offer.
 *
 * An offer is only visible to the public once a counsellor has published it,
 * which is why `published` is a scope rather than a caller's responsibility to
 * remember.
 */
class JobOffer extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'missions' => 'array',
        'profil_recherche' => 'array',
        'date_publication' => 'datetime',
        'date_limite' => 'date',
    ];

    public function employer(): BelongsTo
    {
        return $this->belongsTo(Employer::class);
    }

    public function sector(): BelongsTo
    {
        return $this->belongsTo(Sector::class);
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function contractType(): BelongsTo
    {
        return $this->belongsTo(ContractType::class);
    }

    public function qualificationLevel(): BelongsTo
    {
        return $this->belongsTo(QualificationLevel::class);
    }

    public function skills(): BelongsToMany
    {
        return $this->belongsToMany(Skill::class, 'job_offer_skills')
            ->withPivot('nom')
            ->withTimestamps();
    }

    public function applications(): HasMany
    {
        return $this->hasMany(Application::class);
    }

    /** Offers the public may see: published, and not past their closing date. */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('statut', 'publiee')
            ->where(function (Builder $inner) {
                $inner->whereNull('date_limite')
                    ->orWhereDate('date_limite', '>=', now()->toDateString());
            });
    }
}
