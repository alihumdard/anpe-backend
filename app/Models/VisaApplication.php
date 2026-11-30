<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A work visa file, moving through the configurable seven-step circuit. */
class VisaApplication extends Model
{
    use SoftDeletes;

    protected $guarded = ['id'];

    protected $casts = [
        'date_naissance' => 'date',
        'date_depot' => 'datetime',
        'date_reponse_attendue' => 'date',
    ];

    public function employer(): BelongsTo
    {
        return $this->belongsTo(Employer::class);
    }

    public function currentStep(): BelongsTo
    {
        return $this->belongsTo(VisaWorkflowStep::class, 'etape_courante_id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(VisaDocument::class);
    }

    public function actions(): HasMany
    {
        return $this->hasMany(VisaStepAction::class);
    }
}
