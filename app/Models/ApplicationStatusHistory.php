<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One appended step in an application's course. Never updated. */
class ApplicationStatusHistory extends Model
{
    protected $table = 'application_status_history';

    public $timestamps = false;

    protected $guarded = ['id'];

    protected $casts = ['effectue_at' => 'datetime'];

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }
}
