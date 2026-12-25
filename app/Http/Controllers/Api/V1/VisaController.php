<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\VisaApplicationResource;
use App\Models\VisaApplication;
use App\Models\VisaWorkflowStep;
use App\Services\ActivityLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Work visa files (section 9.5).
 *
 * The circuit is read from the database, never hardcoded: an administrator
 * may change its steps, their actors and their time limits, and this must
 * follow them.
 */
class VisaController extends Controller
{
    private const RELATIONS = [
        'employer.sector', 'currentStep', 'documents',
        'actions.actor', 'actions.step',
    ];

    public function index(Request $request): JsonResponse
    {
        $query = VisaApplication::with(self::RELATIONS);

        // An employer sees only their own files.
        $employerId = DB::table('employer_users')
            ->where('user_id', $request->user()?->id)
            ->value('employer_id');

        if ($employerId !== null) {
            $query->where('employer_id', $employerId);
        }

        if ($search = $request->string('search')->trim()->value()) {
            $query->where(function ($inner) use ($search) {
                $inner->where('reference', 'ilike', "%{$search}%")
                    ->orWhere('travailleur_nom', 'ilike', "%{$search}%")
                    ->orWhere('travailleur_prenom', 'ilike', "%{$search}%")
                    ->orWhere('poste', 'ilike', "%{$search}%");
            });
        }

        $filters = $request->input('filter', []);

        if (! empty($filters['statut'])) {
            $query->whereIn('statut', (array) $filters['statut']);
        }

        if (! empty($filters['etape'])) {
            $query->whereIn('etape_courante_id', VisaWorkflowStep::whereIn('code', (array) $filters['etape'])->pluck('id'));
        }

        $perPage = min(max((int) $request->integer('per_page', 10), 1), 100);

        return response()->json(
            VisaApplicationResource::collection(
                $query->orderByDesc('date_depot')->paginate($perPage)->withQueryString()
            )->response()->getData(true)
        );
    }

    public function show(string $reference): JsonResponse
    {
        $file = VisaApplication::with(self::RELATIONS)
            ->where('reference', $reference)
            ->firstOrFail();

        return response()->json(['data' => new VisaApplicationResource($file)]);
    }

    /** An employer lodges a file; it enters the circuit at the first step. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'travailleur.nom' => ['required', 'string', 'max:120'],
            'travailleur.prenom' => ['required', 'string', 'max:120'],
            'travailleur.nationalite' => ['required', 'string', 'max:64'],
            'travailleur.date_naissance' => ['required', 'date', 'before:today'],
            'travailleur.passeport' => ['required', 'string', 'max:64'],
            'poste' => ['required', 'string', 'max:255'],
            'type_contrat' => ['required', 'string', 'max:32'],
            'duree_mois' => ['required', 'integer', 'min:1', 'max:120'],
        ]);

        $employerId = DB::table('employer_users')
            ->where('user_id', $request->user()?->id)
            ->value('employer_id');

        abort_if($employerId === null, 403, 'Aucune entreprise rattachee a ce compte.');

        $first = VisaWorkflowStep::orderBy('ordre')->first();

        // The expected reply date is the circuit's own total, so changing a
        // step's time limit changes what applicants are promised.
        $total = (int) VisaWorkflowStep::sum('delai_jours');

        $file = VisaApplication::create([
            'reference' => $this->nextReference(),
            'employer_id' => $employerId,
            'travailleur_nom' => $data['travailleur']['nom'],
            'travailleur_prenom' => $data['travailleur']['prenom'],
            'nationalite' => $data['travailleur']['nationalite'],
            'date_naissance' => $data['travailleur']['date_naissance'],
            'passeport' => $data['travailleur']['passeport'],
            'poste' => $data['poste'],
            'type_contrat' => $data['type_contrat'],
            'duree_mois' => $data['duree_mois'],
            'statut' => 'en_cours',
            'etape_courante_id' => $first?->id,
            'date_depot' => now(),
            'date_reponse_attendue' => now()->addWeekdays($total)->toDateString(),
        ]);

        return response()->json(
            ['data' => new VisaApplicationResource($file->load(self::RELATIONS))],
            201,
        );
    }

    /**
     * Records an action on the current step and advances the file.
     *
     * Append-only: an action is never rewritten, so a correction is a new
     * action. Refusing or asking for more requires a reason.
     */
    public function act(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:valider,rejeter,demander_complement'],
            'commentaire' => [
                'required_unless:action,valider',
                'nullable', 'string', 'max:1000',
            ],
        ]);

        $file = VisaApplication::with('currentStep')->where('reference', $reference)->firstOrFail();
        $step = $file->currentStep;

        abort_if($step === null, 422, 'Ce dossier n a plus d etape en cours.');

        // Only the role the step belongs to may act on it. Without this any
        // signed-in account could drive the whole circuit: an agent could
        // record the ministry's opinion, and a job seeker could approve a
        // visa outright. An administrator stands in for any of them.
        $role = $request->user()?->role;
        $owner = $step->acteur;

        abort_if(
            $role !== 'administrateur'
                && $owner !== 'plateforme'
                && $role !== $owner,
            403,
            "Cette etape releve d'un autre acteur.",
        );

        $etat = match ($data['action']) {
            'valider' => 'termine',
            'rejeter' => 'rejete',
            default => 'complement_demande',
        };

        DB::transaction(function () use ($file, $step, $data, $etat, $request) {
            DB::table('visa_step_actions')->insert([
                'visa_application_id' => $file->id,
                'visa_workflow_step_id' => $step->id,
                'etat' => $etat,
                'action' => $data['action'],
                'acteur_id' => $request->user()?->id,
                'commentaire' => $data['commentaire'] ?? null,
                'effectue_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if ($data['action'] === 'valider') {
                $next = VisaWorkflowStep::where('ordre', '>', $step->ordre)
                    ->orderBy('ordre')
                    ->first();

                // Steps the platform performs carry no decision for anyone
                // to make, so the file passes through them rather than
                // waiting on an actor who will never come.
                while ($next !== null && $next->automatique) {
                    DB::table('visa_step_actions')->insert([
                        'visa_application_id' => $file->id,
                        'visa_workflow_step_id' => $next->id,
                        'etat' => 'termine',
                        'action' => 'valider',
                        'acteur_id' => null,
                        'commentaire' => null,
                        'effectue_at' => now(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    $next = VisaWorkflowStep::where('ordre', '>', $next->ordre)
                        ->orderBy('ordre')
                        ->first();
                }

                $file->update([
                    'etape_courante_id' => $next?->id,
                    // No next step means the circuit is complete.
                    'statut' => $next === null ? 'accorde' : 'en_cours',
                ]);
            } else {
                $file->update([
                    'statut' => $data['action'] === 'rejeter' ? 'rejete' : 'complement_demande',
                ]);
            }

            // §10 counts visa files handled per agent.
            ActivityLog::record(
                $request,
                ActivityLog::VISA_HANDLING,
                'Dossier de visa : ' . $data['action'],
                $file->reference . ' / ' . $step->libelle,
            );

            DB::table('audit_logs')->insert([
                'user_id' => $request->user()?->id,
                'utilisateur' => $request->user()?->name,
                'role' => $request->user()?->role,
                'action' => 'visa.' . $data['action'],
                'module' => 'visas',
                'entite' => $file->reference,
                'valeurs_avant' => json_encode(['etape' => $step->code]),
                'valeurs_apres' => json_encode([
                    'etat' => $etat,
                    'motif' => $data['commentaire'] ?? null,
                ]),
                'adresse_ip' => $request->ip(),
                'criticite' => $data['action'] === 'rejeter' ? 'elevee' : 'moyenne',
                'effectue_at' => now(),
                'created_at' => now(),
            ]);
        });

        return response()->json([
            'data' => new VisaApplicationResource($file->fresh(self::RELATIONS)),
        ]);
    }

    private function nextReference(): string
    {
        $year = now()->year;
        $stem = sprintf('VT-%d-', $year);

        // The highest number already issued, not how many rows there are:
        // counting repeats a reference as soon as one file is deleted, and
        // the column is unique, so the next deposit would be refused.
        $highest = VisaApplication::where('reference', 'like', $stem.'%')
            ->max('reference');

        $next = $highest === null
            ? 1
            : ((int) substr($highest, strlen($stem))) + 1;

        return $stem.sprintf('%05d', $next);
    }
}
