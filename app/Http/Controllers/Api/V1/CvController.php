<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\CvEducation;
use App\Models\CvExperience;
use App\Models\CvLanguage;
use App\Models\CvSkill;
use App\Models\JobSeeker;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * S08 — the four sections of a job seeker's CV.
 *
 * One controller rather than four: the sections differ only in their
 * columns and validation, so the ownership check, the lookup and the
 * presentation would otherwise be copied four times over.
 */
class CvController extends Controller
{
    /** Section name → model, validation rules, and the fields it stores. */
    private const SECTIONS = [
        'experiences' => [
            'model' => CvExperience::class,
            'rules' => [
                'poste' => ['required', 'string', 'max:255'],
                'entreprise' => ['required', 'string', 'max:255'],
                'date_debut' => ['required', 'date'],
                'date_fin' => ['nullable', 'date', 'after_or_equal:date_debut'],
                'description' => ['nullable', 'string', 'max:2000'],
            ],
            'order' => 'date_debut',
        ],
        'formations' => [
            'model' => CvEducation::class,
            'rules' => [
                'diplome' => ['required', 'string', 'max:255'],
                'etablissement' => ['required', 'string', 'max:255'],
                'annee_debut' => ['required', 'integer', 'min:1950', 'max:2100'],
                'annee_fin' => ['nullable', 'integer', 'min:1950', 'max:2100',
                    'gte:annee_debut'],
            ],
            'order' => 'annee_debut',
        ],
        'competences' => [
            'model' => CvSkill::class,
            'rules' => [
                'nom' => ['required', 'string', 'max:255'],
                'niveau' => ['required', 'string',
                    'in:debutant,intermediaire,avance,expert'],
            ],
            'order' => 'nom',
        ],
        'langues' => [
            'model' => CvLanguage::class,
            'rules' => [
                'nom' => ['required', 'string', 'max:255'],
                'niveau' => ['required', 'string',
                    'in:notions,intermediaire,courant,bilingue'],
            ],
            'order' => 'nom',
        ],
    ];

    public function index(Request $request, string $identifier, string $section): JsonResponse
    {
        $config = $this->config($section);
        $seeker = $this->readableSeeker($request, $identifier);

        $rows = $config['model']::where('job_seeker_id', $seeker->id)
            ->orderBy($config['order'], 'desc')
            ->get();

        return response()->json(['data' => $rows->map($this->present(...))->all()]);
    }

    public function store(Request $request, string $identifier, string $section): JsonResponse
    {
        $config = $this->config($section);
        $seeker = $this->ownSeeker($request, $identifier);

        $entry = $config['model']::create(
            $request->validate($config['rules']) + ['job_seeker_id' => $seeker->id]
        );

        $this->refreshCompleteness($seeker);

        return response()->json(['data' => $this->present($entry)], 201);
    }

    public function update(
        Request $request,
        string $identifier,
        string $section,
        string $id,
    ): JsonResponse {
        $config = $this->config($section);
        $seeker = $this->ownSeeker($request, $identifier);

        $entry = $this->entry($config, $seeker, $id);

        // `sometimes` so a partial edit does not have to resend every field,
        // while a field that is sent is still checked.
        $rules = array_map(
            fn (array $rule) => array_merge(['sometimes'], $rule),
            $config['rules'],
        );

        $entry->update($request->validate($rules));

        return response()->json(['data' => $this->present($entry)]);
    }

    public function destroy(
        Request $request,
        string $identifier,
        string $section,
        string $id,
    ): JsonResponse {
        $config = $this->config($section);
        $seeker = $this->ownSeeker($request, $identifier);

        $this->entry($config, $seeker, $id)->delete();
        $this->refreshCompleteness($seeker);

        return response()->json(null, 204);
    }


    /** The agency's scales, spelled out for the printed page. */
    private const LABELS = [
        'debutant' => 'Débutant', 'intermediaire' => 'Intermédiaire',
        'avance' => 'Avancé', 'expert' => 'Expert',
        'notions' => 'Notions', 'courant' => 'Courant', 'bilingue' => 'Bilingue',
        'immediate' => 'Immédiate', 'sous_1_mois' => 'Sous 1 mois',
        'sous_3_mois' => 'Sous 3 mois',
    ];

    /**
     * S08 — the CV as a PDF (§8.2, "CV en PDF").
     *
     * Rendered on each request rather than stored: unlike the four agency
     * templates this document carries no reference and no QR code, because
     * it is the seeker's own account of themselves and not something the
     * agency issues and later verifies. Storing a copy would only let it
     * fall behind the profile it came from.
     */
    public function pdf(Request $request, string $identifier): HttpResponse
    {
        $seeker = $this->readableSeeker($request, $identifier);
        $seeker->load(['user', 'region', 'qualificationLevel',
            'experiences', 'educations', 'cvSkills', 'languages']);

        $parts = preg_split('/\s+/', trim((string) $seeker->user?->name)) ?: [];

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('documents.cv', [
            'prenom' => $parts[0] ?? '',
            'nom' => count($parts) > 1 ? implode(' ', array_slice($parts, 1)) : '',
            'identifiant' => $seeker->identifiant_anpe,
            'metier' => $seeker->metier ?? '',
            'email' => $seeker->user?->email ?? '',
            'telephone' => $seeker->user?->telephone ?? '',
            'region' => $seeker->region?->nom ?? '',
            'disponibilite' => self::LABELS[$seeker->disponibilite] ?? $seeker->disponibilite ?? '',
            'resume' => $seeker->profil_resume ?? '',
            'experiences' => $seeker->experiences
                ->sortByDesc('date_debut')
                ->map(fn ($row) => [
                    'poste' => $row->poste,
                    'entreprise' => $row->entreprise,
                    'description' => $row->description,
                    'periode' => $this->period(
                        $this->year($row->date_debut),
                        $this->year($row->date_fin),
                    ),
                ])->values()->all(),
            'formations' => $seeker->educations
                ->sortByDesc('annee_debut')
                ->map(fn ($row) => [
                    'diplome' => $row->diplome,
                    'etablissement' => $row->etablissement,
                    'periode' => $this->period($row->annee_debut, $row->annee_fin),
                ])->values()->all(),
            'competences' => $seeker->cvSkills
                ->map(fn ($row) => [
                    'nom' => $row->nom,
                    'niveau' => self::LABELS[$row->niveau] ?? $row->niveau,
                ])->values()->all(),
            'langues' => $seeker->languages
                ->map(fn ($row) => [
                    'nom' => $row->nom,
                    'niveau' => self::LABELS[$row->niveau] ?? $row->niveau,
                ])->values()->all(),
            'agence' => config('anpe.agence.sigle'),
            'genere_le' => now()->format('d/m/Y'),
        ])->setPaper('a4');

        return $pdf->download("CV-{$seeker->identifiant_anpe}.pdf");
    }

    /**
     * "2023 – 2025", or "2023 – Aujourd'hui" while it is still running.
     *
     * The same word the profile screen uses, so the CV and its preview do
     * not describe one ongoing entry two ways.
     */
    private function period(int|string|null $from, int|string|null $to): string
    {
        if ($from === null || $from === '') {
            return '';
        }

        return $from.' – '.($to === null || $to === '' ? "Aujourd'hui" : $to);
    }

    private function year(mixed $date): ?int
    {
        return $date === null ? null : (int) Carbon::parse($date)->year;
    }

    /** @return array{model: class-string<Model>, rules: array<string, array<int, string>>, order: string} */
    private function config(string $section): array
    {
        abort_unless(isset(self::SECTIONS[$section]), 404, 'Section de CV inconnue.');

        return self::SECTIONS[$section];
    }

    /** @param array{model: class-string<Model>, rules: array, order: string} $config */
    private function entry(array $config, JobSeeker $seeker, string $id): Model
    {
        return $config['model']::where('job_seeker_id', $seeker->id)
            ->where('id', $id)
            ->firstOrFail();
    }

    /** The seeker, if this caller may read their CV: the holder, or any staff member. */
    private function readableSeeker(Request $request, string $identifier): JobSeeker
    {
        $seeker = JobSeeker::where('identifiant_anpe', $identifier)->firstOrFail();

        $user = $request->user();
        $isOwner = $seeker->user_id === $user?->id;
        $isStaff = $user !== null && ! in_array($user->role, ['demandeur', 'employeur'], true);

        abort_unless($isOwner || $isStaff, 403, 'Acces refuse a ce CV.');

        return $seeker;
    }

    /** The seeker, only if the caller is the holder: a CV is written by its owner alone. */
    private function ownSeeker(Request $request, string $identifier): JobSeeker
    {
        $seeker = JobSeeker::where('identifiant_anpe', $identifier)->firstOrFail();

        abort_if($seeker->user_id !== $request->user()?->id, 403,
            'Vous ne pouvez modifier que votre propre CV.');

        return $seeker;
    }

    /**
     * A CV that now holds entries makes the profile more complete, so the
     * score follows the record instead of going stale behind it.
     */
    private function refreshCompleteness(JobSeeker $seeker): void
    {
        $fields = ['date_naissance', 'sexe', 'metier', 'experience', 'profil_resume',
            'disponibilite', 'region_id', 'sector_id', 'qualification_level_id'];

        $filled = count(array_filter(
            $fields,
            fn (string $field) => ! in_array($seeker->{$field}, [null, ''], true)
        ));

        $sections = collect(self::SECTIONS)
            ->filter(fn (array $config) => $config['model']::where('job_seeker_id', $seeker->id)->exists())
            ->count();

        $total = count($fields) + count(self::SECTIONS);

        $seeker->forceFill([
            'completude' => (int) round(($filled + $sections) / $total * 100),
        ])->save();
    }

    /** @return array<string, mixed> */
    private function present(Model $entry): array
    {
        return ['id' => (string) $entry->getKey()] + collect($entry->toArray())
            ->except(['id', 'job_seeker_id', 'skill_id', 'created_at', 'updated_at'])
            ->all();
    }
}
