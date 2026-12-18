<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Two things had gone wrong with an application's score breakdown.
 *
 * The controller encoded it before handing it to a column the model
 * already casts to array, so a JSON string was stored inside the JSON
 * column. And the matching service returned points alone, where the
 * screens read both the points and what the criterion was worth —
 * without the second, the breakdown rendered as empty rows.
 *
 * This unwraps the first and fills in the second from the weights in
 * force, so rows written before the fix read like the ones after it.
 */
return new class extends Migration
{
    public function up(): void
    {
        $weights = DB::table('matching_weights')->pluck('poids', 'critere');

        DB::table('applications')
            ->whereNotNull('score_detail')
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($weights) {
                foreach ($rows as $row) {
                    $detail = json_decode((string) $row->score_detail, true);

                    // A string here is the double-encoded case: decode once more.
                    if (is_string($detail)) {
                        $detail = json_decode($detail, true);
                    }

                    if (! is_array($detail) || $detail === []) {
                        continue;
                    }

                    $repaired = [];
                    foreach ($detail as $criterion => $value) {
                        $repaired[$criterion] = is_array($value)
                            ? $value
                            : [
                                'obtenu' => (int) $value,
                                'total' => (int) ($weights[$criterion] ?? 0),
                            ];
                    }

                    DB::table('applications')
                        ->where('id', $row->id)
                        ->update(['score_detail' => json_encode($repaired)]);
                }
            });
    }

    public function down(): void
    {
        // The repaired shape is the correct one; there is nothing to undo.
    }
};
