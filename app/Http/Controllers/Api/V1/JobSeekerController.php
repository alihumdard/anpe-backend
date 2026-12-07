<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ApplicationResource;
use App\Http\Resources\JobOfferResource;
use App\Http\Resources\JobSeekerResource;
use App\Models\Application;
use App\Models\JobOffer;
use App\Models\JobSeeker;
use App\Services\MatchingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Job seekers, and the signed-in seeker's own profile and dashboard. */
class JobSeekerController extends Controller
{
    private const SORTABLE = ['created_at', 'completude', 'metier'];

    private const RELATIONS = ['user', 'region', 'sector', 'qualificationLevel'];

    /**
     * The CV sections, loaded only where a whole profile is returned.
     *
     * The resource maps them through `whenLoaded`, so leaving them out of a
     * listing keeps that query cheap while a single profile still carries
     * its CV.
     */
    private const CV_RELATIONS = ['experiences', 'educations', 'cvSkills', 'languages'];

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
        $seeker = JobSeeker::with([...self::RELATIONS, ...self::CV_RELATIONS])
            ->where('identifiant_anpe', $identifier)
            ->firstOrFail();

        return response()->json(['data' => new JobSeekerResource($seeker)]);
    }

    /** The signed-in seeker's own profile. */
    public function me(Request $request): JsonResponse
    {
        $seeker = JobSeeker::with([...self::RELATIONS, ...self::CV_RELATIONS])
            ->where('user_id', $request->user()?->id)
            ->firstOrFail();

        return response()->json(['data' => new JobSeekerResource($seeker)]);
    }


    /**
     * S08 — the seeker edits their own profile.
     *
     * Only the seeker's own record, and only the profile fields: the ANPE
     * identifier, the account status and the completeness score are set by
     * the agency, never by the request.
     */
    public function update(Request $request, string $identifier): JsonResponse
    {
        $seeker = JobSeeker::where('identifiant_anpe', $identifier)->firstOrFail();

        abort_if($seeker->user_id !== $request->user()?->id, 403,
            'Vous ne pouvez modifier que votre propre profil.');

        $data = $request->validate([
            'date_naissance' => ['nullable', 'date'],
            'sexe' => ['nullable', 'string', 'max:16'],
            'metier' => ['nullable', 'string', 'max:255'],
            'experience' => ['nullable', 'string', 'max:32'],
            'profil_resume' => ['nullable', 'string', 'max:2000'],
            'disponibilite' => ['nullable', 'string', 'max:64'],
            'region_code' => ['nullable', 'string', 'exists:regions,code'],
            'secteur' => ['nullable', 'string', 'exists:sectors,code'],
            'niveau_etudes' => ['nullable', 'string', 'exists:qualification_levels,code'],
        ]);

        foreach (['region_code' => ['regions', 'region_id'],
            'secteur' => ['sectors', 'sector_id'],
            'niveau_etudes' => ['qualification_levels', 'qualification_level_id'],
        ] as $key => [$table, $column]) {
            if (array_key_exists($key, $data)) {
                $seeker->{$column} = $data[$key] === null ? null
                    : DB::table($table)->where('code', $data[$key])->value('id');
                unset($data[$key]);
            }
        }

        $seeker->fill($data);
        $seeker->completude = $this->completeness($seeker);
        $seeker->save();

        return response()->json([
            'data' => new JobSeekerResource(
                $seeker->load([...self::RELATIONS, ...self::CV_RELATIONS])
            ),
        ]);
    }

    /** The share of the profile fields the seeker has filled in, as a percentage. */
    private function completeness(JobSeeker $seeker): int
    {
        $fields = ['date_naissance', 'sexe', 'metier', 'experience', 'profil_resume',
            'disponibilite', 'region_id', 'sector_id', 'qualification_level_id'];

        $filled = count(array_filter(
            $fields,
            fn (string $field) => ! in_array($seeker->{$field}, [null, ''], true)
        ));

        return (int) round($filled / count($fields) * 100);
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

    /**
     * Offers scored against this seeker's profile (U1).
     *
     * Scored on read rather than stored: a profile or an offer may have
     * changed since, and a stale score shown beside a live offer would be
     * worse than none.
     */
    public function recommendedOffers(
        Request $request,
        string $identifier,
        MatchingService $matching,
    ): JsonResponse {
        $seeker = JobSeeker::where('identifiant_anpe', $identifier)->firstOrFail();

        $offers = JobOffer::with([
            'employer.sector', 'sector', 'region', 'contractType',
            'qualificationLevel', 'skills',
        ])
            ->withCount('applications')
            ->published()
            ->get();

        // Which of these the seeker has already applied to, so the list
        // can say so on arrival rather than only once the button is
        // pressed and the server refuses it.
        $applied = Application::where('job_seeker_id', $seeker->id)
            ->pluck('job_offer_id')
            ->flip();

        $scored = $offers
            ->map(function (JobOffer $offer) use ($matching, $seeker, $applied) {
                $result = $matching->score($seeker, $offer);

                return [
                    ...(new JobOfferResource($offer))->resolve(),
                    'score' => $result['score'],
                    'score_detail' => $result['detail'],
                    'deja_postule' => $applied->has($offer->id),
                ];
            })
            ->sortByDesc('score')
            ->values();

        $perPage = min(max((int) $request->integer('per_page', 10), 1), 100);
        $page = max((int) $request->integer('page', 1), 1);

        return response()->json([
            'data' => $scored->forPage($page, $perPage)->values(),
            'links' => ['first' => null, 'last' => null, 'prev' => null, 'next' => null],
            'meta' => [
                'current_page' => $page,
                'from' => $scored->isEmpty() ? null : (($page - 1) * $perPage) + 1,
                'last_page' => max((int) ceil($scored->count() / $perPage), 1),
                'path' => $request->url(),
                'per_page' => $perPage,
                'to' => min($page * $perPage, $scored->count()) ?: null,
                'total' => $scored->count(),
            ],
        ]);
    }
}
