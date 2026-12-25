<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * What each agent did, and when — §10.
 *
 * The supervision dashboards read `user_activity` in five places and
 * nothing ever wrote to it, so a director's screens were correct and
 * permanently empty. §10 counts validated accounts, validated offers and
 * visa files handled, which is why an entry carries a `type` as well as a
 * label: the counts are per type, not per row.
 *
 * This is deliberately separate from the audit journal. The journal of
 * §12 is a tamper-evident record of sensitive actions, kept for
 * compliance; this is a working tally of an agent's day, and the two
 * answer different questions even where one action feeds both.
 */
class ActivityLog
{
    /** Validating a job seeker's or an employer's account. */
    public const ACCOUNT_VALIDATION = 'validation_compte';

    /** Ruling on a job offer. */
    public const OFFER_VALIDATION = 'validation_offre';

    /** Any action on a work-visa file. */
    public const VISA_HANDLING = 'traitement_visa';

    /** Anything else an agent does that is worth counting. */
    public const OTHER = 'autre';

    /**
     * Records one action, and marks the agent as active.
     *
     * Only staff are recorded. A job seeker filing their own CV is not
     * supervised work, and counting it would make an agent's day
     * unreadable.
     */
    public static function record(
        Request $request,
        string $type,
        string $libelle,
        ?string $detail = null,
    ): void {
        $user = $request->user();

        if ($user === null || in_array($user->role, ['demandeur', 'employeur'], true)) {
            return;
        }

        DB::table('user_activity')->insert([
            'user_id' => $user->id,
            'type' => $type,
            'libelle' => $libelle,
            'detail' => $detail,
            'effectue_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        self::touch($request);
    }

    /**
     * Marks the agent as currently active, without recording an action.
     *
     * §10 shows an agent as online, idle or offline from their last
     * activity. Reading a list is activity for that purpose but is not an
     * action anybody should be counted for, so it moves the clock and
     * writes no row.
     */
    public static function touch(Request $request): void
    {
        $user = $request->user();

        if ($user === null || in_array($user->role, ['demandeur', 'employeur'], true)) {
            return;
        }

        // Written straight to the table rather than through the model, to
        // keep this off the updated_at of a row that is read constantly.
        DB::table('users')
            ->where('id', $user->id)
            ->update(['derniere_activite_at' => now()]);
    }
}
