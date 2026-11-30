<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ApplicationResource;
use App\Http\Resources\JobOfferResource;
use App\Http\Resources\JobSeekerResource;
use App\Models\Application;
use App\Models\JobOffer;
use App\Models\JobSeeker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Job seekers, and the signed-in seeker's own profile and dashboard. */
class JobSeekerController extends Controller
{
    private const SORTABLE = ['created_at', 'completude', 'metier'];

    private const RELATIONS = ['user', 'region', 'sector', 'qualificationLevel'];

    public function index(Request $request): JsonResponse
    {
        $query = JobSeeker::with(self::RELATIONS);

        $user = $request->user();
        if ($user?->region_id !== null) {
            $query->where('region_id', $user->region_id);
        }

        $filters = $request->input('filter', []);

        if (! empty($filters['statut'])) {
            $query->whereHas('user', fn ($q) => $q->whereIn('statut', (array) $filters['statut']));
        }

        foreach (['secteur' => 'sectors', 'region_code' => 'regions',
            'niveau_etudes' => 'qualification_levels'] as $key => $table) {
            if (! empty($filters[$key])) {
                $column = match ($key) {
                    'secteur' => 'sector_id',
                    'region_code' => 'region_id',
                    default => 'qualification_level_id',
                };
                $query->whereIn($column, DB::table($table)
                    ->whereIn('code', (array) $filters[$key])->pluck('id'));
            }
        }

        if ($search = $request->string('search')->trim()->value()) {
            $query->where(function ($inner) use ($search) {
                $inner->where('identifiant_anpe', 'ilike', "%{$search}%")
                    ->orWhere('metier', 'ilike', "%{$search}%")
                    ->orWhereHas('user', fn ($q) => $q->where('name', 'ilike', "%{$search}%"));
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

        return response()->json(
            JobSeekerResource::collection(
                $query->orderBy($column, $direction)->paginate($perPage)->withQueryString()
            )->response()->getData(true)
        );
    }

    public function show(string $identifier): JsonResponse
    {
        $seeker = JobSeeker::with(self::RELATIONS)
            ->where('identifiant_anpe', $identifier)
            ->firstOrFail();

        return response()->json(['data' => new JobSeekerResource($seeker)]);
    }

    /** The signed-in seeker's own profile. */
    public function me(Request $request): JsonResponse
    {
        $seeker = JobSeeker::with(self::RELATIONS)
            ->where('user_id', $request->user()?->id)
            ->firstOrFail();

        return response()->json(['data' => new JobSeekerResource($seeker)]);
    }

    /** S07 — the seeker's dashboard. */
    public function dashboard(string $identifier): JsonResponse
    {
        $seeker = JobSeeker::where('identifiant_anpe', $identifier)->firstOrFail();

        $applications = Application::where('job_seeker_id', $seeker->id);

        $recommended = JobOffer::with([
            'employer.sector', 'sector', 'region', 'contractType',
            'qualificationLevel', 'skills',
        ])
            ->withCount('applications')
            ->published()
            ->where('sector_id', $seeker->sector_id)
            ->orderByDesc('date_publication')
            ->limit(5)
            ->get();

        $latest = Application::with([
            'jobOffer.employer.sector', 'jobOffer.contractType',
            'jobSeeker.user', 'jobSeeker.region',
        ])
            ->where('job_seeker_id', $seeker->id)
            ->orderByDesc('date_candidature')
            ->limit(5)
            ->get();

        return response()->json([
            'data' => [
                'candidatures_envoyees' => (clone $applications)->count(),
                'en_cours' => (clone $applications)
                    ->whereIn('statut', ['recue', 'en_examen', 'preselectionnee'])->count(),
                'entretiens' => (clone $applications)->whereNotNull('entretien_at')->count(),
                'offres_recommandees' => $recommended->count(),
                'dernieres_candidatures' => ApplicationResource::collection($latest)->resolve(),
                'offres' => JobOfferResource::collection($recommended)->resolve(),
            ],
        ]);
    }
}
