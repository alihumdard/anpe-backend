<?php

namespace App\Http\Resources;

use App\Models\VisaWorkflowStep;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A visa file, shaped as the tracking screen reads it.
 *
 * Every step of the configured circuit is listed, not only those already
 * taken: the screen draws the whole path and marks where the file stands,
 * so a step with no action yet is "a venir" rather than absent.
 *
 * @mixin \App\Models\VisaApplication
 */
class VisaApplicationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $actions = $this->whenLoaded('actions', fn () => $this->actions->keyBy('visa_workflow_step_id'), collect());
        $circuit = VisaWorkflowStep::orderBy('ordre')->get();
        $current = $this->currentStep;

        return [
            'id' => $this->reference,
            'travailleur' => [
                'nom' => $this->travailleur_nom,
                'prenom' => $this->travailleur_prenom,
                'nationalite' => $this->nationalite,
                'date_naissance' => $this->date_naissance?->toDateString(),
                'passeport' => $this->passeport,
            ],
            'employeur' => [
                'id' => $this->employer?->identifiant_employeur ?? '',
                'raison_sociale' => $this->employer?->raison_sociale ?? '',
                'secteur' => $this->employer?->sector?->code,
            ],
            'poste' => $this->poste,
            'type_contrat' => $this->type_contrat,
            'duree_mois' => (int) $this->duree_mois,
            'statut' => $this->statut,
            'etape_courante' => $current?->code,
            'date_depot' => $this->date_depot?->toIso8601String(),
            'date_reponse_attendue' => $this->date_reponse_attendue?->toDateString(),

            'etapes' => $circuit->map(function (VisaWorkflowStep $step) use ($actions, $current) {
                $action = $actions->get($step->id);

                return [
                    'key' => $step->code,
                    // A step with no action yet is either behind the file,
                    // the one it is waiting at, or still ahead. Without the
                    // middle case the step a file actually sits on was
                    // reported as "a_venir", so a freshly lodged file showed
                    // seven steps and none of them started.
                    'etat' => $action?->etat ?? match (true) {
                        $current === null => 'a_venir',
                        $step->ordre < $current->ordre => 'termine',
                        $step->ordre === $current->ordre => 'en_cours',
                        default => 'a_venir',
                    },
                    'date' => $action?->effectue_at?->toIso8601String(),
                    'commentaire' => $action?->commentaire,
                    'sla_jours' => $step->delai_jours,
                ];
            }),

            'documents' => $this->whenLoaded('documents', fn () => $this->documents->map(fn ($document) => [
                'id' => (string) $document->id,
                'type' => $document->type,
                'fichier' => $document->fichier,
                'statut' => $document->statut,
                'date_ajout' => $document->created_at?->toIso8601String(),
            ]), []),

            // The comments are the actions that carried one, in order.
            'commentaires' => $this->whenLoaded('actions', fn () => $this->actions
                ->filter(fn ($action) => filled($action->commentaire))
                ->sortBy('effectue_at')
                ->values()
                ->map(fn ($action) => [
                    'id' => (string) $action->id,
                    'auteur' => $action->actor?->name ?? 'Systeme',
                    'role' => $action->actor?->role ?? 'plateforme',
                    'date' => $action->effectue_at?->toIso8601String(),
                    'message' => $action->commentaire,
                ]), []),
        ];
    }
}
