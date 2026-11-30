<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A regional directorate, or the central administration in Niamey. */
class Office extends Model
{
    protected $fillable = ['region_id', 'nom'];

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }
}
