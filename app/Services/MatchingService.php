<?php

namespace App\Services;

use App\Models\JobOffer;
use App\Models\JobSeeker;
use Illuminate\Support\Facades\DB;

/**
 * Scores an offer against a job seeker (section 9.3).
 *
 * The weights are read from the database on every call, never hardcoded:
 * an administrator may change them, and the total must stay at 100 for a
 * score to mean what the interface says it means.
 */
class MatchingService
{
    /** @return array{score: int, detail: array<string, int>} */
    public function score(JobSeeker $seeker, JobOffer $offer): array
    {
        $weights = DB::table('matching_weights')->pluck('poids', 'critere');

        $points = [
            'competences' => $this->competences($seeker, $offer, (int) ($weights['competences'] ?? 0)),
            'experience' => $this->experience($seeker, $offer, (int) ($weights['experience'] ?? 0)),
            'localisation' => $this->localisation($seeker, $offer, (int) ($weights['localisation'] ?? 0)),
            'diplome' => $this->diplome($seeker, $offer, (int) ($weights['diplome'] ?? 0)),
            'disponibilite' => $this->disponibilite($seeker, (int) ($weights['disponibilite'] ?? 0)),
        ];

        // Each criterion carries what it scored and what it was worth.
        // The points alone do not say whether 7 out of a possible 15 is
        // a near miss or a failure, and the screens read both.
        $detail = [];
        foreach ($points as $criterion => $obtenu) {
            $detail[$criterion] = [
                'obtenu' => $obtenu,
                'total' => (int) ($weights[$criterion] ?? 0),
            ];
        }

        return ['score' => array_sum($points), 'detail' => $detail];
    }

    /** Shared skills, as a proportion of what the offer asks for. */
    private function competences(JobSeeker $seeker, JobOffer $offer, int $weight): int
    {
        $required = $offer->skills->pluck('nom');

        if ($required->isEmpty()) {
            // Nothing asked for cannot be unmet; award the criterion rather
            // than penalising an offer that named no skills.
            return $weight;
        }

        $held = DB::table('cv_skills')
            ->where('job_seeker_id', $seeker->id)
            ->pluck('nom');

        $shared = $required->intersect($held)->count();

        return (int) round($weight * $shared / $required->count());
    }

    /** Full marks at or above what the offer asks, less below it. */
    private function experience(JobSeeker $seeker, JobOffer $offer, int $weight): int
    {
        $rank = ['debutant' => 1, '1_3_ans' => 2, '3_5_ans' => 3, 'plus_5_ans' => 4];

        $held = $rank[$seeker->experience] ?? 1;
        $asked = $rank[$offer->experience] ?? 1;

        if ($held >= $asked) {
            return $weight;
        }

        return (int) round($weight * $held / $asked);
    }

    /** The same region, or half for anywhere else. */
    private function localisation(JobSeeker $seeker, JobOffer $offer, int $weight): int
    {
        return $seeker->region_id === $offer->region_id
            ? $weight
            : (int) round($weight / 2);
    }

    /** Compared by the levels' own ranking, which is why they carry one. */
    private function diplome(JobSeeker $seeker, JobOffer $offer, int $weight): int
    {
        $levels = DB::table('qualification_levels')->pluck('rang', 'id');

        $held = (int) ($levels[$seeker->qualification_level_id] ?? 0);
        $asked = (int) ($levels[$offer->qualification_level_id] ?? 0);

        if ($asked === 0 || $held >= $asked) {
            return $weight;
        }

        return (int) round($weight * $held / $asked);
    }

    /** Sooner is better; the offer does not state when it needs someone. */
    private function disponibilite(JobSeeker $seeker, int $weight): int
    {
        return match ($seeker->disponibilite) {
            'immediate' => $weight,
            'sous_1_mois' => (int) round($weight * 0.7),
            'sous_3_mois' => (int) round($weight * 0.4),
            default => (int) round($weight * 0.5),
        };
    }
}
