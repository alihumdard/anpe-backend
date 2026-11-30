<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Shapes a job seeker as the frontend's JobSeeker type expects it.
 *
 * `sexe` is stored as M or F but the interface uses the written words, so the
 * translation happens here rather than in the client.
 *
 * @mixin \App\Models\JobSeeker
 */
class JobSeekerResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $user = $this->user;
        $parts = preg_split('/\s+/', trim((string) $user?->name)) ?: [];

        return [
            'id' => $this->identifiant_anpe,
            'prenom' => $parts[0] ?? '',
            'nom' => count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : '',
            'nin' => $this->nin ?? '',
            'date_naissance' => $this->date_naissance?->toDateString(),
            'sexe' => $this->sexe === 'F' ? 'feminin' : 'masculin',
            'email' => $user?->email ?? '',
            'telephone' => $user?->telephone ?? '',
            'region_code' => $this->region?->code,
            'metier' => $this->metier ?? '',
            'secteur' => $this->sector?->code,
            'niveau_etudes' => $this->qualificationLevel?->code,
            'experience' => $this->experience,
            'statut' => $user?->statut,
            'completude' => (int) $this->completude,
            'profil_resume' => $this->profil_resume ?? '',
            'disponibilite' => $this->disponibilite ?? '',
            'date_inscription' => $this->created_at?->toIso8601String(),
            // The CV sections are loaded only on the detail view; a listing
            // of 60 profiles has no use for them.
            'experiences' => $this->whenLoaded('experiences', fn () => $this->experiences, []),
            'formations' => $this->whenLoaded('educations', fn () => $this->educations, []),
            'competences' => $this->whenLoaded('cvSkills', fn () => $this->cvSkills, []),
            'langues' => $this->whenLoaded('languages', fn () => $this->languages, []),
            'documents' => $this->whenLoaded('documents', fn () => $this->documents, []),
        ];
    }
}
