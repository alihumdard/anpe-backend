<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The audit log (section 12).
 *
 * Read-only by design: entries are written once and never changed, so there
 * is no update or delete here, not even for an administrator.
 */
class AuditController extends Controller
{
    public function summary(): JsonResponse
    {
        $today = now()->toDateString();

        return response()->json([
            'data' => [
                'total' => DB::table('audit_logs')->count(),
                'utilisateurs_actifs' => DB::table('audit_logs')
                    ->whereDate('effectue_at', $today)
                    ->distinct()
                    ->count('user_id'),
                'actions_sensibles' => DB::table('audit_logs')
                    ->whereIn('criticite', ['moyenne', 'elevee'])
                    ->count(),
                'tentatives_echouees' => DB::table('audit_logs')
                    ->where('resultat', 'echec')
                    ->count(),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $query = DB::table('audit_logs')->orderByDesc('effectue_at');

        if ($search = $request->string('search')->trim()->value()) {
            $query->where(function ($inner) use ($search) {
                $inner->where('utilisateur', 'ilike', "%{$search}%")
                    ->orWhere('action', 'ilike', "%{$search}%")
                    ->orWhere('entite', 'ilike', "%{$search}%");
            });
        }

        $filters = $request->input('filter', []);

        foreach (['module', 'criticite', 'resultat', 'role'] as $field) {
            if (! empty($filters[$field])) {
                $query->whereIn($field, (array) $filters[$field]);
            }
        }

        $perPage = min(max((int) $request->integer('per_page', 10), 1), 100);
        $page = $query->paginate($perPage)->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(fn ($row) => [
                'id' => (string) $row->id,
                'date' => $row->effectue_at,
                'utilisateur' => $row->utilisateur ?? '',
                'role' => $row->role,
                'action' => $row->action,
                'module' => $row->module,
                'entite' => $row->entite ?? '',
                'adresse_ip' => $row->adresse_ip ?? '',
                'resultat' => $row->resultat,
                'criticite' => $row->criticite,
                // Before and after, as the screen lists them.
                'changements' => $this->changes($row->valeurs_avant, $row->valeurs_apres),
            ]),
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

    /**
     * Pairs the stored before and after objects into the rows the screen
     * shows. Returns null when the action changed no values.
     *
     * @return array<int, array<string, string>>|null
     */
    private function changes(?string $before, ?string $after): ?array
    {
        $from = json_decode((string) $before, true) ?: [];
        $to = json_decode((string) $after, true) ?: [];

        if ($from === [] && $to === []) {
            return null;
        }

        $fields = array_unique([...array_keys($from), ...array_keys($to)]);

        return array_values(array_map(fn ($field) => [
            'champ' => $field,
            'avant' => (string) ($from[$field] ?? ''),
            'apres' => (string) ($to[$field] ?? ''),
        ], $fields));
    }
}
