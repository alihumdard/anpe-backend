<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Shapes a job offer exactly as the frontend's JobOffer type expects it.
 *
 * Two deliberate choices:
 *  - `id` is the public reference, not the database key, because that is what
 *    appears in the interface and in printed documents.
 *  - relations are emitted as codes, not ids, so the client never has to
 *    resolve a foreign key to show a label.
 *
 * @mixin \App\Models\JobOffer
 */
class JobOfferResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->reference,
            'intitule' => $this->intitule,
            'employeur' => [
                'id' => $this->employer?->identifiant_employeur ?? '',
                'raison_sociale' => $this->employer?->raison_sociale ?? '',
                'secteur' => $this->employer?->sector?->code,
            ],
            'secteur' => $this->sector?->code,
            'region_code' => $this->region?->code,
            // `lieu` is optional and the publish form does not collect
            // it, so an offer with none showed a location icon and nothing
            // beside it. The region is where the post is, failing that.
            'lieu' => $this->lieu ?: $this->region?->nom,
            'type_contrat' => $this->contractType?->code,
            'nombre_postes' => (int) $this->nombre_postes,
            'salaire_min' => $this->salaire_min,
            'salaire_max' => $this->salaire_max,
            'niveau_etudes' => $this->qualificationLevel?->code,
            'experience' => $this->experience,
            'competences_requises' => $this->whenLoaded(
                'skills',
                fn () => $this->skills->pluck('nom')->all(),
                [],
            ),
            'description' => $this->description,
            'missions' => $this->missions ?? [],
            'profil_recherche' => $this->profil_recherche ?? [],
            'statut' => $this->statut,
            // withCount('applications') supplies this; the fallback keeps the
            // field present when a caller did not ask for the count.
            'nb_candidatures' => (int) ($this->applications_count ?? 0),
            'date_publication' => $this->date_publication?->toIso8601String(),
            'date_limite' => $this->date_limite?->toDateString(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
