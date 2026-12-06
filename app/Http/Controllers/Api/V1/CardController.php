<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\AnpeCard;
use App\Models\JobSeeker;
use App\Services\DocumentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The ANPE card (section 9.4).
 *
 * Version 1 carries a signed QR token only; NFC is a Version 3 option. The
 * card's PDF is produced at issue and its token is what the public
 * verification page resolves.
 */
class CardController extends Controller
{
    public function __construct(private readonly DocumentService $documents)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $query = AnpeCard::with(['jobSeeker.user', 'jobSeeker.region']);

        // A regional agent sees their own region's cards.
        $user = $request->user();
        if ($user?->region_id !== null) {
            $query->whereHas('jobSeeker', fn ($q) => $q->where('region_id', $user->region_id));
        }

        if ($search = $request->string('search')->trim()->value()) {
            $query->where(function ($inner) use ($search) {
                $inner->where('numero', 'ilike', "%{$search}%")
                    ->orWhereHas('jobSeeker.user', fn ($q) => $q->where('name', 'ilike', "%{$search}%"));
            });
        }

        $filters = $request->input('filter', []);

        if (! empty($filters['statut'])) {
            $query->whereIn('statut', (array) $filters['statut']);
        }

        $perPage = min(max((int) $request->integer('per_page', 10), 1), 100);
        $page = $query->orderByDesc('date_emission')->paginate($perPage)->withQueryString();

        return response()->json([
            'data' => collect($page->items())->map(fn (AnpeCard $card) => $this->present($card)),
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
     * Issues a card to a validated job seeker.
     *
     * An account still awaiting validation cannot hold one: the card is the
     * agency's attestation, and attesting to an unchecked registration would
     * be worth nothing.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'demandeur_id' => ['required', 'string', 'exists:job_seekers,identifiant_anpe'],
        ]);

        $seeker = JobSeeker::with(['user', 'region', 'qualificationLevel'])
            ->where('identifiant_anpe', $data['demandeur_id'])
            ->firstOrFail();

        abort_unless(
            $seeker->user?->statut === 'valide',
            422,
            'Le compte du demandeur n est pas encore valide.',
        );

        $existing = AnpeCard::where('job_seeker_id', $seeker->id)
            ->where('statut', 'active')
            ->first();

        abort_if($existing !== null, 422, 'Ce demandeur possede deja une carte active.');

        $card = DB::transaction(function () use ($seeker, $request) {
            $card = AnpeCard::create([
                'job_seeker_id' => $seeker->id,
                'numero' => $seeker->identifiant_anpe,
                'qr_token' => $this->documents->mintToken('carte_anpe', $seeker->id),
                'statut' => 'active',
                'date_emission' => now()->toDateString(),
                'date_expiration' => now()
                    ->addMonths((int) config('anpe.carte_validite_mois', 12))
                    ->toDateString(),
            ]);

            $parts = preg_split('/\s+/', trim((string) $seeker->user?->name)) ?: [];

            $document = $this->documents->generate('carte_anpe', [
                'numero' => $card->numero,
                'titulaire' => $seeker->user?->name ?? '',
                'date_naissance' => $seeker->date_naissance?->format('d/m/Y') ?? '',
                'region' => $seeker->region?->nom ?? '',
                'qualification' => $seeker->qualificationLevel?->nom ?? '',
                'date_emission' => $card->date_emission->format('d/m/Y'),
                'date_expiration' => $card->date_expiration->format('d/m/Y'),
            ]);

            // The PDF's own token is the one the public page resolves, so the
            // card carries it rather than the one minted above.
            $card->update([
                'qr_token' => $document['qr_token'],
                'pdf_chemin' => $document['chemin'],
            ]);

            DB::table('audit_logs')->insert([
                'user_id' => $request->user()?->id,
                'utilisateur' => $request->user()?->name,
                'role' => $request->user()?->role,
                'action' => 'carte.emission',
                'module' => 'cartes',
                'entite' => $card->numero,
                'valeurs_apres' => json_encode(['statut' => 'active']),
                'adresse_ip' => $request->ip(),
                'criticite' => 'moyenne',
                'effectue_at' => now(),
                'created_at' => now(),
            ]);

            unset($parts);

            return $card;
        });

        return response()->json(
            ['data' => $this->present($card->load(['jobSeeker.user', 'jobSeeker.region']))],
            201,
        );
    }

    /** Suspends, revokes or restores a card. A withdrawal states why. */
    /**
     * The card as a PDF.
     *
     * Every value comes from the card and its holder, never from the
     * request, so a caller cannot print a card carrying a name or a date
     * the agency never issued. A job seeker may fetch only their own.
     */
    public function pdf(Request $request, string $numero)
    {
        $card = AnpeCard::with(['jobSeeker.user', 'jobSeeker.region', 'jobSeeker.qualificationLevel'])
            ->where('numero', $numero)
            ->firstOrFail();

        $user = $request->user();
        if ($user?->role === 'demandeur') {
            $own = JobSeeker::where('user_id', $user->id)->value('id');
            abort_if($card->job_seeker_id !== $own, 403, 'Carte non accessible.');
        }

        $seeker = $card->jobSeeker;

        $result = $this->documents->generate('carte_anpe', [
            'numero' => $card->numero,
            'titulaire' => trim(($seeker?->user?->name ?? '')),
            'region' => $seeker?->region?->nom ?? '',
            // Dates as plain strings: a Carbon instance renders with its
            // time, so the card read "1989-12-05 00:00:00".
            'date_naissance' => $seeker?->date_naissance
                ? \Illuminate\Support\Carbon::parse($seeker->date_naissance)->format('d/m/Y')
                : '',
            'date_emission' => $card->date_emission
                ? \Illuminate\Support\Carbon::parse($card->date_emission)->format('d/m/Y')
                : '',
            'date_expiration' => $card->date_expiration
                ? \Illuminate\Support\Carbon::parse($card->date_expiration)->format('d/m/Y')
                : '',
            // The column is `nom`; `libelle` does not exist, so the card's
            // qualification row came out blank.
            'qualification' => $seeker?->qualificationLevel?->nom ?? '',
            'agence' => 'ANPE',
        ], null, $card->qr_token);

        $document = DB::table('generated_documents')
            ->where('reference', $result['reference'])
            ->first();

        return response()->download(
            storage_path('app/private/'.$document->chemin),
            basename($document->chemin),
        );
    }

    public function update(Request $request, string $numero): JsonResponse
    {
        $data = $request->validate([
            'statut' => ['required', 'in:active,suspendue,revoquee'],
            'motif' => ['required_unless:statut,active', 'nullable', 'string', 'max:1000'],
        ]);

        $card = AnpeCard::with(['jobSeeker.user', 'jobSeeker.region'])
            ->where('numero', $numero)
            ->firstOrFail();

        $before = $card->statut;
        $card->update([
            'statut' => $data['statut'],
            'motif' => $data['motif'] ?? null,
        ]);

        DB::table('audit_logs')->insert([
            'user_id' => $request->user()?->id,
            'utilisateur' => $request->user()?->name,
            'role' => $request->user()?->role,
            'action' => 'carte.' . $data['statut'],
            'module' => 'cartes',
            'entite' => $numero,
            'valeurs_avant' => json_encode(['statut' => $before]),
            'valeurs_apres' => json_encode([
                'statut' => $data['statut'],
                'motif' => $data['motif'] ?? null,
            ]),
            'adresse_ip' => $request->ip(),
            'criticite' => $data['statut'] === 'revoquee' ? 'elevee' : 'moyenne',
            'effectue_at' => now(),
            'created_at' => now(),
        ]);

        return response()->json(['data' => $this->present($card->fresh(['jobSeeker.user', 'jobSeeker.region']))]);
    }

    /**
     * Public verification.
     *
     * Answers by card number or by QR token, and discloses only what the
     * verification page needs: no national identity number, no date of
     * birth, no contact details. The surname is reduced to its initial.
     */
    public function verify(string $identifier): JsonResponse
    {
        $card = AnpeCard::with(['jobSeeker.user', 'jobSeeker.region'])
            ->where('numero', $identifier)
            ->orWhere('qr_token', $identifier)
            ->first();

        if ($card === null) {
            // Not a card: the other three templates carry their own token,
            // and the specification has every document's QR resolve here.
            // Only what the document is, never who it concerns.
            $document = DB::table('generated_documents')
                ->where('qr_token', $identifier)
                ->orWhere('reference', $identifier)
                ->first(['type', 'reference', 'genere_at']);

            if ($document !== null) {
                return response()->json([
                    'data' => [
                        'found' => true,
                        'kind' => 'document',
                        'type' => $document->type,
                        'reference' => $document->reference,
                        'date' => $document->genere_at,
                    ],
                ]);
            }

            return response()->json([
                'data' => ['found' => false, 'numero' => $identifier],
            ], 404);
        }

        $parts = preg_split('/\s+/', trim((string) $card->jobSeeker?->user?->name)) ?: [];
        $given = $parts[0] ?? '';
        $initial = isset($parts[1]) ? mb_substr($parts[1], 0, 1) . '.' : '';

        return response()->json([
            'data' => [
                'found' => true,
                'numero' => $card->numero,
                'titulaire' => trim($given . ' ' . $initial),
                'statut' => $card->statut,
                'date_expiration' => $card->date_expiration?->toDateString(),
                'region' => $card->jobSeeker?->region?->nom ?? '',
                'motif' => $card->motif,
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function present(AnpeCard $card): array
    {
        $seeker = $card->jobSeeker;
        $parts = preg_split('/\s+/', trim((string) $seeker?->user?->name)) ?: [];

        return [
            'id' => $card->numero,
            'demandeur_id' => $seeker?->identifiant_anpe ?? '',
            'prenom' => $parts[0] ?? '',
            'nom' => count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : '',
            'nin' => $seeker?->nin ?? '',
            'region_code' => $seeker?->region?->code,
            'statut' => $card->statut,
            'date_emission' => $card->date_emission?->toDateString(),
            'date_expiration' => $card->date_expiration?->toDateString(),
            'qr_token' => $card->qr_token,
            'motif' => $card->motif,
        ];
    }
}
