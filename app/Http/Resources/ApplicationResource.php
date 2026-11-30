<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Shapes an application as the frontend's Application type expects it.
 *
 * The whole course of the application travels with it, because an agent
 * explaining a decision to a job seeker needs to see every step, not just the
 * current one.
 *
 * @mixin \App\Models\Application
 */
class ApplicationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $offer = $this->jobOffer;
        $seeker = $this->jobSeeker;

        return [
            'id' => $this->reference,
            'offre' => [
                'id' => $offer?->reference,
                'intitule' => $offer?->intitule,
                'employeur' => [
                    'id' => $offer?->employer?->identifiant_employeur ?? '',
                    'raison_sociale' => $offer?->employer?->raison_sociale ?? '',
                    'secteur' => $offer?->employer?->sector?->code,
                ],
                'lieu' => $offer?->lieu,
                'type_contrat' => $offer?->contractType?->code,
                'salaire_min' => $offer?->salaire_min,
                'salaire_max' => $offer?->salaire_max,
            ],
            'demandeur' => [
                'id' => $seeker?->identifiant_anpe,
                'nom' => $this->seekerPart($seeker?->user?->name, 1),
                'prenom' => $this->seekerPart($seeker?->user?->name, 0),
                'metier' => $seeker?->metier,
                'region_code' => $seeker?->region?->code,
            ],
            'statut' => $this->statut,
            'score' => (int) ($this->score ?? 0),
            'score_detail' => $this->score_detail ?? [],
            'date_candidature' => $this->date_candidature?->toIso8601String(),
            'date_mise_a_jour' => $this->updated_at?->toIso8601String(),
            'entretien' => $this->entretien_at ? [
                'date' => $this->entretien_at->toIso8601String(),
                'lieu' => $this->entretien_lieu,
                'type' => $this->entretien_type,
            ] : null,
            'historique' => $this->whenLoaded('history', fn () => $this->history
                ->sortBy('created_at')
                ->values()
                ->map(fn ($event) => [
                    'id' => (string) $event->id,
                    'statut' => $event->statut,
                    'date' => $event->created_at?->toIso8601String(),
                    'auteur' => $event->author?->name ?? 'Systeme',
                    'commentaire' => $event->commentaire,
                ])->all(), []),
        ];
    }

    /** The account holds one name; the interface shows given name and surname. */
    private function seekerPart(?string $name, int $index): string
    {
        if ($name === null) {
            return '';
        }

        $parts = preg_split('/\s+/', trim($name)) ?: [];

        if ($index === 0) {
            return $parts[0] ?? '';
        }

        return count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : '';
    }
}
