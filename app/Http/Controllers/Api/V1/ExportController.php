<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditTrail;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Exports of the indicators — §8.2 (`/exports`) and §10.
 *
 * §10 ends by saying every indicator can be exported to Excel and PDF, and
 * nothing could: there was no /exports route at all, so a director could
 * read the figures on screen and had no way to take them into a meeting.
 *
 * The spreadsheet is written as CSV with a byte-order mark, which Excel
 * opens natively as a spreadsheet. A real .xlsx would need a new dependency
 * on a server that also runs other people's sites, and buys nothing here:
 * these are flat tables of counts, not formulas.
 *
 * Scope follows §5.2 exactly as the dashboard does — a regional user
 * exports their own region, and cannot widen it by asking.
 */
class ExportController extends Controller
{
    /** The agency's own zone; stored timestamps are UTC. */
    private const ZONE = 'Africa/Niamey';

    /** What may be exported, and where each gets its rows. */
    private const SETS = [
        'statistiques' => 'Statistiques generales',
        'offres' => 'Offres d\'emploi',
        'demandeurs' => 'Demandeurs d\'emploi',
        'visas' => 'Dossiers de visa',
        'supervision' => 'Activite des agents',
    ];

    public function index(Request $request, string $set)
    {
        abort_unless(array_key_exists($set, self::SETS), 404, 'Export inconnu.');

        $format = $request->string('format')->lower()->value() ?: 'csv';
        abort_unless(in_array($format, ['csv', 'pdf'], true), 422,
            'Format non pris en charge : csv ou pdf.');

        $regionId = $this->scopeRegion($request);

        [$headings, $rows] = match ($set) {
            'offres' => $this->offers($regionId),
            'demandeurs' => $this->seekers($regionId),
            'visas' => $this->visas($regionId),
            'supervision' => $this->supervision($regionId),
            default => $this->statistics($regionId),
        };

        AuditTrail::record(
            $request,
            action: 'export.'.$set,
            module: 'statistiques',
            entite: $set.'.'.$format,
            apres: ['lignes' => count($rows)],
            criticite: AuditTrail::LOW,
        );

        $stamp = now()->timezone(self::ZONE)->format('Y-m-d');
        $name = "anpe-{$set}-{$stamp}";

        return $format === 'pdf'
            ? $this->pdf($name, self::SETS[$set], $headings, $rows)
            : $this->csv($name, $headings, $rows);
    }

    // ----------------------------------------------------------- the sets

    /** @return array{0: array<int, string>, 1: array<int, array<int, mixed>>} */
    private function statistics(?int $regionId): array
    {
        $scope = fn ($q, $col = 'region_id') => $regionId ? $q->where($col, $regionId) : $q;

        $rows = [
            ['Demandeurs inscrits', $scope(DB::table('job_seekers'))->count()],
            ['Employeurs', $scope(DB::table('employers'))->count()],
            ['Offres', $scope(DB::table('job_offers'))->count()],
            ['Offres publiees', $scope(DB::table('job_offers'))->where('statut', 'publiee')->count()],
            ['Candidatures', $this->seekerScopedCount('applications', $regionId)],
            ['Cartes actives', $this->seekerScopedCount('anpe_cards', $regionId, 'statut', 'active')],
            ['Dossiers de visa', $this->employerScopedCount('visa_applications', $regionId)],
        ];

        return [['Indicateur', 'Valeur'], $rows];
    }

    /** @return array{0: array<int, string>, 1: array<int, array<int, mixed>>} */
    private function offers(?int $regionId): array
    {
        $rows = DB::table('job_offers as o')
            ->leftJoin('employers as e', 'e.id', '=', 'o.employer_id')
            ->leftJoin('regions as r', 'r.id', '=', 'o.region_id')
            ->leftJoin('sectors as s', 's.id', '=', 'o.sector_id')
            ->leftJoin('contract_types as c', 'c.id', '=', 'o.contract_type_id')
            ->when($regionId, fn ($q) => $q->where('o.region_id', $regionId))
            ->orderByDesc('o.created_at')
            ->get([
                'o.reference', 'o.intitule', 'e.raison_sociale', 's.nom as secteur',
                'r.nom as region', 'c.nom as contrat', 'o.statut', 'o.created_at',
            ])
            ->map(fn ($o) => [
                $o->reference, $o->intitule, $o->raison_sociale ?? '—',
                $o->secteur ?? '—', $o->region ?? '—', $o->contrat ?? '—',
                $o->statut, $this->day($o->created_at),
            ])->all();

        return [
            ['Reference', 'Intitule', 'Employeur', 'Secteur', 'Region', 'Contrat', 'Statut', 'Depot'],
            $rows,
        ];
    }

    /**
     * Seekers, counted and listed without a name, address or telephone.
     *
     * §13 limits personal data to the roles that need it, and an export
     * leaves the platform: it is the one place where a spreadsheet of
     * citizens could end up on somebody's laptop. The identifier is enough
     * to find a file back on the platform, where access is checked.
     *
     * @return array{0: array<int, string>, 1: array<int, array<int, mixed>>}
     */
    private function seekers(?int $regionId): array
    {
        $rows = DB::table('job_seekers as j')
            ->leftJoin('users as u', 'u.id', '=', 'j.user_id')
            ->leftJoin('regions as r', 'r.id', '=', 'j.region_id')
            ->leftJoin('sectors as s', 's.id', '=', 'j.sector_id')
            ->leftJoin('qualification_levels as q', 'q.id', '=', 'j.qualification_level_id')
            ->when($regionId, fn ($q) => $q->where('j.region_id', $regionId))
            ->orderBy('j.identifiant_anpe')
            ->get([
                'j.identifiant_anpe', 'r.nom as region', 's.nom as secteur',
                'q.nom as niveau', 'j.experience', 'u.statut', 'j.created_at',
            ])
            ->map(fn ($j) => [
                $j->identifiant_anpe, $j->region ?? '—', $j->secteur ?? '—',
                $j->niveau ?? '—', $j->experience ?? '—', $j->statut ?? '—',
                $this->day($j->created_at),
            ])->all();

        return [
            ['Identifiant ANPE', 'Region', 'Secteur', 'Niveau', 'Experience', 'Statut', 'Inscription'],
            $rows,
        ];
    }

    /** @return array{0: array<int, string>, 1: array<int, array<int, mixed>>} */
    private function visas(?int $regionId): array
    {
        $rows = DB::table('visa_applications as v')
            ->leftJoin('employers as e', 'e.id', '=', 'v.employer_id')
            ->leftJoin('visa_workflow_steps as s', 's.id', '=', 'v.etape_courante_id')
            ->when($regionId, fn ($q) => $q->where('e.region_id', $regionId))
            ->orderByDesc('v.date_depot')
            ->get([
                'v.reference', 'e.raison_sociale', 'v.poste', 'v.nationalite',
                's.libelle as etape', 'v.statut', 'v.date_depot',
            ])
            ->map(fn ($v) => [
                $v->reference, $v->raison_sociale ?? '—', $v->poste,
                $v->nationalite, $v->etape ?? '—', $v->statut, $this->day($v->date_depot),
            ])->all();

        return [
            ['Reference', 'Employeur', 'Poste', 'Nationalite', 'Etape', 'Statut', 'Depot'],
            $rows,
        ];
    }

    /** @return array{0: array<int, string>, 1: array<int, array<int, mixed>>} */
    private function supervision(?int $regionId): array
    {
        $rows = DB::table('daily_agent_reports as d')
            ->join('users as u', 'u.id', '=', 'd.user_id')
            ->leftJoin('regions as r', 'r.id', '=', 'u.region_id')
            ->when($regionId, fn ($q) => $q->where('u.region_id', $regionId))
            ->orderByDesc('d.date_rapport')
            ->orderBy('u.name')
            ->limit(2000)
            ->get([
                'd.date_rapport', 'u.name', 'u.matricule', 'u.role', 'r.nom as region',
                'd.comptes_valides', 'd.offres_validees', 'd.dossiers_traites',
                'd.autres_actions', 'd.delai_moyen',
            ])
            ->map(fn ($d) => [
                $d->date_rapport, $d->matricule ?? '—', $d->name, $d->role,
                $d->region ?? '—', $d->comptes_valides, $d->offres_validees,
                $d->dossiers_traites, $d->autres_actions, $d->delai_moyen ?? '—',
            ])->all();

        return [
            ['Date', 'Matricule', 'Agent', 'Role', 'Region', 'Comptes', 'Offres',
                'Visas', 'Autres', 'Delai moyen'],
            $rows,
        ];
    }

    // -------------------------------------------------------- the formats

    /**
     * @param  array<int, string>  $headings
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function csv(string $name, array $headings, array $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($headings, $rows) {
            $out = fopen('php://output', 'wb');

            // Excel reads a CSV as the system codepage unless the file opens
            // with a byte-order mark, which turns every accent into mojibake
            // on the French labels this export is full of.
            fwrite($out, "\xEF\xBB\xBF");

            // Semicolon, because Excel in a French locale splits on it and
            // would otherwise put every row in one cell.
            fputcsv($out, $headings, ';');

            foreach ($rows as $row) {
                fputcsv($out, $row, ';');
            }

            fclose($out);
        }, $name.'.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @param  array<int, string>  $headings
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function pdf(string $name, string $titre, array $headings, array $rows)
    {
        $pdf = Pdf::loadView('documents.export', [
            'titre' => $titre,
            'headings' => $headings,
            'rows' => $rows,
            'genere_le' => now()->timezone(self::ZONE)->format('d/m/Y H:i'),
            'agence' => config('anpe.agence'),
        ]);

        // Wide tables of counts read better across the page than down it.
        $pdf->setPaper('a4', count($headings) > 6 ? 'landscape' : 'portrait');

        return $pdf->download($name.'.pdf');
    }

    // --------------------------------------------------------- the helpers

    /** §5.2: a regional user's own region wins over whatever is asked for. */
    private function scopeRegion(Request $request): ?int
    {
        $regionId = $request->user()?->region_id;

        if ($regionId) {
            return $regionId;
        }

        $code = $request->input('filter.region_code');

        return $code
            ? DB::table('regions')->where('code', $code)->value('id')
            : null;
    }

    private function seekerScopedCount(
        string $table,
        ?int $regionId,
        ?string $column = null,
        ?string $value = null,
    ): int {
        $query = DB::table($table);

        if ($column !== null) {
            $query->where($column, $value);
        }

        if ($regionId) {
            $query->join('job_seekers', 'job_seekers.id', '=', $table.'.job_seeker_id')
                ->where('job_seekers.region_id', $regionId);
        }

        return $query->count();
    }

    private function employerScopedCount(string $table, ?int $regionId): int
    {
        $query = DB::table($table);

        if ($regionId) {
            $query->join('employers', 'employers.id', '=', $table.'.employer_id')
                ->where('employers.region_id', $regionId);
        }

        return $query->count();
    }

    private function day(?string $value): string
    {
        return $value === null
            ? '—'
            : \Carbon\Carbon::parse($value, 'UTC')->timezone(self::ZONE)->format('d/m/Y');
    }
}
