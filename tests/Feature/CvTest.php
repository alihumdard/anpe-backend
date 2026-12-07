<?php

use App\Models\CvEducation;
use App\Models\CvExperience;
use App\Models\CvLanguage;
use App\Models\CvSkill;
use App\Models\JobSeeker;
use App\Models\Region;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(Database\Seeders\ReferenceDataSeeder::class);

    $this->agent = User::create([
        'name' => 'Conseiller Niamey',
        'email' => 'conseiller@anpe.ne',
        'password' => 'motdepasse1',
        'role' => 'conseiller',
        'statut' => 'valide',
    ]);
});

function makeCvHolder(): JobSeeker
{
    $user = User::create([
        'name' => 'Aminata Ibrahim',
        'email' => 'aminata'.random_int(1000, 99999).'@exemple.ne',
        'password' => 'motdepasse1',
        'role' => 'demandeur',
        'statut' => 'valide',
        'region_id' => Region::where('code', 'niamey')->value('id'),
    ]);

    return JobSeeker::create([
        'user_id' => $user->id,
        'identifiant_anpe' => 'ANPE-NE-2026-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
        'region_id' => $user->region_id,
        'completude' => 0,
    ]);
}

it('records each of the four CV sections', function () {
    $seeker = makeCvHolder();
    $base = "/api/v1/job-seekers/{$seeker->identifiant_anpe}/cv";

    $this->actingAs($seeker->user, 'sanctum')
        ->postJson("{$base}/experiences", [
            'poste' => 'Developpeuse web',
            'entreprise' => 'Sahel Telecom',
            'date_debut' => '2023-01-15',
            'date_fin' => '2025-06-30',
        ])
        ->assertCreated()
        ->assertJsonPath('data.poste', 'Developpeuse web');

    $this->actingAs($seeker->user, 'sanctum')
        ->postJson("{$base}/formations", [
            'diplome' => 'Licence en informatique',
            'etablissement' => 'Universite Abdou Moumouni',
            'annee_debut' => 2019,
            'annee_fin' => 2022,
        ])->assertCreated();

    $this->actingAs($seeker->user, 'sanctum')
        ->postJson("{$base}/competences", ['nom' => 'PHP', 'niveau' => 'avance'])
        ->assertCreated();

    $this->actingAs($seeker->user, 'sanctum')
        ->postJson("{$base}/langues", ['nom' => 'Francais', 'niveau' => 'bilingue'])
        ->assertCreated();

    expect(CvExperience::count())->toBe(1);
    expect(CvEducation::count())->toBe(1);
    expect(CvSkill::count())->toBe(1);
    expect(CvLanguage::count())->toBe(1);
});

it('returns the CV with the profile', function () {
    $seeker = makeCvHolder();
    CvSkill::create(['job_seeker_id' => $seeker->id, 'nom' => 'PHP', 'niveau' => 'avance']);

    // The profile screen reads the CV from here; without the relations
    // loaded it came back empty however many entries had been filed.
    $this->actingAs($seeker->user, 'sanctum')
        ->getJson('/api/v1/me/job-seeker')
        ->assertOk()
        ->assertJsonCount(1, 'data.competences')
        ->assertJsonPath('data.competences.0.nom', 'PHP');
});

it('corrects and withdraws an entry', function () {
    $seeker = makeCvHolder();
    $entry = CvExperience::create([
        'job_seeker_id' => $seeker->id,
        'poste' => 'Stagiaire',
        'entreprise' => 'Sahel Telecom',
        'date_debut' => '2023-01-15',
    ]);
    $base = "/api/v1/job-seekers/{$seeker->identifiant_anpe}/cv/experiences";

    // A partial edit need not resend the whole entry.
    $this->actingAs($seeker->user, 'sanctum')
        ->patchJson("{$base}/{$entry->id}", ['poste' => 'Developpeuse'])
        ->assertOk()
        ->assertJsonPath('data.poste', 'Developpeuse');

    expect($entry->fresh()->entreprise)->toBe('Sahel Telecom');

    $this->actingAs($seeker->user, 'sanctum')
        ->deleteJson("{$base}/{$entry->id}")
        ->assertNoContent();

    expect(CvExperience::count())->toBe(0);
});

it('refuses a level outside the agency scale and an unknown section', function () {
    $seeker = makeCvHolder();
    $base = "/api/v1/job-seekers/{$seeker->identifiant_anpe}/cv";

    $this->actingAs($seeker->user, 'sanctum')
        ->postJson("{$base}/competences", ['nom' => 'PHP', 'niveau' => 'wizard'])
        ->assertStatus(422);

    $this->actingAs($seeker->user, 'sanctum')
        ->getJson("{$base}/loisirs")
        ->assertNotFound();
});

it('refuses an experience that ends before it starts', function () {
    $seeker = makeCvHolder();

    $this->actingAs($seeker->user, 'sanctum')
        ->postJson("/api/v1/job-seekers/{$seeker->identifiant_anpe}/cv/experiences", [
            'poste' => 'Developpeuse',
            'entreprise' => 'Sahel Telecom',
            'date_debut' => '2025-01-01',
            'date_fin' => '2020-01-01',
        ])
        ->assertStatus(422);
});

it('keeps one seeker out of another seeker CV', function () {
    $owner = makeCvHolder();
    $other = makeCvHolder();
    $entry = CvSkill::create(['job_seeker_id' => $owner->id, 'nom' => 'PHP', 'niveau' => 'avance']);
    $base = "/api/v1/job-seekers/{$owner->identifiant_anpe}/cv";

    $this->actingAs($other->user, 'sanctum')->getJson("{$base}/competences")->assertForbidden();

    $this->actingAs($other->user, 'sanctum')
        ->postJson("{$base}/competences", ['nom' => 'SQL', 'niveau' => 'expert'])
        ->assertForbidden();

    $this->actingAs($other->user, 'sanctum')
        ->deleteJson("{$base}/competences/{$entry->id}")
        ->assertForbidden();

    expect(CvSkill::count())->toBe(1);
});

it('lets a counsellor read a CV but never write one', function () {
    $seeker = makeCvHolder();
    CvSkill::create(['job_seeker_id' => $seeker->id, 'nom' => 'PHP', 'niveau' => 'avance']);
    $base = "/api/v1/job-seekers/{$seeker->identifiant_anpe}/cv";

    // The counsellor checks the CV to validate the account.
    $this->actingAs($this->agent, 'sanctum')
        ->getJson("{$base}/competences")
        ->assertOk()
        ->assertJsonCount(1, 'data');

    // But the CV is the seeker's own account of themselves.
    $this->actingAs($this->agent, 'sanctum')
        ->postJson("{$base}/competences", ['nom' => 'SQL', 'niveau' => 'expert'])
        ->assertForbidden();
});

it('raises completeness as the CV fills up', function () {
    $seeker = makeCvHolder();
    $base = "/api/v1/job-seekers/{$seeker->identifiant_anpe}/cv";

    $this->actingAs($seeker->user, 'sanctum')
        ->postJson("{$base}/competences", ['nom' => 'PHP', 'niveau' => 'avance'])
        ->assertCreated();

    $withOne = $seeker->fresh()->completude;
    expect($withOne)->toBeGreaterThan(0);

    $this->actingAs($seeker->user, 'sanctum')
        ->postJson("{$base}/langues", ['nom' => 'Francais', 'niveau' => 'bilingue'])
        ->assertCreated();

    // The score is derived from the record, so it follows what is there.
    expect($seeker->fresh()->completude)->toBeGreaterThan($withOne);
});

it('renders the CV as a PDF carrying what the profile holds', function () {
    $seeker = makeCvHolder();
    $seeker->update(['metier' => 'Developpeuse web']);

    CvExperience::create([
        'job_seeker_id' => $seeker->id,
        'poste' => 'Developpeuse',
        'entreprise' => 'Sahel Telecom',
        'date_debut' => '2023-01-15',
        'date_fin' => '2025-06-30',
    ]);
    CvSkill::create(['job_seeker_id' => $seeker->id, 'nom' => 'PHP', 'niveau' => 'avance']);

    $response = $this->actingAs($seeker->user, 'sanctum')
        ->get("/api/v1/job-seekers/{$seeker->identifiant_anpe}/cv/pdf")
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');

    expect($response->getContent())->toStartWith('%PDF');
    // Rendered per request and never stored: unlike the agency templates
    // it carries no reference, so a stored copy could only go stale.
    expect(DB::table('generated_documents')->count())->toBe(0);
});

it('lets a counsellor print a CV but keeps it from another seeker', function () {
    $seeker = makeCvHolder();
    $other = makeCvHolder();
    $url = "/api/v1/job-seekers/{$seeker->identifiant_anpe}/cv/pdf";

    $this->actingAs($this->agent, 'sanctum')->get($url)->assertOk();
    $this->actingAs($other->user, 'sanctum')->get($url)->assertForbidden();
});
