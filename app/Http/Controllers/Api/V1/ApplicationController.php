<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\ApplicationResource;
use App\Models\Application;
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

    public function index(Request $request): JsonResponse
    {
        $query = Application::with(self::RELATIONS);

        // Region scope: an agent sees their own region's applications.
        $user = $request->user();
        if ($user?->region_id !== null) {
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
            'statut' => ['required', 'string', 'in:recue,en_examen,preselectionnee,retenue,non_retenue'],
            'commentaire' => ['required_if:statut,non_retenue', 'nullable', 'string', 'max:1000'],
            'entretien' => ['sometimes', 'nullable', 'array'],
            'entretien.date' => ['required_with:entretien', 'date'],
            'entretien.lieu' => ['required_with:entretien', 'string', 'max:255'],
            'entretien.type' => ['required_with:entretien', 'in:presentiel,visioconference'],
        ]);

        $application = Application::where('reference', $reference)->firstOrFail();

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
}
