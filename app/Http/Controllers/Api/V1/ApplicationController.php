<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ApplicationResource;
use App\Models\Application;
use App\Models\JobOffer;
use App\Models\JobSeeker;
use App\Services\MatchingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Applications.
 *
 * A status change is appended to the history rather than overwriting it, so
 * the course of an application stays readable afterwards.
 */
class ApplicationController extends Controller
{
    private const SORTABLE = ['date_candidature', 'score', 'statut', 'created_at'];

    private const RELATIONS = [
        'jobOffer.employer.sector', 'jobOffer.contractType',
        'jobSeeker.user', 'jobSeeker.region', 'history.author',
    ];

    /**
     * A job seeker applies to a published offer.
     *
     * There was no way to apply at all: applications could be listed, read
     * and moved between statuses, but never created, so the central act of
     * the platform had no endpoint behind it.
     */
    public function store(Request $request, MatchingService $matching): JsonResponse
    {
        $data = $request->validate([
            'offre_id' => ['required', 'string'],
        ]);

        $seeker = JobSeeker::where('user_id', $request->user()?->id)->first();
        abort_if($seeker === null, 403, "Seul un demandeur d'emploi peut postuler.");

        $offer = JobOffer::where('reference', $data['offre_id'])->firstOrFail();

        // Only a published offer accepts applications; a draft or one still
        // awaiting validation is not public yet.
        abort_if(
            $offer->statut !== 'publiee',
            422,
            "Cette offre n'accepte pas de candidature.",
        );

        $existing = Application::where('job_offer_id', $offer->id)
            ->where('job_seeker_id', $seeker->id)
            ->first();

        if ($existing !== null) {
            return response()->json([
                'message' => 'Vous avez déjà postulé à cette offre.',
                'errors' => ['offre_id' => ['Candidature déjà enregistrée.']],
            ], 422);
        }

        $score = $matching->score($seeker, $offer);

        $application = Application::create([
            'reference' => $this->nextReference(),
            'job_offer_id' => $offer->id,
            'job_seeker_id' => $seeker->id,
            'statut' => 'recue',
            'score' => $score['score'] ?? null,
            // The model casts this column to array, so the array goes in
            // as it is: encoding it here stored a JSON string inside the
            // JSON column, and the screens read a string where they
            // expected the breakdown.
            'score_detail' => $score['detail'] ?? null,
            'date_candidature' => now(),
        ]);

        return response()->json([
            'data' => new ApplicationResource(
                $application->load(self::RELATIONS),
            ),
        ], 201);
    }

    /** The next reference, following the highest issued this year. */
    private function nextReference(): string
    {
        $prefix = 'CAN-'.now()->year.'-';

        $highest = Application::where('reference', 'like', $prefix.'%')
            ->orderByDesc('reference')
            ->value('reference');

        $next = $highest ? ((int) substr($highest, strlen($prefix))) + 1 : 1;

        return $prefix.sprintf('%05d', $next);
    }

    public function index(Request $request): JsonResponse
    {
        $query = Application::with(self::RELATIONS);

        $user = $request->user();

        if ($user?->role === 'employeur') {
            // An employer sees the applications to their own offers, and
            // only those: scoping them by region instead showed one
            // company every application lodged across its region, and hid
            // its own whenever the company sat in another one.
            $employerId = DB::table('employer_users')
                ->where('user_id', $user->id)
                ->value('employer_id');

            $query->whereHas(
                'jobOffer',
                fn ($q) => $q->where('employer_id', $employerId),
            );
        } elseif ($user?->role === 'demandeur') {
            // A job seeker sees their own applications and no one else's.
            $query->whereHas(
                'jobSeeker',
                fn ($q) => $q->where('user_id', $user->id),
            );
        } elseif ($user?->region_id !== null) {
            // Region scope: an agent sees their own region's applications.
            $query->whereHas('jobSeeker', fn ($q) => $q->where('region_id', $user->region_id));
        }

        $filters = $request->input('filter', []);

        if (! empty($filters['statut'])) {
            $query->whereIn('statut', (array) $filters['statut']);
        }

        if (! empty($filters['offre'])) {
            $query->whereHas('jobOffer', fn ($q) => $q->where('reference', $filters['offre']));
        }

        if (! empty($filters['demandeur'])) {
            $query->whereHas('jobSeeker', fn ($q) => $q->where('identifiant_anpe', $filters['demandeur']));
        }

        if ($search = $request->string('search')->trim()->value()) {
            $query->where(function ($inner) use ($search) {
                $inner->where('reference', 'ilike', "%{$search}%")
                    ->orWhereHas('jobOffer', fn ($q) => $q->where('intitule', 'ilike', "%{$search}%"))
                    ->orWhereHas('jobSeeker.user', fn ($q) => $q->where('name', 'ilike', "%{$search}%"));
            });
        }

        $sort = $request->string('sort')->value() ?: '-date_candidature';
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $column = ltrim($sort, '-');

        if (! in_array($column, self::SORTABLE, true)) {
            $column = 'date_candidature';
            $direction = 'desc';
        }

        $perPage = min(max((int) $request->integer('per_page', 10), 1), 100);

        return response()->json(
            ApplicationResource::collection(
                $query->orderBy($column, $direction)->paginate($perPage)->withQueryString()
            )->response()->getData(true)
        );
    }

    public function show(string $reference): JsonResponse
    {
        $application = Application::with(self::RELATIONS)
            ->where('reference', $reference)
            ->firstOrFail();

        return response()->json(['data' => new ApplicationResource($application)]);
    }

    /**
     * Moves an application along. The new status is appended to the history
     * with its author, so nothing about the decision is lost.
     */
    public function changeStatus(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'statut' => ['required', 'string', 'in:recue,entretien,preselectionnee,retenue,rejetee'],
            'commentaire' => ['required_if:statut,rejetee', 'nullable', 'string', 'max:1000'],
            'entretien' => ['sometimes', 'nullable', 'array'],
            'entretien.date' => ['required_with:entretien', 'date'],
            'entretien.lieu' => ['required_with:entretien', 'string', 'max:255'],
            'entretien.type' => ['required_with:entretien', 'in:presentiel,visioconference'],
        ]);

        $application = Application::with('jobOffer.employer')
            ->where('reference', $reference)
            ->firstOrFail();

        // Only the employer whose offer this is, or a member of staff,
        // rules on a candidature. The route carried auth:sanctum alone,
        // which let any signed-in account — the applicant included —
        // move their own application to 'retenue'.
        $this->authoriseDecision($request, $application);

        DB::transaction(function () use ($application, $data, $request) {
            $application->update(array_filter([
                'statut' => $data['statut'],
                'entretien_at' => $data['entretien']['date'] ?? null,
                'entretien_lieu' => $data['entretien']['lieu'] ?? null,
                'entretien_type' => $data['entretien']['type'] ?? null,
            ], fn ($value) => $value !== null));

            DB::table('application_status_history')->insert([
                'application_id' => $application->id,
                'statut' => $data['statut'],
                'auteur_id' => $request->user()?->id,
                'commentaire' => $data['commentaire'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        return response()->json([
            'data' => new ApplicationResource($application->load(self::RELATIONS)),
        ]);
    }

    /**
     * Who may move a candidature along.
     *
     * The employer that published the offer, and staff. A job seeker
     * never may — not even on their own application, which is the case
     * the missing check actually exposed.
     */
    private function authoriseDecision(Request $request, Application $application): void
    {
        $user = $request->user();
        abort_if($user === null, 403, 'Action non autorisee.');

        if ($user->role === 'employeur') {
            // An account reaches its company through employer_users,
            // the same pivot /me/employer reads; employers carry no
            // user_id of their own.
            $employerIds = DB::table('employer_users')
                ->where('user_id', $user->id)
                ->pluck('employer_id');

            abort_unless(
                $employerIds->contains($application->jobOffer?->employer_id),
                403,
                "Cette candidature ne concerne pas vos offres.",
            );

            return;
        }

        abort_if(
            $user->role === 'demandeur',
            403,
            'Un demandeur ne peut pas modifier le statut de sa candidature.',
        );
    }
}
