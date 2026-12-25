<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Agent supervision (section 10).
 *
 * Counts are read from the database rather than from loaded rows, so the
 * cost does not grow with the number of agents.
 */
class SupervisionController extends Controller
{
    /** An agent is "online" if they acted within this window. */
    private const ONLINE_MINUTES = 15;

    /** Idle rather than gone: still signed in, but quiet. */
    private const IDLE_MINUTES = 60;

    /** The agency's own zone; stored timestamps are UTC. */
    private const ZONE = 'Africa/Niamey';

    public function summary(Request $request): JsonResponse
    {
        $agents = $this->scopedAgents($request);
        $now = now();

        $online = (clone $agents)
            ->where('derniere_activite_at', '>=', $now->copy()->subMinutes(self::ONLINE_MINUTES))
            ->count();

        $idle = (clone $agents)
            ->whereBetween('derniere_activite_at', [
                $now->copy()->subMinutes(self::IDLE_MINUTES),
                $now->copy()->subMinutes(self::ONLINE_MINUTES),
            ])
            ->count();

        $total = (clone $agents)->count();

        // Actions per hour across today, so the chart has a row for every
        // hour even where nothing happened.
        //
        // Both the hour and the day are read in Niger's zone, not the
        // application's. Stored timestamps are UTC, and labelling a UTC
        // hour as local shifts every bar by an hour and drops the start of
        // the working day off the left of the chart.
        $zone = self::ZONE;

        $perHour = DB::table('user_activity')
            ->whereRaw("(effectue_at AT TIME ZONE 'UTC' AT TIME ZONE ?)::date = ?", [
                $zone,
                $now->copy()->timezone($zone)->toDateString(),
            ])
            ->selectRaw(
                "to_char(effectue_at AT TIME ZONE 'UTC' AT TIME ZONE ?, 'HH24') as heure, count(*) as actions",
                [$zone],
            )
            ->groupBy('heure')
            ->pluck('actions', 'heure');

        $hours = collect(range(7, 19))->map(fn ($hour) => [
            'heure' => sprintf('%02d:00', $hour),
            'actions' => (int) ($perHour[sprintf('%02d', $hour)] ?? 0),
        ]);

        return response()->json([
            'data' => [
                'total' => $total,
                'en_ligne' => $online,
                'inactifs' => $idle,
                'hors_ligne' => max($total - $online - $idle, 0),
                'actions_jour' => DB::table('user_activity')
                    ->whereRaw("(effectue_at AT TIME ZONE 'UTC' AT TIME ZONE ?)::date = ?", [
                        $zone, $now->copy()->timezone($zone)->toDateString(),
                    ])
                    ->count(),
                'activite_horaire' => $hours,
            ],
        ]);
    }

    public function agents(Request $request): JsonResponse
    {
        $query = $this->scopedAgents($request)->with(['region', 'office']);

        if ($search = $request->string('search')->trim()->value()) {
            $query->where(function ($inner) use ($search) {
                $inner->where('name', 'ilike', "%{$search}%")
                    ->orWhere('matricule', 'ilike', "%{$search}%")
                    ->orWhere('email', 'ilike', "%{$search}%");
            });
        }

        $filters = $request->input('filter', []);

        if (! empty($filters['role'])) {
            $query->whereIn('role', (array) $filters['role']);
        }

        if (! empty($filters['region_code'])) {
            $query->whereIn('region_id', DB::table('regions')
                ->whereIn('code', (array) $filters['region_code'])->pluck('id'));
        }

        $perPage = min(max((int) $request->integer('per_page', 10), 1), 100);
        $page = $query->orderBy('name')->paginate($perPage)->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(fn (User $agent) => $this->present($agent)),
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

    /** One agent's day: their counts and the actions behind them. */
    public function report(string $matricule): JsonResponse
    {
        $agent = User::with(['region', 'office'])
            ->where('matricule', $matricule)
            ->firstOrFail();

        $today = now()->timezone(self::ZONE)->toDateString();

        $activities = DB::table('user_activity')
            ->where('user_id', $agent->id)
            ->whereRaw("(effectue_at AT TIME ZONE 'UTC' AT TIME ZONE ?)::date = ?", [self::ZONE, $today])
            ->orderBy('effectue_at')
            ->get(['id', 'type', 'libelle', 'detail', 'effectue_at']);

        return response()->json([
            'data' => [
                'agent' => $this->present($agent),
                'date' => $today,
                'comptes_valides' => $this->countToday($agent->id, 'validation_compte'),
                'offres_validees' => $this->countToday($agent->id, 'validation_offre'),
                'dossiers_traites' => $this->countToday($agent->id, 'traitement_visa'),
                'activites' => $activities->map(fn ($row) => [
                    'id' => (string) $row->id,
                    'heure' => \Carbon\Carbon::parse($row->effectue_at, 'UTC')
                        ->timezone(self::ZONE)->format('H:i'),
                    'type' => $row->type,
                    'libelle' => $row->libelle,
                    'detail' => $row->detail,
                ]),
            ],
        ]);
    }

    // ------------------------------------------------------------ helpers

    /** Staff only, and only the caller's region when they have one. */
    private function scopedAgents(Request $request)
    {
        $query = User::whereIn('role', [
            'administrateur', 'directeur', 'conseiller',
            'agent_visas', 'representant_ministeriel',
        ]);

        $user = $request->user();
        if ($user?->region_id !== null) {
            $query->where('region_id', $user->region_id);
        }

        return $query;
    }

    private function countToday(int $userId, string $type): int
    {
        return DB::table('user_activity')
            ->where('user_id', $userId)
            ->where('type', $type)
            ->whereRaw("(effectue_at AT TIME ZONE 'UTC' AT TIME ZONE ?)::date = ?", [
                self::ZONE, now()->timezone(self::ZONE)->toDateString(),
            ])
            ->count();
    }

    /** @return array<string, mixed> */
    private function present(User $agent): array
    {
        $parts = preg_split('/\s+/', trim((string) $agent->name)) ?: [];
        $last = $agent->derniere_activite_at;

        $statut = match (true) {
            $last === null => 'hors_ligne',
            $last->greaterThanOrEqualTo(now()->subMinutes(self::ONLINE_MINUTES)) => 'en_ligne',
            $last->greaterThanOrEqualTo(now()->subMinutes(self::IDLE_MINUTES)) => 'inactif',
            default => 'hors_ligne',
        };

        return [
            'id' => $agent->matricule ?? (string) $agent->id,
            'matricule' => $agent->matricule ?? '',
            'prenom' => $parts[0] ?? '',
            'nom' => count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : '',
            'role' => $agent->role,
            'region_code' => $agent->region?->code,
            'bureau' => $agent->office?->nom ?? '',
            'email' => $agent->email,
            'statut' => $statut,
            'derniere_activite' => $last?->toIso8601String(),
            'heure_connexion' => $agent->heure_connexion?->format('H:i'),
            'heure_deconnexion' => $agent->heure_deconnexion?->format('H:i'),
            'actions_jour' => $this->countTodayAll($agent->id),
            'validations_jour' => $this->countToday($agent->id, 'validation_compte')
                + $this->countToday($agent->id, 'validation_offre'),
            'dossiers_jour' => $this->countToday($agent->id, 'traitement_visa'),
        ];
    }

    private function countTodayAll(int $userId): int
    {
        return DB::table('user_activity')
            ->where('user_id', $userId)
            ->whereRaw("(effectue_at AT TIME ZONE 'UTC' AT TIME ZONE ?)::date = ?", [
                self::ZONE, now()->timezone(self::ZONE)->toDateString(),
            ])
            ->count();
    }
}
