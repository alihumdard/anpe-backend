<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Sector;
use App\Models\Employer;
use App\Models\JobSeeker;
use App\Models\Region;
use App\Models\User;
use App\Services\EmailVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Sign in, registration and activation.
 *
 * Tokens rather than session cookies: the frontend is a separate origin and
 * keeps its session in localStorage, so a bearer token is what it can
 * actually hold.
 */
class AuthController extends Controller
{
    /**
     * §6.3 — "minimum length and complexity enforced".
     *
     * The registration form already asks for these four, but the server is
     * the authority: the same password it refuses in the browser went
     * through when the endpoint was called directly.
     */
    private const PASSWORD_RULES = [
        'required', 'string', 'min:8',
        'regex:/[A-Z]/', 'regex:/[a-z]/', 'regex:/\d/',
    ];

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $data['email'])->first();

        if ($user === null || ! Hash::check($data['password'], $user->password)) {
            // One message for both cases, so the response cannot be used to
            // discover which addresses have accounts.
            throw ValidationException::withMessages([
                'email' => ['Identifiants incorrects.'],
            ]);
        }

        if ($user->statut !== 'valide') {
            throw ValidationException::withMessages([
                'email' => ['Ce compte est en attente de validation.'],
            ]);
        }

        $user->forceFill([
            'derniere_activite_at' => now(),
            'heure_connexion' => now(),
        ])->save();

        // §10, "presence au poste": the hours are kept as history, not only
        // as the last pair on the user, so a director can see the days
        // behind today. Staff only — a job seeker signing in is not
        // attendance, and counting it would bury the agents.
        if (! in_array($user->role, ['demandeur', 'employeur'], true)) {
            DB::table('login_sessions')->insert([
                'user_id' => $user->id,
                'adresse_ip' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 255),
                'connecte_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return response()->json([
            'data' => [
                'token' => $user->createToken('web')->plainTextToken,
                'user' => $this->present($user),
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $user?->currentAccessToken()?->delete();
        $user?->forceFill(['heure_deconnexion' => now()])->save();

        // Close the session this sign-out ends: the most recent one still
        // open. A session left open means the agent never signed out, which
        // is itself worth seeing on the attendance screen.
        if ($user !== null && ! in_array($user->role, ['demandeur', 'employeur'], true)) {
            $open = DB::table('login_sessions')
                ->where('user_id', $user->id)
                ->whereNull('deconnecte_at')
                ->orderByDesc('connecte_at')
                ->value('id');

            if ($open !== null) {
                DB::table('login_sessions')
                    ->where('id', $open)
                    ->update(['deconnecte_at' => now(), 'updated_at' => now()]);
            }
        }

        return response()->json(['data' => ['message' => 'Déconnecté.']]);
    }

    /** The signed-in user, for restoring a session on reload. */
    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->present($request->user())]);
    }

    /**
     * Registration. The account is created awaiting validation: a counsellor
     * decides, not the form.
     */
    public function register(
        Request $request,
        EmailVerificationService $verification,
    ): JsonResponse
    {
        $data = $request->validate([
            'nom' => ['required', 'string', 'max:120'],
            'prenom' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'unique:users,email'],
            'telephone' => ['nullable', 'string', 'max:32'],
            'password' => self::PASSWORD_RULES,
            'region_code' => ['required', 'string', 'exists:regions,code'],
            'role' => ['required', 'in:demandeur,employeur'],

            // An employer registers a company, not just a person. These
            // were collected by the form and thrown away: every employer
            // who signed up ended with no company at all, and their
            // workspace had nothing to scope itself to.
            'raison_sociale' => ['required_if:role,employeur', 'string', 'max:255'],
            'rccm' => ['required_if:role,employeur', 'string', 'max:60'],
            'nif' => ['required_if:role,employeur', 'string', 'max:60'],
            'secteur' => ['required_if:role,employeur', 'string', 'exists:sectors,code'],
        ]);

        $regionId = Region::where('code', $data['region_code'])->value('id');

        $user = DB::transaction(function () use ($data, $regionId) {
            $user = User::create([
                'name' => trim($data['prenom'] . ' ' . $data['nom']),
                'email' => $data['email'],
                'telephone' => $data['telephone'] ?? null,
                'password' => $data['password'],
                'role' => $data['role'],
                'statut' => 'en_attente',
                'region_id' => $regionId,
            ]);

            if ($data['role'] === 'demandeur') {
                JobSeeker::create([
                    'user_id' => $user->id,
                    'identifiant_anpe' => $this->nextSeekerIdentifier(),
                    'region_id' => $regionId,
                    'completude' => 20,
                ]);
            } else {
                $employer = Employer::create([
                    'identifiant_employeur' => $this->nextEmployerIdentifier(),
                    'raison_sociale' => $data['raison_sociale'],
                    'rccm' => $data['rccm'],
                    'nif' => $data['nif'],
                    'sector_id' => Sector::where('code', $data['secteur'])->value('id'),
                    'region_id' => $regionId,
                    'telephone' => $data['telephone'] ?? null,
                    'statut' => 'en_attente',
                ]);

                // The account reaches its company through this pivot,
                // which is what /me/employer reads.
                DB::table('employer_users')->insert([
                    'employer_id' => $employer->id,
                    'user_id' => $user->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return $user;
        });

        // §6.1 — the address is confirmed before a counsellor sees the file.
        // A mail failure must not undo a registration that succeeded; the
        // visitor can ask for the link again.
        try {
            $verification->send($user);
        } catch (\Throwable $e) {
            report($e);
        }

        return response()->json(['data' => $this->present($user)], 201);
    }

    /**
     * Confirms a self-registered address from the link that was emailed (§6.1).
     */
    public function verifyEmail(
        Request $request,
        EmailVerificationService $verification,
    ): JsonResponse {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'token' => ['required', 'string'],
        ]);

        $confirmed = $verification->confirm($data['email'], $data['token']);

        abort_unless($confirmed, 422,
            'Ce lien de confirmation est invalide ou a expire. Demandez-en un nouveau.');

        return response()->json([
            'data' => ['confirme' => true],
        ]);
    }

    /** Sends the confirmation link again, for a message lost or expired. */
    public function resendVerification(
        Request $request,
        EmailVerificationService $verification,
    ): JsonResponse {
        $data = $request->validate(['email' => ['required', 'email']]);

        $user = User::where('email', $data['email'])->first();

        // The same answer either way: whether an address is registered is
        // not something an unauthenticated caller gets to find out.
        if ($user !== null && $user->email_verified_at === null) {
            $verification->send($user);
        }

        return response()->json([
            'data' => ['envoye' => true],
        ]);
    }

    /**
     * Activates an account created by an agent, using a single-use code.
     *
     * Only the hash is stored, so a leaked database does not hand out working
     * codes, and the code is spent whether or not it is reused.
     */
    public function activate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email'],
            'code' => ['required', 'string'],
            'password' => self::PASSWORD_RULES,
        ]);

        $user = User::where('email', $data['email'])->first();
        abort_if($user === null, 404, 'Compte introuvable.');

        $row = DB::table('activation_codes')
            ->where('user_id', $user->id)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->orderByDesc('id')
            ->first();

        if ($row === null || ! Hash::check($data['code'], $row->code_hash)) {
            throw ValidationException::withMessages([
                'code' => ['Code invalide ou expiré.'],
            ]);
        }

        DB::transaction(function () use ($row, $user, $data) {
            DB::table('activation_codes')->where('id', $row->id)->update([
                'used_at' => now(),
                'updated_at' => now(),
            ]);

            $user->forceFill([
                'password' => Hash::make($data['password']),
                'statut' => 'valide',
                'email_verified_at' => now(),
            ])->save();
        });

        return response()->json([
            'data' => [
                'token' => $user->createToken('web')->plainTextToken,
                'user' => $this->present($user),
            ],
        ]);
    }

    /** @return array<string, mixed>|null */
    private function present(?User $user): ?array
    {
        if ($user === null) {
            return null;
        }

        $parts = preg_split('/\s+/', trim((string) $user->name)) ?: [];
        $seeker = JobSeeker::where('user_id', $user->id)->first();
        $employer = DB::table('employer_users')
            ->join('employers', 'employers.id', '=', 'employer_users.employer_id')
            ->where('employer_users.user_id', $user->id)
            ->value('employers.identifiant_employeur');

        return [
            'userId' => (string) $user->id,
            'prenom' => $parts[0] ?? '',
            'nom' => count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : '',
            'email' => $user->email,
            'role' => $user->role,
            'statut' => $user->statut,
            // null means national scope, which is what the frontend expects.
            'regionCode' => $user->region?->code,
            'bureau' => $user->office?->nom,
            'publicId' => $seeker?->identifiant_anpe ?? $employer,
        ];
    }

    private function nextEmployerIdentifier(): string
    {
        $year = now()->year;
        $prefix = sprintf('EMP-NE-%d-', $year);

        $highest = Employer::where('identifiant_employeur', 'like', $prefix.'%')
            ->orderByDesc('identifiant_employeur')
            ->value('identifiant_employeur');

        $next = $highest
            ? ((int) substr($highest, strlen($prefix))) + 1
            : 1;

        return $prefix.sprintf('%05d', $next);
    }

    private function nextSeekerIdentifier(): string
    {
        $year = now()->year;
        $prefix = sprintf('ANPE-NE-%d-', $year);

        // Counting this year's rows gave a number that was already taken
        // whenever a seeker had been removed, or carried a created_at from
        // another year: the count fell behind the identifiers in use and
        // the insert died on the unique index. The highest number actually
        // issued is what the next one must follow.
        $highest = JobSeeker::where('identifiant_anpe', 'like', $prefix.'%')
            ->orderByDesc('identifiant_anpe')
            ->value('identifiant_anpe');

        $next = $highest
            ? ((int) substr($highest, strlen($prefix))) + 1
            : 1;

        return $prefix.sprintf('%06d', $next);
    }
}
