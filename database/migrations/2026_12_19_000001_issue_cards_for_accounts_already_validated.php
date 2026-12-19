<?php

use App\Models\JobSeeker;
use App\Services\CardIssuer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Issues the cards that validation should already have created.
 *
 * §9.4 puts the ANPE card at the moment a seeker's account is
 * validated. Until now it was created only when the holder pressed a
 * button on their own screen, so every file validated before this
 * carries none — and the agency's own card list reads as empty while
 * dozens of accounts are validated.
 *
 * This issues one for each of them, through the same service the
 * validation queue now calls, so these cards are identical to the ones
 * issued from here on. A seeker who already asked for theirs keeps it:
 * the service returns the active card rather than minting a second.
 */
return new class extends Migration
{
    public function up(): void
    {
        $issuer = app(CardIssuer::class);

        JobSeeker::with('user')
            ->whereHas('user', fn ($q) => $q->where('statut', 'valide'))
            ->orderBy('id')
            ->chunk(100, function ($seekers) use ($issuer) {
                foreach ($seekers as $seeker) {
                    // No actor and no address: this is the platform
                    // catching up, not a person acting.
                    $issuer->issue($seeker);
                }
            });
    }

    public function down(): void
    {
        // The cards are correct and in use; withdrawing them would
        // revoke identifiers that have been handed out.
    }
};
