<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * §9.2 names the application lifecycle
 * Received → Shortlisted → Interview → Selected or Rejected.
 *
 * Two of those were stored under names the specification does not use:
 * "en_examen" for the interview step and "non_retenue" for a refusal.
 * The screens read the specification's names, so every application at
 * one of those two steps showed an empty status badge.
 *
 * Both the applications and their history rows carry the status.
 */
return new class extends Migration
{
    private const RENAMES = [
        'en_examen' => 'entretien',
        'non_retenue' => 'rejetee',
    ];

    public function up(): void
    {
        $this->apply(self::RENAMES);
    }

    public function down(): void
    {
        $this->apply(array_flip(self::RENAMES));
    }

    private function apply(array $map): void
    {
        foreach ($map as $from => $to) {
            DB::table('applications')
                ->where('statut', $from)
                ->update(['statut' => $to]);

            // The history table records the step each change moved to.
            if (DB::getSchemaBuilder()->hasTable('application_status_history')) {
                DB::table('application_status_history')
                    ->where('statut', $from)
                    ->update(['statut' => $to]);
            }
        }
    }
};
