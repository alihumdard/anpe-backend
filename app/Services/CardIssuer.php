<?php

namespace App\Services;

use App\Models\AnpeCard;
use App\Models\JobSeeker;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Issues a job seeker's ANPE card.
 *
 * §9.4 says the card is created when the account is validated, not when
 * the holder asks for it: the identifier and the signed QR token are
 * part of being registered with the agency, and a conseiller validating
 * a file should not leave a second step for somebody to remember.
 *
 * It is a service rather than controller code because two callers need
 * it — the validation queue, which is the §9.4 moment, and the card
 * endpoint, which stays for re-issuing a lost card.
 */
class CardIssuer
{
    public function __construct(private readonly DocumentService $documents) {}

    /**
     * Issues a card for this seeker, or returns the active one they
     * already hold.
     *
     * Returns null when the account is not validated: issuing a card to
     * an unvalidated file would say the agency has registered someone it
     * has not.
     */
    public function issue(JobSeeker $seeker, ?User $actor = null, ?string $ip = null): ?AnpeCard
    {
        if ($seeker->user?->statut !== 'valide') {
            return null;
        }

        $existing = AnpeCard::where('job_seeker_id', $seeker->id)
            ->where('statut', 'active')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $seeker->loadMissing(['user', 'region', 'qualificationLevel']);

        return DB::transaction(function () use ($seeker, $actor, $ip) {
            $card = AnpeCard::create([
                'job_seeker_id' => $seeker->id,
                'numero' => $seeker->identifiant_anpe,
                'qr_token' => $this->documents->mintToken('carte_anpe', $seeker->id),
                'statut' => 'active',
                'date_emission' => now()->toDateString(),
                'date_expiration' => now()
                    ->addMonths((int) config('anpe.carte_validite_mois', 12))
                    ->toDateString(),
            ]);

            $document = $this->documents->generate('carte_anpe', [
                'numero' => $card->numero,
                'titulaire' => $seeker->user?->name ?? '',
                'date_naissance' => $seeker->date_naissance?->format('d/m/Y') ?? '',
                'region' => $seeker->region?->nom ?? '',
                'qualification' => $seeker->qualificationLevel?->nom ?? '',
                'date_emission' => $card->date_emission->format('d/m/Y'),
                'date_expiration' => $card->date_expiration->format('d/m/Y'),
            ]);

            // The PDF's own token is the one the public page resolves, so
            // the card carries it rather than the one minted above.
            $card->update([
                'qr_token' => $document['qr_token'],
                'pdf_chemin' => $document['chemin'],
            ]);

            DB::table('audit_logs')->insert([
                'user_id' => $actor?->id,
                'utilisateur' => $actor?->name,
                'role' => $actor?->role,
                'action' => 'carte.emission',
                'module' => 'cartes',
                'entite' => $card->numero,
                'valeurs_apres' => json_encode(['statut' => 'active']),
                'adresse_ip' => $ip,
                'criticite' => 'moyenne',
                'effectue_at' => now(),
                'created_at' => now(),
            ]);

            return $card;
        });
    }
}
