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
