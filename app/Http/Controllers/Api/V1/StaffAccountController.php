<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Office;
use App\Models\Region;
use App\Models\User;
use App\Services\AuditTrail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Staff accounts (S20).
 *
 * Creating and disabling an agent's account is the administrator's alone,
 * per the permission matrix, so every action here checks it rather than
 * trusting the screen to have hidden the button.
 */
class StaffAccountController extends Controller
{
    private const STAFF_ROLES = [
        'administrateur', 'directeur', 'conseiller',
        'agent_visas', 'representant_ministeriel',
    ];

    /** How long an activation code stays usable. */
    private const CODE_HOURS = 48;

    public function summary(Request $request): JsonResponse
    {
        $accounts = User::whereIn('role', self::STAFF_ROLES);

        return response()->json([
            'data' => [
                'total' => (clone $accounts)->count(),
                'actifs' => (clone $accounts)->where('statut', 'valide')->count(),
                'en_attente' => (clone $accounts)->where('statut', 'en_attente')->count(),
                'desactives' => (clone $accounts)->where('statut', 'desactive')->count(),
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $query = User::with(['region', 'office'])
            ->whereIn('role', self::STAFF_ROLES);

        if ($search = $request->string('search')->trim()->value()) {
            $query->where(function ($inner) use ($search) {
                $inner->where('name', 'ilike', "%{$search}%")
                    ->orWhere('email', 'ilike', "%{$search}%")
                    ->orWhere('matricule', 'ilike', "%{$search}%");
            });
        }

        $filters = $request->input('filter', []);

        foreach (['role', 'statut'] as $field) {
            if (! empty($filters[$field])) {
                $query->whereIn($field, (array) $filters[$field]);
            }
        }

        if (! empty($filters['region_code'])) {
            $query->whereIn('region_id', Region::whereIn('code', (array) $filters['region_code'])->pluck('id'));
        }

        $perPage = min(max((int) $request->integer('per_page', 10), 1), 100);
        $page = $query->orderBy('name')->paginate($perPage)->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(fn (User $user) => $this->present($user)),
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

    /** Creates an agent's account, awaiting its activation code. */
    public function store(Request $request): JsonResponse
    {
        $this->authorizeAdministrator($request);

        $data = $request->validate([
            'nom' => ['required', 'string', 'max:120'],
            'prenom' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'unique:users,email'],
            'telephone' => ['nullable', 'string', 'max:32'],
            'role' => ['required', 'in:' . implode(',', self::STAFF_ROLES)],
            'region_code' => ['nullable', 'string', 'exists:regions,code'],
            'bureau' => ['nullable', 'string'],
        ]);

        $regionId = $data['region_code'] ?? null
            ? Region::where('code', $data['region_code'])->value('id')
            : null;

        $user = User::create([
            'name' => trim($data['prenom'] . ' ' . $data['nom']),
            'email' => $data['email'],
            'telephone' => $data['telephone'] ?? null,
            // A placeholder the holder replaces on activation; it is never
            // communicated, and the account cannot sign in until then.
            'password' => Str::random(40),
            'role' => $data['role'],
            'statut' => 'en_attente',
            'region_id' => $regionId,
            'office_id' => $data['bureau'] ?? null
                ? Office::where('nom', $data['bureau'])->value('id')
                : null,
            'matricule' => $this->nextMatricule(),
        ]);

        AuditTrail::record(
            $request,
            action: 'compte.creation',
            module: 'administration',
            entite: $user->matricule,
            apres: [
                'role' => $user->role,
                'email' => $user->email,
                'statut' => $user->statut,
            ],
            criticite: AuditTrail::HIGH,
        );

        return response()->json(['data' => $this->present($user->fresh(['region', 'office']))], 201);
    }

    /** Enables or disables an account. */
    public function update(Request $request, string $matricule): JsonResponse
    {
        $this->authorizeAdministrator($request);

        $data = $request->validate([
            'statut' => ['required', 'in:valide,desactive'],
            'motif' => ['required_if:statut,desactive', 'nullable', 'string', 'max:1000'],
        ]);

        $user = User::where('matricule', $matricule)->firstOrFail();
        $before = $user->statut;

        $user->forceFill(['statut' => $data['statut']])->save();

        AuditTrail::record(
            $request,
            action: 'compte.' . $data['statut'],
            module: 'administration',
            entite: $matricule,
            avant: ['statut' => $before],
            apres: [
                'statut' => $data['statut'],
                'motif' => $data['motif'] ?? null,
            ],
            criticite: AuditTrail::HIGH,
        );

        return response()->json(['data' => $this->present($user->fresh(['region', 'office']))]);
    }

    /**
     * Issues a single-use activation code.
     *
     * Only its hash is stored, so the code cannot be read back out of the
     * database; it is returned once, here, for the administrator to pass on.
     */
    public function activationCode(Request $request, string $matricule): JsonResponse
    {
        $this->authorizeAdministrator($request);

        $user = User::where('matricule', $matricule)->firstOrFail();
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $expires = now()->addHours(self::CODE_HOURS);

        DB::table('activation_codes')->insert([
            'user_id' => $user->id,
            'code_hash' => Hash::make($code),
            'expires_at' => $expires,
            'created_by' => $request->user()?->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        AuditTrail::record(
            $request,
            action: 'compte.code_activation',
            module: 'administration',
            entite: $matricule,
            // Never the code itself — only its hash is stored, and the
            // journal is read by more people than mint it.
            apres: ['expire_le' => $expires->toIso8601String()],
            criticite: AuditTrail::HIGH,
        );

        return response()->json([
            'data' => ['code' => $code, 'expire_le' => $expires->toIso8601String()],
        ]);
    }

    // ------------------------------------------------------------ helpers

    /** Section 5.3 reserves account management to the administrator. */
    private function authorizeAdministrator(Request $request): void
    {
        abort_unless(
            $request->user()?->hasPermission('gerer_comptes_agents') === true,
            403,
            'Action reservee a l administrateur.',
        );
    }

    private function nextMatricule(): string
    {
        $count = User::whereNotNull('matricule')->count();

        return sprintf('ANPE-AG-%03d', $count + 1);
    }

    /** @return array<string, mixed> */
    private function present(User $user): array
    {
        $parts = preg_split('/\s+/', trim((string) $user->name)) ?: [];

        return [
            'id' => $user->matricule ?? (string) $user->id,
            'matricule' => $user->matricule ?? '',
            'prenom' => $parts[0] ?? '',
            'nom' => count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : '',
            'email' => $user->email,
            'telephone' => $user->telephone,
            'role' => $user->role,
            'region_code' => $user->region?->code,
            'bureau' => $user->office?->nom ?? '',
            'statut' => $user->statut,
            'date_creation' => $user->created_at?->toIso8601String(),
            'derniere_activite' => $user->derniere_activite_at?->toIso8601String(),
        ];
    }
}
