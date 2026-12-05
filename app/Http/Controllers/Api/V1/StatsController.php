<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The statistics dashboard (S22).
 *
 * Every figure is counted in the database rather than by loading rows, so the
 * cost does not grow with the volume of data behind it.
 */
class StatsController extends Controller
{
    public function dashboard(Request $request): JsonResponse
    {
        // A regional agent sees their own region's figures, and cannot
        // widen that by asking for another one: their own region wins over
        // whatever the request carries.
        $regionId = $request->user()?->region_id;

        // A national user may narrow to one region from the dashboard.
        if (! $regionId) {
            $requested = $request->input('filter.region_code');
            if ($requested) {
                $regionId = DB::table('regions')
                    ->where('code', $requested)
                    ->value('id');
            }
        }

        $scope = fn ($query, string $column = 'region_id') => $regionId
            ? $query->where($column, $regionId)
            : $query;

        return response()->json([
            'data' => [
                'demandeurs' => $scope(DB::table('job_seekers'))->count(),
                'demandeurs_valides' => DB::table('job_seekers')
                    ->join('users', 'users.id', '=', 'job_seekers.user_id')
                    ->where('users.statut', 'valide')
                    ->when($regionId, fn ($q) => $q->where('job_seekers.region_id', $regionId))
                    ->count(),
                'employeurs' => $scope(DB::table('employers'))->count(),
                'offres' => $scope(DB::table('job_offers'))->count(),
                'offres_publiees' => $scope(DB::table('job_offers'))->where('statut', 'publiee')->count(),
                'offres_en_attente' => $scope(DB::table('job_offers'))->where('statut', 'en_attente')->count(),
                'candidatures' => DB::table('applications')->count(),
                'placements' => DB::table('applications')->where('statut', 'retenue')->count(),
                'cartes' => DB::table('anpe_cards')->count(),
                'cartes_actives' => DB::table('anpe_cards')->where('statut', 'active')->count(),
                'visas' => DB::table('visa_applications')->count(),
                'visas_en_cours' => DB::table('visa_applications')->where('statut', 'en_cours')->count(),

                'offres_par_secteur' => DB::table('job_offers')
                    ->join('sectors', 'sectors.id', '=', 'job_offers.sector_id')
                    ->groupBy('sectors.code')
                    ->selectRaw('sectors.code as secteur, count(*) as total')
                    ->orderByDesc('total')
                    ->get()
                    ->map(fn ($r) => ['secteur' => $r->secteur, 'total' => (int) $r->total]),

                'activite_par_region' => DB::table('regions')
                    ->leftJoin('job_seekers', 'job_seekers.region_id', '=', 'regions.id')
                    ->leftJoin('job_offers', 'job_offers.region_id', '=', 'regions.id')
                    ->groupBy('regions.code')
                    ->selectRaw(
                        'regions.code as region,'
                        . ' count(distinct job_seekers.id) as demandeurs,'
                        . ' count(distinct job_offers.id) as offres'
                    )
                    ->orderBy('regions.code')
                    ->get()
                    ->map(fn ($r) => [
                        'region' => $r->region,
                        'demandeurs' => (int) $r->demandeurs,
                        'offres' => (int) $r->offres,
                    ]),

                'candidatures_par_statut' => DB::table('applications')
                    ->groupBy('statut')
                    ->selectRaw('statut, count(*) as total')
                    ->get()
                    ->map(fn ($r) => ['statut' => $r->statut, 'total' => (int) $r->total]),

                'visas_par_etape' => DB::table('visa_workflow_steps')
                    ->leftJoin('visa_applications', 'visa_applications.etape_courante_id', '=', 'visa_workflow_steps.id')
                    ->groupBy('visa_workflow_steps.code', 'visa_workflow_steps.ordre')
                    ->selectRaw('visa_workflow_steps.code as etape, count(visa_applications.id) as total')
                    ->orderBy('visa_workflow_steps.ordre')
                    ->get()
                    ->map(fn ($r) => ['etape' => $r->etape, 'total' => (int) $r->total]),

                'inscriptions_par_mois' => DB::table('job_seekers')
                    ->selectRaw("to_char(created_at, 'YYYY-MM') as mois, count(*) as total")
                    ->groupBy('mois')
                    ->orderBy('mois')
                    ->get()
                    ->map(fn ($r) => ['mois' => $r->mois, 'total' => (int) $r->total]),
            ],
        ]);
    }
}
