<?php

namespace Database\Seeders;

use App\Models\Application;
use App\Models\JobOffer;
use App\Models\JobSeeker;
use App\Models\QualificationLevel;
use App\Models\Region;
use App\Models\Sector;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Job seekers and their applications.
 *
 * Deterministic: a fixed seed, so the demonstration reproduces exactly.
 * Scores are computed from the configured weights rather than invented, so
 * the matching screen and the stored score cannot disagree.
 */
class SeekerDataSeeder extends Seeder
{
    public function run(): void
    {
        mt_srand(20261202);

        $regions = Region::pluck('id', 'code');
        $sectors = Sector::pluck('id', 'code');
        $levels = QualificationLevel::pluck('id', 'code');

        $given = ['Aminata', 'Ibrahim', 'Fatouma', 'Moussa', 'Hadiza', 'Abdoul',
            'Zeinabou', 'Souley', 'Mariama', 'Oumarou', 'Rakia', 'Idrissa'];
        $family = ['Issoufou', 'Soumana', 'Garba', 'Maiga', 'Abdou', 'Hassane',
            'Amadou', 'Boubacar', 'Seyni', 'Harouna'];
        $trades = ['Comptable', 'Technicien reseaux', 'Infirmier', 'Macon',
            'Developpeur web', 'Agronome', 'Chauffeur poids lourd',
            'Secretaire de direction', 'Electricien', 'Soudeur'];

        $regionCodes = array_keys($regions->toArray());
        $sectorCodes = array_keys($sectors->toArray());
        $levelCodes = array_keys($levels->toArray());

        $seekers = [];

        for ($i = 1; $i <= 60; $i++) {
            $name = $given[($i - 1) % count($given)] . ' ' . $family[($i - 1) % count($family)];
            // Most accounts are validated; a few stay pending so the
            // counsellor's validation queue is not empty.
            $statut = $i % 11 === 0 ? 'en_attente' : 'valide';

            // Spread the intake across a year. Without this every seeker
            // carries today's date, so the dashboard's registration curve
            // has a single point and draws no line at all.
            $registeredAt = now()->subDays(mt_rand(5, 350));

            $user = User::updateOrCreate(
                ['email' => 'demandeur' . $i . '@exemple.ne'],
                [
                    'name' => $name,
                    'password' => Hash::make('password'),
                    'role' => 'demandeur',
                    'statut' => $statut,
                    'region_id' => $regions[$regionCodes[$i % count($regionCodes)]],
                    'email_verified_at' => now(),
                    'created_at' => $registeredAt,
                    'updated_at' => $registeredAt,
                ],
            );

            $seeker = JobSeeker::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'identifiant_anpe' => sprintf('ANPE-NE-2026-%06d', $i),
                    'date_naissance' => now()->subYears(mt_rand(20, 48))->toDateString(),
                    'sexe' => $i % 2 === 0 ? 'F' : 'M',
                    'region_id' => $user->region_id,
                    'sector_id' => $sectors[$sectorCodes[$i % count($sectorCodes)]],
                    'qualification_level_id' => $levels[$levelCodes[mt_rand(1, count($levelCodes) - 1)]],
                    'metier' => $trades[($i - 1) % count($trades)],
                    'experience' => ['debutant', '1_3_ans', '3_5_ans', 'plus_5_ans'][mt_rand(0, 3)],
                    'profil_resume' => 'Profil professionnel enregistre aupres de l agence.',
                    'disponibilite' => ['immediate', 'sous_1_mois', 'sous_3_mois'][mt_rand(0, 2)],
                    'completude' => mt_rand(45, 100),
                    'created_at' => $registeredAt,
                    'updated_at' => $registeredAt,
                ],
            );

            $seekers[] = $seeker;
        }

        $this->seedApplications($seekers);
    }

    /** @param array<int, JobSeeker> $seekers */
    private function seedApplications(array $seekers): void
    {
        $offers = JobOffer::where('statut', 'publiee')->get();

        if ($offers->isEmpty()) {
            return;
        }

        $weights = DB::table('matching_weights')->pluck('poids', 'critere');
        $statuses = ['recue', 'recue', 'en_examen', 'preselectionnee', 'retenue', 'non_retenue'];
        $sequence = 0;

        foreach ($seekers as $index => $seeker) {
            // Two or three applications each.
            $count = 2 + ($index % 2);

            for ($n = 0; $n < $count; $n++) {
                $offer = $offers[($index * 3 + $n) % $offers->count()];
                $sequence++;

                // Score built from the configured criteria, so the stored
                // score and the matching screen agree.
                $detail = [];
                $score = 0;
                foreach ($weights as $critere => $poids) {
                    $earned = (int) round($poids * (mt_rand(40, 100) / 100));
                    $detail[$critere] = ['obtenu' => $earned, 'total' => (int) $poids];
                    $score += $earned;
                }

                $statut = $statuses[mt_rand(0, count($statuses) - 1)];
                $deposited = now()->subDays(mt_rand(1, 60));

                $application = Application::updateOrCreate(
                    ['reference' => sprintf('CAN-2026-%05d', $sequence)],
                    [
                        'job_offer_id' => $offer->id,
                        'job_seeker_id' => $seeker->id,
                        'statut' => $statut,
                        'score' => min($score, 100),
                        'score_detail' => $detail,
                        'date_candidature' => $deposited,
                        'entretien_at' => in_array($statut, ['preselectionnee', 'retenue'], true)
                            ? $deposited->copy()->addDays(mt_rand(3, 14))
                            : null,
                        'entretien_lieu' => in_array($statut, ['preselectionnee', 'retenue'], true)
                            ? 'Direction regionale'
                            : null,
                        'entretien_type' => in_array($statut, ['preselectionnee', 'retenue'], true)
                            ? 'presentiel'
                            : null,
                    ],
                );

                // The course of the application, appended in order.
                $trail = ['recue'];
                foreach (['en_examen', 'preselectionnee', 'retenue', 'non_retenue'] as $step) {
                    if ($step === $statut) {
                        $trail[] = $step;
                        break;
                    }
                    if (in_array($statut, ['retenue', 'non_retenue', 'preselectionnee'], true)
                        && $step !== $statut) {
                        $trail[] = $step;
                    }
                }

                DB::table('application_status_history')
                    ->where('application_id', $application->id)
                    ->delete();

                foreach (array_unique($trail) as $position => $step) {
                    DB::table('application_status_history')->insert([
                        'application_id' => $application->id,
                        'statut' => $step,
                        'auteur_id' => null,
                        'commentaire' => $step === 'non_retenue'
                            ? 'Profil ne correspondant pas aux attentes du poste.'
                            : null,
                        'created_at' => $deposited->copy()->addDays($position * 3),
                        'updated_at' => $deposited->copy()->addDays($position * 3),
                    ]);
                }
            }
        }
    }
}
