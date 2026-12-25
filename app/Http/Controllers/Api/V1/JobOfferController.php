<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\ActivityLog;
use App\Http\Controllers\Controller;
use App\Http\Resources\JobOfferResource;
use App\Models\ContractType;
use App\Models\JobOffer;
use App\Models\QualificationLevel;
use App\Models\Region;
use App\Models\Sector;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Job offers.
 *
 * Two listings rather than one with a flag: the public listing may only ever
 * return published offers, and making that a separate action means no filter
 * mistake can leak a draft onto the public site.
 */
class JobOfferController extends Controller
{
    /** Columns a client may sort by, so `sort` cannot reach arbitrary SQL. */
    private const SORTABLE = [
        'created_at', 'date_publication', 'date_limite', 'intitule', 'statut',
    ];

    /** Staff listing: every status, scoped to the caller's region. */
    public function index(Request $request): JsonResponse
    {
        $query = $this->baseQuery($request);

        $user = $request->user();
        if ($user?->region_id !== null) {
            $query->where('job_offers.region_id', $user->region_id);
        }

        return $this->paginate($request, $query);
    }

    /** Public listing: published offers only. */
    public function publicIndex(Request $request): JsonResponse
    {
        return $this->paginate($request, $this->baseQuery($request)->published());
    }

    public function show(string $reference): JsonResponse
    {
        $offer = JobOffer::with([
            'employer.sector', 'sector', 'region', 'contractType',
            'qualificationLevel', 'skills',
        ])
            ->withCount('applications')
            ->where('reference', $reference)
            ->firstOrFail();

        return response()->json(['data' => new JobOfferResource($offer)]);
    }

    /** Offers close to this one: same sector, same region first. */
    public function similar(string $reference): JsonResponse
    {
        $offer = JobOffer::where('reference', $reference)->firstOrFail();

        $similar = JobOffer::with([
            'employer.sector', 'sector', 'region', 'contractType',
            'qualificationLevel', 'skills',
        ])
            ->withCount('applications')
            ->published()
            ->where('id', '!=', $offer->id)
            ->where('sector_id', $offer->sector_id)
            ->orderByRaw('CASE WHEN region_id = ? THEN 0 ELSE 1 END', [$offer->region_id])
            ->orderByDesc('date_publication')
            ->limit(4)
            ->get();

        return response()->json(['data' => JobOfferResource::collection($similar)]);
    }

    /**
     * Facet counts for the public filter sidebar.
     *
     * Counted in the database rather than by loading the offers, so the cost
     * does not grow with the catalogue.
     */
    public function facets(): JsonResponse
    {
        // Aliased, because pluck() needs a readable column name: a raw
        // count(*) expression cannot be read back off the result row.
        $count = fn (string $table, string $column) => JobOffer::published()
            ->join($table, "{$table}.id", '=', "job_offers.{$column}")
            ->groupBy("{$table}.code")
            ->selectRaw("{$table}.code as code, count(*) as total")
            ->pluck('total', 'code');

        return response()->json([
            'secteurs' => $count('sectors', 'sector_id'),
            'regions' => $count('regions', 'region_id'),
            'types_contrat' => $count('contract_types', 'contract_type_id'),
            'niveaux_etudes' => $count('qualification_levels', 'qualification_level_id'),
            'total' => JobOffer::published()->count(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'intitule' => ['required', 'string', 'max:255'],
            'secteur' => ['required', 'string', 'exists:sectors,code'],
            'region_code' => ['required', 'string', 'exists:regions,code'],
            'type_contrat' => ['required', 'string', 'exists:contract_types,code'],
            'niveau_etudes' => ['required', 'string', 'exists:qualification_levels,code'],
            'lieu' => ['nullable', 'string', 'max:255'],
            'nombre_postes' => ['required', 'integer', 'min:1', 'max:999'],
            'salaire_min' => ['nullable', 'integer', 'min:0'],
            'salaire_max' => ['nullable', 'integer', 'min:0', 'gte:salaire_min'],
            'experience' => ['nullable', 'string', 'max:32'],
            // An offer job seekers will read needs a description, and the
            // form has always asked for one: only the API did not.
            'description' => ['required', 'string'],
            'competences' => ['nullable', 'string', 'max:1000'],
            'missions' => ['nullable', 'array'],
            'profil_recherche' => ['nullable', 'array'],
            'date_limite' => ['nullable', 'date', 'after:today'],
        ]);

        // A user belongs to an employer through the employer_users pivot.
        $employer = DB::table('employer_users')
            ->where('user_id', $request->user()?->id)
            ->value('employer_id');

        $offer = JobOffer::create([
            'reference' => $this->nextReference(),
            'employer_id' => $employer,
            'intitule' => $data['intitule'],
            'sector_id' => Sector::where('code', $data['secteur'])->value('id'),
            'region_id' => Region::where('code', $data['region_code'])->value('id'),
            'contract_type_id' => ContractType::where('code', $data['type_contrat'])->value('id'),
            'qualification_level_id' => QualificationLevel::where('code', $data['niveau_etudes'])->value('id'),
            'lieu' => $data['lieu'] ?? null,
            'nombre_postes' => $data['nombre_postes'],
            'salaire_min' => $data['salaire_min'] ?? null,
            'salaire_max' => $data['salaire_max'] ?? null,
            'experience' => $data['experience'] ?? null,
            'description' => $data['description'] ?? null,
            'missions' => $data['missions'] ?? [],
            'profil_recherche' => $data['profil_recherche'] ?? [],
            // A new offer always awaits validation: an employer cannot publish
            // straight to the public site.
            'statut' => 'en_attente',
            'date_limite' => $data['date_limite'] ?? null,
        ]);

        // The skills an offer requires carry 40% of the matching score
        // (§9.3). They were accepted by the form and dropped here, so a
        // new offer could never match anyone.
        $this->syncSkills($offer, $data['competences'] ?? null);

        return response()->json(
            ['data' => new JobOfferResource($this->reload($offer))],
            201,
        );
    }

    /**
     * Stores the skills an offer asks for, as the form sends them.
     *
     * A comma-separated line, since that is how an employer writes them;
     * each is matched to the reference list where it exists, so the
     * matching engine can score on a known skill rather than free text.
     */
    private function syncSkills(JobOffer $offer, ?string $competences): void
    {
        if ($competences === null) {
            return;
        }

        $names = collect(explode(',', $competences))
            ->map(fn (string $name) => trim($name))
            ->filter()
            ->unique()
            ->values();

        DB::table('job_offer_skills')->where('job_offer_id', $offer->id)->delete();

        foreach ($names as $name) {
            $skillId = DB::table('skills')
                ->whereRaw('lower(nom) = ?', [mb_strtolower($name)])
                ->value('id');

            // A skill the reference list does not hold is added to it.
            // The matching engine reads the offer's skills through the
            // list (§9.3), so one left outside it would score nothing,
            // and the list is meant to grow from what is actually asked
            // for — an administrator renames or merges entries later.
            $skillId ??= DB::table('skills')->insertGetId([
                'nom' => $name,
                'sector_id' => $offer->sector_id,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('job_offer_skills')->insert([
                'job_offer_id' => $offer->id,
                'skill_id' => $skillId,
                'nom' => $name,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function update(Request $request, string $reference): JsonResponse
    {
        $offer = JobOffer::where('reference', $reference)->firstOrFail();

        // The route carried auth:sanctum alone, so any signed-in account
        // could rewrite any employer's offer.
        $this->authoriseOwnership($request, $offer);

        $data = $request->validate([
            'intitule' => ['sometimes', 'string', 'max:255'],
            'lieu' => ['sometimes', 'nullable', 'string', 'max:255'],
            'nombre_postes' => ['sometimes', 'integer', 'min:1', 'max:999'],
            'salaire_min' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'salaire_max' => ['sometimes', 'nullable', 'integer', 'min:0'],
            'description' => ['sometimes', 'nullable', 'string'],
            'missions' => ['sometimes', 'array'],
            'profil_recherche' => ['sometimes', 'array'],
            'date_limite' => ['sometimes', 'nullable', 'date'],
        ]);

        $offer->update($data);

        return response()->json(['data' => new JobOfferResource($this->reload($offer))]);
    }

    /**
     * Lifecycle transitions. A refusal must carry a reason, because the
     * employer is told why.
     */
    public function changeStatus(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            // The six of §9.1, plus 'rejetee' for an offer a conseiller
            // refuses. 'suspendue' and 'cloturee' were missing, so an
            // employer could not hide a post temporarily or close one
            // whose recruitment had finished.
            'statut' => ['required', 'string',
                'in:brouillon,en_attente,publiee,suspendue,cloturee,rejetee,archivee'],
            'motif' => ['required_if:statut,rejetee', 'nullable', 'string', 'max:1000'],
        ]);

        $offer = JobOffer::where('reference', $reference)->firstOrFail();

        $this->authoriseOwnership($request, $offer);

        // Publishing and refusing are the agency's call — §6.2 puts an
        // offer in front of a conseiller before it goes public. An
        // employer may withdraw their own offer or return it to draft,
        // which is what the screens actually offer them.
        if (in_array($request->user()?->role, ['employeur'], true)) {
            // §9.1: the employer prepares, submits, suspends, closes
            // and archives. Publishing and refusing stay with the
            // conseiller.
            abort_unless(
                in_array($data['statut'], [
                    'brouillon', 'en_attente', 'suspendue', 'cloturee', 'archivee',
                ], true),
                403,
                "La publication d'une offre releve d'un conseiller ANPE.",
            );
        }

        $before = $offer->statut;

        $offer->update([
            'statut' => $data['statut'],
            'valide_par' => $request->user()?->id,
            'date_publication' => $data['statut'] === 'publiee'
                ? ($offer->date_publication ?? now())
                : $offer->date_publication,
        ]);

        // §10 counts offers ruled on per agent. ActivityLog ignores an
        // employer moving their own offer, so only staff decisions count.
        ActivityLog::record(
            $request,
            ActivityLog::OFFER_VALIDATION,
            'Offre : ' . $before . ' -> ' . $data['statut'],
            $offer->reference,
        );

        // job_offers carries no motif column: the reason for a decision lives
        // in the append-only audit log, which already records the change and
        // who made it.
        DB::table('audit_logs')->insert([
            'user_id' => $request->user()?->id,
            'utilisateur' => $request->user()?->name,
            'role' => $request->user()?->role,
            'action' => 'offre.changement_statut',
            'module' => 'offres',
            'entite' => $offer->reference,
            'valeurs_avant' => json_encode(['statut' => $before]),
            'valeurs_apres' => json_encode([
                'statut' => $data['statut'],
                'motif' => $data['motif'] ?? null,
            ]),
            'adresse_ip' => $request->ip(),
            'criticite' => $data['statut'] === 'rejetee' ? 'moyenne' : 'faible',
            'effectue_at' => now(),
            'created_at' => now(),
        ]);

        return response()->json(['data' => new JobOfferResource($this->reload($offer))]);
    }

    /**
     * Who may act on an offer.
     *
     * The employer that published it, through the employer_users pivot
     * that /me/employer reads, and staff. A job seeker never may.
     */
    private function authoriseOwnership(Request $request, JobOffer $offer): void
    {
        $user = $request->user();
        abort_if($user === null, 403, 'Action non autorisee.');

        if ($user->role === 'employeur') {
            $employerIds = DB::table('employer_users')
                ->where('user_id', $user->id)
                ->pluck('employer_id');

            abort_unless(
                $employerIds->contains($offer->employer_id),
                403,
                "Cette offre n'est pas la votre.",
            );

            return;
        }

        abort_if(
            $user->role === 'demandeur',
            403,
            "Un demandeur d'emploi ne peut pas modifier une offre.",
        );
    }

    // ------------------------------------------------------------- helpers

    private function baseQuery(Request $request)
    {
        $query = JobOffer::with([
            'employer.sector', 'sector', 'region', 'contractType',
            'qualificationLevel', 'skills',
        ])->withCount('applications');

        if ($search = $request->string('search')->trim()->value()) {
            $query->where(function ($inner) use ($search) {
                $inner->where('intitule', 'ilike', "%{$search}%")
                    ->orWhere('description', 'ilike', "%{$search}%")
                    ->orWhere('reference', 'ilike', "%{$search}%");
            });
        }

        // ?filter[secteur]=btp — the shape the frontend's ListParams sends.
        $filters = $request->input('filter', []);
        $byCode = [
            'secteur' => ['sectors', 'sector_id'],
            'region_code' => ['regions', 'region_id'],
            'type_contrat' => ['contract_types', 'contract_type_id'],
            'niveau_etudes' => ['qualification_levels', 'qualification_level_id'],
        ];

        foreach ($byCode as $key => [$table, $column]) {
            if (! empty($filters[$key])) {
                $query->whereIn($column, DB::table($table)
                    ->whereIn('code', (array) $filters[$key])
                    ->pluck('id'));
            }
        }

        if (! empty($filters['statut'])) {
            $query->whereIn('statut', (array) $filters['statut']);
        }

        // JSON:API sort: "-created_at" means descending.
        $sort = $request->string('sort')->value() ?: '-created_at';
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $column = ltrim($sort, '-');

        if (! in_array($column, self::SORTABLE, true)) {
            $column = 'created_at';
            $direction = 'desc';
        }

        return $query->orderBy("job_offers.{$column}", $direction);
    }

    private function paginate(Request $request, $query): JsonResponse
    {
        $perPage = min(max((int) $request->integer('per_page', 10), 1), 100);

        return response()->json(
            JobOfferResource::collection($query->paginate($perPage)->withQueryString())
                ->response()
                ->getData(true)
        );
    }

    private function reload(JobOffer $offer): JobOffer
    {
        return $offer->load([
            'employer.sector', 'sector', 'region', 'contractType',
            'qualificationLevel', 'skills',
        ])->loadCount('applications');
    }

    /** OE-<year>-<sequence>, matching the reference shown in the interface. */
    private function nextReference(): string
    {
        $year = now()->year;
        $count = JobOffer::whereYear('created_at', $year)->count();

        return sprintf('OE-%d-%05d', $year, $count + 1);
    }
}
