<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ApplicationResource;
use App\Http\Resources\JobOfferResource;
use App\Models\Application;
use App\Models\Employer;
use App\Models\JobOffer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Employers, their team accounts and their dashboard. */
class EmployerController extends Controller
{

    private const SORTABLE = ['created_at', 'raison_sociale'];

    /**
     * Mockup 04 — the employer accounts a staff member may see.
     *
     * Scoped by region the same way the job seeker listing is: an agent
     * attached to a region sees only that region's companies.
     */
    public function index(Request $request): JsonResponse
    {
        $query = Employer::with(['region', 'sector'])->withCount('offers');

        $user = $request->user();
        if ($user?->region_id !== null) {
            $query->where('region_id', $user->region_id);
        }

        $filters = $request->input('filter', []);

        if (! empty($filters['statut'])) {
            $query->whereIn('statut', (array) $filters['statut']);
        }

        foreach (['secteur' => ['sectors', 'sector_id'],
            'region_code' => ['regions', 'region_id']] as $key => [$table, $column]) {
            if (! empty($filters[$key])) {
                $query->whereIn($column, DB::table($table)
                    ->whereIn('code', (array) $filters[$key])->pluck('id'));
            }
        }

        if ($search = $request->string('search')->trim()->value()) {
            $query->where(function ($inner) use ($search) {
                $inner->where('raison_sociale', 'ilike', "%{$search}%")
                    ->orWhere('identifiant_employeur', 'ilike', "%{$search}%");
            });
        }

        $sort = $request->string('sort')->value() ?: '-created_at';
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $column = ltrim($sort, '-');

        if (! in_array($column, self::SORTABLE, true)) {
            $column = 'created_at';
            $direction = 'desc';
        }

        $perPage = min(max((int) $request->integer('per_page', 10), 1), 100);
        $page = $query->orderBy($column, $direction)->paginate($perPage)->withQueryString();

        return response()->json([
            'data' => collect($page->items())
                ->map(fn (Employer $e) => $this->present($e) + ['offres' => $e->offers_count])
                ->all(),
            'links' => [
                'first' => $page->url(1),
                'last' => $page->url($page->lastPage()),
                'prev' => $page->previousPageUrl(),
                'next' => $page->nextPageUrl(),
            ],
            'meta' => [
                'current_page' => $page->currentPage(),
                'from' => $page->firstItem(),
                'last_page' => $page->lastPage(),
                'path' => $page->path(),
                'per_page' => $page->perPage(),
                'to' => $page->lastItem(),
                'total' => $page->total(),
            ],
        ]);
    }

    /** The employer the signed-in user belongs to. */
    public function me(Request $request): JsonResponse
    {
        $employerId = DB::table('employer_users')
            ->where('user_id', $request->user()?->id)
            ->value('employer_id');

        abort_if($employerId === null, 404, 'Aucune entreprise rattachee a ce compte.');

        return response()->json(['data' => $this->present(
            Employer::with(['region', 'sector'])->findOrFail($employerId)
        )]);
    }

    /** The accounts attached to this company (S13). */
    public function users(string $identifier): JsonResponse
    {
        $employer = Employer::where('identifiant_employeur', $identifier)->firstOrFail();

        $rows = DB::table('employer_users')
            ->join('users', 'users.id', '=', 'employer_users.user_id')
            ->where('employer_users.employer_id', $employer->id)
            ->get([
                'users.id', 'users.name', 'users.email', 'users.statut',
                'employer_users.role_entreprise',
            ]);

        return response()->json([
            'data' => $rows->map(function ($row) {
                $parts = preg_split('/\s+/', trim((string) $row->name)) ?: [];

                return [
                    'id' => (string) $row->id,
                    'prenom' => $parts[0] ?? '',
                    'nom' => count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : '',
                    'email' => $row->email,
                    'role' => $row->role_entreprise,
                    'statut' => $row->statut,
                ];
            })->all(),
        ]);
    }

    /** S12 — the employer's dashboard. */
    public function dashboard(string $identifier): JsonResponse
    {
        $employer = Employer::where('identifiant_employeur', $identifier)->firstOrFail();

        $offerIds = JobOffer::where('employer_id', $employer->id)->pluck('id');

        $offers = JobOffer::with([
            'employer.sector', 'sector', 'region', 'contractType',
            'qualificationLevel', 'skills',
        ])
            ->withCount('applications')
            ->where('employer_id', $employer->id)
            ->orderByDesc('created_at')
            ->limit(5)
            ->get();

        // The strongest candidates across this employer's offers.
        $best = Application::with([
            'jobOffer.employer.sector', 'jobOffer.contractType',
            'jobSeeker.user', 'jobSeeker.region',
        ])
            ->whereIn('job_offer_id', $offerIds)
            ->orderByDesc('score')
            ->limit(5)
            ->get();

        return response()->json([
            'data' => [
                'offres_actives' => JobOffer::where('employer_id', $employer->id)
                    ->where('statut', 'publiee')->count(),
                'candidatures_recues' => Application::whereIn('job_offer_id', $offerIds)->count(),
                'recrutements' => Application::whereIn('job_offer_id', $offerIds)
                    ->where('statut', 'retenue')->count(),
                'dossiers_visa' => DB::table('visa_applications')
                    ->where('employer_id', $employer->id)->count(),
                'offres' => JobOfferResource::collection($offers)->resolve(),
                'meilleurs_candidats' => ApplicationResource::collection($best)->resolve(),
                'visas' => [],
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function present(Employer $employer): array
    {
        return [
            'id' => $employer->identifiant_employeur,
            'raison_sociale' => $employer->raison_sociale,
            'rccm' => $employer->rccm,
            'nif' => $employer->nif,
            'secteur' => $employer->sector?->code,
            'region_code' => $employer->region?->code,
            'adresse' => $employer->adresse,
            'telephone' => $employer->telephone,
            'site_web' => $employer->site_web,
            'statut' => $employer->statut,
            'date_inscription' => $employer->created_at?->toIso8601String(),
        ];
    }
}
