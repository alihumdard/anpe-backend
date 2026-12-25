<?php

use App\Http\Controllers\Api\V1\ApplicationController;
use App\Http\Controllers\Api\V1\AuditController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\CardController;
use App\Http\Controllers\Api\V1\SeekerDocumentController;
use App\Http\Controllers\Api\V1\ReferenceDataController;
use App\Http\Controllers\Api\V1\StaffAccountController;
use App\Http\Controllers\Api\V1\SupervisionController;
use App\Http\Controllers\Api\V1\VisaController;
use App\Http\Controllers\Api\V1\VisaDocumentController;
use App\Http\Controllers\Api\V1\CvController;
use App\Http\Controllers\Api\V1\EmployerController;
use App\Http\Controllers\Api\V1\JobOfferController;
use App\Http\Controllers\Api\V1\JobSeekerController;
use App\Http\Controllers\Api\V1\ExportController;
use App\Http\Controllers\Api\V1\StatsController;
use App\Http\Controllers\Api\V1\ValidationController;
use App\Services\DocumentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

/*
|--------------------------------------------------------------------------
| ANPE API — /api/v1
|--------------------------------------------------------------------------
|
| Milestone 1 establishes the versioned prefix, the reference-data endpoints
| the frontend already calls, and the authenticated user route. The business
| endpoints land in M2–M5; their paths are already fixed by the frontend's
| services layer, which was written against this contract.
|
*/

Route::prefix('v1')->group(function () {
    // Confirms the API, the database and the seeded reference data are live.
    Route::get('/health', function () {
        return response()->json([
            'status' => 'ok',
            'service' => 'ANPE API',
            'version' => 'v1',
            'database' => [
                'connection' => config('database.default'),
                'name' => DB::connection()->getDatabaseName(),
                'tables' => count(DB::select(
                    "SELECT tablename FROM pg_tables WHERE schemaname='public'"
                )),
            ],
            'reference_data' => [
                'regions' => DB::table('regions')->count(),
                'sectors' => DB::table('sectors')->count(),
                'qualification_levels' => DB::table('qualification_levels')->count(),
                'contract_types' => DB::table('contract_types')->count(),
                'visa_workflow_steps' => DB::table('visa_workflow_steps')->count(),
            ],
        ]);
    });

    /*
     * Reference data. These feed the filter controls the frontend already
     * renders, so they return the same shapes config/ holds today.
     */
    Route::get('/reference/regions', fn () => response()->json([
        'data' => DB::table('regions')->orderBy('nom')->get(['code', 'nom']),
    ]));

    Route::get('/reference/sectors', fn () => response()->json([
        'data' => DB::table('sectors')->orderBy('nom')->get(['code', 'nom']),
    ]));

    Route::get('/reference/qualification-levels', fn () => response()->json([
        'data' => DB::table('qualification_levels')->orderBy('rang')->get(['code', 'nom', 'rang']),
    ]));

    Route::get('/reference/contract-types', fn () => response()->json([
        'data' => DB::table('contract_types')->orderBy('id')->get(['code', 'nom']),
    ]));

    // The administrator-configurable matching weights (§9.3). The total is
    // returned so a client can show, and enforce, the 100 % rule.
    Route::get('/admin/matching', fn () => response()->json([
        'data' => [
            'ponderations' => DB::table('matching_weights')->pluck('poids', 'critere'),
            'total' => (int) DB::table('matching_weights')->sum('poids'),
        ],
    ]));

    // The configurable work-visa circuit (§9.5).
    Route::get('/admin/visa-workflow', fn () => response()->json([
        'data' => [
            'etapes' => DB::table('visa_workflow_steps')
                ->orderBy('ordre')
                ->get(['ordre', 'code', 'libelle', 'acteur', 'delai_jours', 'automatique']),
            'documents_requis' => DB::table('visa_required_documents')
                ->orderBy('id')
                ->get(['code', 'libelle', 'obligatoire']),
        ],
    ]));

    /*
     * The permission matrix (section 5.3).
     *
     * Shaped as the administration screen reads it: the roles with their
     * headcounts, and one row per permission. Grouped by permission alone,
     * the screen was left to count the accounts itself.
     */
    Route::get('/admin/roles', function () {
        $counts = DB::table('users')
            ->whereNull('deleted_at')
            ->groupBy('role')
            ->selectRaw('role, count(*) as total')
            ->pluck('total', 'role');

        $rows = DB::table('role_permissions')
            ->orderBy('permission')
            ->get(['role', 'permission', 'autorise']);

        return response()->json([
            'data' => [
                'roles' => $rows->pluck('role')->unique()->values()
                    ->map(fn ($role) => [
                        'role' => $role,
                        'utilisateurs' => (int) ($counts[$role] ?? 0),
                    ]),
                'features' => $rows->groupBy('permission')
                    ->map(fn ($group, $permission) => [
                        'feature' => $permission,
                        'roles' => $group->pluck('autorise', 'role')
                            ->map(fn ($value) => (bool) $value),
                    ])
                    ->values(),
            ],
        ]);
    });

    /*
     * Public verification of a generated document or an ANPE card. The token
     * is signed, carries no personal data, and the response deliberately
     * discloses only enough to confirm authenticity.
     */
    Route::get('/verification/{token}', function (string $token, DocumentService $documents) {
        $subject = $documents->resolveToken($token);

        if ($subject === null) {
            return response()->json([
                'data' => ['valide' => false, 'motif' => 'Code de vérification invalide.'],
            ], 404);
        }

        $document = DB::table('generated_documents')->where('qr_token', $token)->first();

        if ($document === null) {
            return response()->json([
                'data' => ['valide' => false, 'motif' => 'Document introuvable.'],
            ], 404);
        }

        return response()->json([
            'data' => [
                'valide' => true,
                'type' => $document->type,
                'reference' => $document->reference,
                'genere_at' => $document->genere_at,
            ],
        ]);
    })->where('token', '.*');

    // The documents the agency has issued, newest first. There was no way
    // to list them, so a generated PDF could only be fetched by someone who
    // already knew its reference.
    Route::middleware('auth:sanctum')->get('/documents', function (Request $request) {
        $rows = DB::table('generated_documents')
            ->orderByDesc('genere_at')
            ->limit(100)
            ->get(['type', 'reference', 'genere_at', 'qr_token']);

        return response()->json([
            'data' => $rows->map(fn ($row) => [
                'id' => $row->reference,
                'type' => $row->type,
                'reference' => $row->reference,
                'genere_at' => $row->genere_at,
                'qr_token' => $row->qr_token,
            ]),
        ]);
    });

    // Generates one of the four templates (T1-T4) and returns its reference.
    // Protected: only a signed-in agent may issue a document.
    Route::middleware('auth:sanctum')->post(
        '/documents/{type}',
        function (Request $request, string $type, DocumentService $documents) {
            $payload = $request->validate([
                'donnees' => ['required', 'array'],
                'visa_application_id' => ['nullable', 'integer'],
            ]);

            $result = $documents->generate(
                $type,
                $payload['donnees'],
                $payload['visa_application_id'] ?? null,
            );

            return response()->json(['data' => $result], 201);
        },
    );

    // Streams a generated PDF from the private disk.
    Route::middleware('auth:sanctum')->get('/documents/{reference}/fichier', function (string $reference) {
        $document = DB::table('generated_documents')->where('reference', $reference)->first();

        abort_if($document === null, 404, 'Document introuvable.');

        return Storage::disk('local')->download($document->chemin, basename($document->chemin));
    })->where('reference', '.*');

    /*
     |----------------------------------------------------------------------
     | Offers
     |----------------------------------------------------------------------
     |
     | The public listing is a separate action from the staff listing, so no
     | filter mistake can put a draft offer on the public site.
     */
    Route::get('/offers/public', [JobOfferController::class, 'publicIndex']);
    Route::get('/offers/facets', [JobOfferController::class, 'facets']);
    Route::get('/offers/{reference}/similar', [JobOfferController::class, 'similar']);

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/offers', [JobOfferController::class, 'index']);
        Route::post('/offers', [JobOfferController::class, 'store']);
        Route::patch('/offers/{reference}/status', [JobOfferController::class, 'changeStatus']);
        Route::patch('/offers/{reference}', [JobOfferController::class, 'update']);
    });

    // Declared last: a literal segment above must win over this wildcard.
    Route::get('/offers/{reference}', [JobOfferController::class, 'show']);

    /*
     |----------------------------------------------------------------------
     | Applications and the validation queue
     |----------------------------------------------------------------------
     */
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/applications', [ApplicationController::class, 'index']);

        // A job seeker applies to a published offer.
        Route::post('/applications', [ApplicationController::class, 'store']);
        Route::get('/applications/{reference}', [ApplicationController::class, 'show']);
        Route::patch('/applications/{reference}/status', [ApplicationController::class, 'changeStatus']);

        Route::get('/validation/counts', [ValidationController::class, 'counts'])->middleware('permission:valider_comptes');
        Route::get('/validation', [ValidationController::class, 'index'])->middleware('permission:valider_comptes');
        Route::patch('/validation/{reference}', [ValidationController::class, 'decide'])->middleware('permission:valider_comptes');
    });

    /*
     |----------------------------------------------------------------------
     | People and statistics
     |----------------------------------------------------------------------
     */
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/me/job-seeker', [JobSeekerController::class, 'me']);
        Route::get('/me/employer', [EmployerController::class, 'me']);

        Route::get('/job-seekers', [JobSeekerController::class, 'index']);
        Route::get('/job-seekers/{identifier}/dashboard', [JobSeekerController::class, 'dashboard']);
        Route::get('/job-seekers/{identifier}/recommended-offers', [JobSeekerController::class, 'recommendedOffers']);
        Route::get('/job-seekers/{identifier}', [JobSeekerController::class, 'show']);

        Route::patch('/job-seekers/{identifier}', [JobSeekerController::class, 'update']);

        // S08 — the four CV sections. The section is a path segment so the
        // four behave identically and gain validation in one place.
        Route::get('/job-seekers/{identifier}/cv/pdf', [CvController::class, 'pdf']);
        Route::get('/job-seekers/{identifier}/cv/{section}', [CvController::class, 'index']);
        Route::post('/job-seekers/{identifier}/cv/{section}', [CvController::class, 'store']);
        Route::patch('/job-seekers/{identifier}/cv/{section}/{id}', [CvController::class, 'update']);
        Route::delete('/job-seekers/{identifier}/cv/{section}/{id}', [CvController::class, 'destroy']);

        // S09 — the seeker's own supporting documents.
        Route::get('/job-seekers/{identifier}/documents', [SeekerDocumentController::class, 'index']);
        Route::post('/job-seekers/{identifier}/documents', [SeekerDocumentController::class, 'store']);
        Route::get('/job-seekers/{identifier}/documents/{id}/fichier', [SeekerDocumentController::class, 'download']);
        Route::delete('/job-seekers/{identifier}/documents/{id}', [SeekerDocumentController::class, 'destroy']);
        // Ruling on a filed document is a counsellor's act; the method
        // refuses a seeker acting on their own papers.
        Route::patch('/job-seekers/{identifier}/documents/{id}', [SeekerDocumentController::class, 'decide'])
            ->middleware('permission:valider_comptes');

        Route::get('/employers', [EmployerController::class, 'index'])->middleware('permission:valider_comptes');
        Route::get('/employers/{identifier}/dashboard', [EmployerController::class, 'dashboard']);
        Route::get('/employers/{identifier}/users', [EmployerController::class, 'users']);

        Route::get('/stats/dashboard', [StatsController::class, 'dashboard'])->middleware('permission:voir_statistiques');

        // §8.2 and §10: every indicator can be taken away as a spreadsheet
        // or a PDF. Scope follows the dashboard's, so an export can never
        // show more than the screen it came from.
        Route::get('/exports/{set}', [ExportController::class, 'index'])
            ->middleware('permission:voir_statistiques');
    });

    /*
     |----------------------------------------------------------------------
     | Authentication
     |----------------------------------------------------------------------
     |
     | Bearer tokens, not session cookies: the frontend is a separate origin
     | holding its session in localStorage.
     */
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/activate', [AuthController::class, 'activate']);

    // §6.1 — confirming a self-registered address. Throttled per §8.1: the
    // resend endpoint sends mail to an address the caller names, so without
    // a limit it is a way to flood someone's inbox.
    Route::post('/auth/verify-email', [AuthController::class, 'verifyEmail'])
        ->middleware('throttle:10,1');
    Route::post('/auth/resend-verification', [AuthController::class, 'resendVerification'])
        ->middleware('throttle:3,10');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/auth/logout', [AuthController::class, 'logout']);
        Route::get('/auth/me', [AuthController::class, 'me']);
    });

    /*
     |----------------------------------------------------------------------
     | Supervision, audit and staff accounts
     |----------------------------------------------------------------------
     */
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/supervision/summary', [SupervisionController::class, 'summary'])->middleware('permission:superviser_agents');
        Route::get('/supervision/agents/{matricule}/report', [SupervisionController::class, 'report'])->middleware('permission:superviser_agents');
        Route::get('/supervision/agents', [SupervisionController::class, 'agents'])->middleware('permission:superviser_agents');

        Route::get('/admin/audit/summary', [AuditController::class, 'summary'])->middleware('permission:gerer_comptes_agents');
        Route::get('/admin/audit', [AuditController::class, 'index'])->middleware('permission:gerer_comptes_agents');

        Route::get('/admin/users/summary', [StaffAccountController::class, 'summary'])->middleware('permission:gerer_comptes_agents');
        Route::get('/admin/users', [StaffAccountController::class, 'index'])->middleware('permission:gerer_comptes_agents');
        Route::post('/admin/users', [StaffAccountController::class, 'store'])->middleware('permission:gerer_comptes_agents');
        Route::post('/admin/users/{matricule}/activation-code', [StaffAccountController::class, 'activationCode'])->middleware('permission:gerer_comptes_agents');
        Route::patch('/admin/users/{matricule}', [StaffAccountController::class, 'update'])->middleware('permission:gerer_comptes_agents');

        // M2 — administration of the reference lists. They drive the filters
        // and forms platform-wide, so only the administrator may change them.
        Route::get('/admin/reference/{list}', [ReferenceDataController::class, 'index'])->middleware('permission:parametres_circuits');
        Route::post('/admin/reference/{list}', [ReferenceDataController::class, 'store'])->middleware('permission:parametres_circuits');
        Route::patch('/admin/reference/{list}/{id}', [ReferenceDataController::class, 'update'])->middleware('permission:parametres_circuits');
        Route::delete('/admin/reference/{list}/{id}', [ReferenceDataController::class, 'destroy'])->middleware('permission:parametres_circuits');
    });

    /*
     |----------------------------------------------------------------------
     | Work visas
     |----------------------------------------------------------------------
     */
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/visas', [VisaController::class, 'index']);
        Route::post('/visas', [VisaController::class, 'store']);
        Route::patch('/visas/{reference}/actions', [VisaController::class, 'act']);

        // The pieces filed against a file — the §9.5 step 2 control.
        // These sit before the {reference} route so "documents" is not
        // swallowed as a reference.
        Route::get('/visas/{reference}/documents', [VisaDocumentController::class, 'index']);
        Route::post('/visas/{reference}/documents', [VisaDocumentController::class, 'store']);
        Route::get('/visas/{reference}/documents/{id}/download', [VisaDocumentController::class, 'download']);
        Route::patch('/visas/{reference}/documents/{id}', [VisaDocumentController::class, 'decide']);

        Route::get('/visas/{reference}', [VisaController::class, 'show']);
    });

    /*
     |----------------------------------------------------------------------
     | ANPE cards
     |----------------------------------------------------------------------
     */
    // Public: answers by card number or by the token a QR carries, and
    // discloses no personal data beyond a given name and an initial.
    Route::get('/verify/{identifier}', [CardController::class, 'verify'])
        ->where('identifier', '.*');

    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/cards', [CardController::class, 'index']);
        Route::post('/cards', [CardController::class, 'store']);
        Route::patch('/cards/{numero}', [CardController::class, 'update']);

        // The card as a PDF. The holder's own details come from the card
        // itself rather than from the request, so a caller cannot print a
        // card carrying a name the agency never issued.
        Route::get('/cards/{numero}/pdf', [CardController::class, 'pdf'])
            ->where('numero', '.*');
    });

    // Sanctum-protected: the signed-in user. Business endpoints will sit
    // behind this same middleware.
    Route::middleware('auth:sanctum')->get('/me', fn (Request $request) => response()->json([
        'data' => $request->user(),
    ]));
});
