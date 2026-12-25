<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Employer;
use App\Models\JobOffer;
use App\Models\JobSeeker;
use App\Services\ActivityLog;
use App\Services\CardIssuer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The counsellor's validation queue (S17).
 *
 * Three kinds of pending item -- job seekers, employers and offers -- arrive
 * as one list, because a counsellor works through a single queue rather than
 * three screens.
 */
class ValidationController extends Controller
{
    public function __construct(private readonly CardIssuer $cards) {}

    public function index(Request $request): JsonResponse
    {
        $regionId = $request->user()?->region_id;
        $type = $request->input('filter.type');

        $items = collect();

        if (! $type || $type === 'demandeur') {
            $items = $items->concat($this->seekers($regionId));
        }

        if (! $type || $type === 'employeur') {
            $items = $items->concat($this->employers($regionId));
        }

        if (! $type || $type === 'offre') {
            $items = $items->concat($this->offers($regionId));
        }

        // Longest wait first: the queue is worked oldest to newest.
        $items = $items->sortByDesc('attente_jours')->values();

        $perPage = min(max((int) $request->integer('per_page', 10), 1), 100);
        $page = max((int) $request->integer('page', 1), 1);

        return response()->json([
            'data' => $items->forPage($page, $perPage)->values()->all(),
            'links' => ['first' => null, 'last' => null, 'prev' => null, 'next' => null],
            'meta' => [
                'current_page' => $page,
                'from' => $items->isEmpty() ? null : (($page - 1) * $perPage) + 1,
                'last_page' => max((int) ceil($items->count() / $perPage), 1),
                'path' => $request->url(),
                'per_page' => $perPage,
                'to' => min($page * $perPage, $items->count()) ?: null,
                'total' => $items->count(),
            ],
        ]);
    }

    /** Counts for the tabs above the queue. */
    public function counts(Request $request): JsonResponse
    {
        $regionId = $request->user()?->region_id;

        return response()->json([
            'data' => [
                'demandeur' => $this->seekers($regionId)->count(),
                'employeur' => $this->employers($regionId)->count(),
                'offre' => $this->offers($regionId)->count(),
            ],
        ]);
    }

    /** Validate or refuse. A refusal must say why. */
    public function decide(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'decision' => ['required', 'in:valide,rejete'],
            'motif' => ['required_if:decision,rejete', 'nullable', 'string', 'max:1000'],
        ]);

        $statut = $data['decision'] === 'valide' ? 'valide' : 'rejete';

        $model = match (true) {
            str_starts_with($reference, 'OE-') => JobOffer::where('reference', $reference)->first(),
            str_starts_with($reference, 'EMP-') => Employer::where('identifiant_employeur', $reference)->first(),
            default => JobSeeker::where('identifiant_anpe', $reference)->first(),
        };

        abort_if($model === null, 404, 'Element introuvable.');

        $before = $model->statut ?? null;

        // §6.1 puts confirming the address before validating the account,
        // in that order: accepting a file whose holder never proved the
        // address would leave an account nobody can be reached at.
        // Refusing one is allowed — that is how a bad file is cleared.
        if ($statut === 'valide' && $model instanceof JobSeeker) {
            abort_if(
                $model->user?->email_verified_at === null,
                422,
                "L'adresse e-mail de ce compte n'a pas encore ete confirmee.",
            );
        }

        if ($model instanceof JobOffer) {
            $model->update([
                'statut' => $statut === 'valide' ? 'publiee' : 'rejetee',
                'valide_par' => $request->user()?->id,
                'date_publication' => $statut === 'valide' ? now() : null,
            ]);
        } elseif ($model instanceof Employer) {
            $model->update(['statut' => $statut]);
        } else {
            $model->user?->update(['statut' => $statut]);

            // §9.4: validating a seeker's account is what creates
            // their ANPE identifier and signed QR card. It had been
            // left to a button on the seeker's own screen, so a
            // validated file carried no card until its holder
            // thought to ask for one.
            if ($statut === 'valide') {
                $this->cards->issue($model->fresh('user'), $request->user(), $request->ip());
            }
        }

        // §10 counts a conseiller's day by what they ruled on. An offer
        // and an account are counted apart, because the supervision
        // dashboard reports them as separate figures.
        ActivityLog::record(
            $request,
            $model instanceof JobOffer
                ? ActivityLog::OFFER_VALIDATION
                : ActivityLog::ACCOUNT_VALIDATION,
            $statut === 'valide' ? 'Validation acceptee' : 'Validation refusee',
            $reference,
        );

        DB::table('audit_logs')->insert([
            'user_id' => $request->user()?->id,
            'utilisateur' => $request->user()?->name,
            'role' => $request->user()?->role,
            'action' => 'validation.' . $data['decision'],
            'module' => 'validation',
            'entite' => $reference,
            'valeurs_avant' => json_encode(['statut' => $before]),
            'valeurs_apres' => json_encode([
                'statut' => $statut,
                'motif' => $data['motif'] ?? null,
            ]),
            'adresse_ip' => $request->ip(),
            'criticite' => $data['decision'] === 'rejete' ? 'moyenne' : 'faible',
            'effectue_at' => now(),
            'created_at' => now(),
        ]);

        return response()->json([
            'data' => ['reference' => $reference, 'statut' => $statut],
        ]);
    }

    // ------------------------------------------------------------- queues

    private function seekers(?int $regionId)
    {
        return JobSeeker::with(['user', 'region', 'documents'])
            ->whereHas('user', fn ($q) => $q->where('statut', 'en_attente'))
            ->when($regionId, fn ($q) => $q->where('region_id', $regionId))
            ->get()
            ->map(fn ($seeker) => [
                'id' => $seeker->identifiant_anpe,
                'type' => 'demandeur',
                'libelle' => $seeker->user?->name ?? '',
                'reference' => $seeker->identifiant_anpe,
                'region_code' => $seeker->region?->code,
                'date_demande' => $seeker->created_at?->toIso8601String(),
                'attente_jours' => (int) $seeker->created_at?->diffInDays(now()),
                'email_confirme' => $seeker->user?->email_verified_at !== null,
                // The papers the counsellor is deciding on. They were an
                // empty array, so the panel's documents section never
                // appeared and nobody could rule on a filed document at
                // all.
                'documents' => $seeker->documents
                    ->map(fn ($document) => [
                        'id' => (string) $document->id,
                        'type' => $document->type,
                        'fichier' => $document->fichier,
                        'statut' => $document->statut,
                        'motif' => $document->motif,
                    ])
                    ->values()
                    ->all(),
            ]);
    }

    private function employers(?int $regionId)
    {
        return Employer::with('region')
            ->where('statut', 'en_attente')
            ->when($regionId, fn ($q) => $q->where('region_id', $regionId))
            ->get()
            ->map(fn ($employer) => [
                'id' => $employer->identifiant_employeur,
                'type' => 'employeur',
                'libelle' => $employer->raison_sociale,
                'reference' => $employer->identifiant_employeur,
                'region_code' => $employer->region?->code,
                'date_demande' => $employer->created_at?->toIso8601String(),
                'attente_jours' => (int) $employer->created_at?->diffInDays(now()),
                'documents' => [],
            ]);
    }

    private function offers(?int $regionId)
    {
        return JobOffer::with(['region', 'employer'])
            ->where('statut', 'en_attente')
            ->when($regionId, fn ($q) => $q->where('region_id', $regionId))
            ->get()
            ->map(fn ($offer) => [
                'id' => $offer->reference,
                'type' => 'offre',
                'libelle' => $offer->intitule,
                'reference' => $offer->reference,
                'region_code' => $offer->region?->code,
                'date_demande' => $offer->created_at?->toIso8601String(),
                'attente_jours' => (int) $offer->created_at?->diffInDays(now()),
                'documents' => [],
            ]);
    }
}
