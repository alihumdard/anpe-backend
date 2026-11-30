<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An action taken on a visa file.
 *
 * Append-only: a correction is a new action, never a rewrite of an old one,
 * because the circuit must stay auditable.
 */
class VisaStepAction extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['effectue_at' => 'datetime'];

    public function visaApplication(): BelongsTo
    {
        return $this->belongsTo(VisaApplication::class);
    }

    public function step(): BelongsTo
    {
        return $this->belongsTo(VisaWorkflowStep::class, 'visa_workflow_step_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'acteur_id');
    }
}
