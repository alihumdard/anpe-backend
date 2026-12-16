<?php

use App\Models\Employer;
use App\Models\JobSeeker;
use App\Models\Region;
use App\Models\SeekerDocument;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(Database\Seeders\ReferenceDataSeeder::class);
    Storage::fake('local');

    $this->agent = User::create([
        'name' => 'Conseiller Niamey',
        'email' => 'conseiller@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'conseiller',
        'statut' => 'valide',
    ]);
});

function makeFiler(?string $email = null): JobSeeker
{
    $user = User::create([
        'name' => 'Aminata Ibrahim',
        'email' => $email ?? 'aminata'.random_int(1000, 99999).'@exemple.ne',
        'password' => 'Motdepasse1',
        'role' => 'demandeur',
        'statut' => 'valide',
        'region_id' => Region::where('code', 'niamey')->value('id'),
    ]);

    return JobSeeker::create([
        'user_id' => $user->id,
        'identifiant_anpe' => 'ANPE-NE-2026-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
        'region_id' => $user->region_id,
        'date_naissance' => '1998-03-14',
        'completude' => 50,
    ]);
}

it('files a document and keeps it off the public disk', function () {
    $seeker = makeFiler();

    $this->actingAs($seeker->user, 'sanctum')
        ->postJson("/api/v1/job-seekers/{$seeker->identifiant_anpe}/documents", [
            'type' => 'diplome',
            'fichier' => UploadedFile::fake()->create('diplome.pdf', 40, 'application/pdf'),
        ])
        ->assertCreated()
        ->assertJsonPath('data.type', 'diplome')
        // A newly filed paper has not been checked yet.
        ->assertJsonPath('data.statut', 'en_attente');

    $document = SeekerDocument::first();
    Storage::disk('local')->assertExists($document->chemin);
    expect($document->chemin)->toStartWith("seeker-documents/{$seeker->identifiant_anpe}/");
});

it('replaces the previous paper of the same type instead of keeping both', function () {
    $seeker = makeFiler();
    $url = "/api/v1/job-seekers/{$seeker->identifiant_anpe}/documents";

    $this->actingAs($seeker->user, 'sanctum')->postJson($url, [
        'type' => 'diplome',
        'fichier' => UploadedFile::fake()->create('ancien.pdf', 10, 'application/pdf'),
    ])->assertCreated();

    $first = SeekerDocument::first()->chemin;

    $this->actingAs($seeker->user, 'sanctum')->postJson($url, [
        'type' => 'diplome',
        'fichier' => UploadedFile::fake()->create('nouveau.pdf', 10, 'application/pdf'),
    ])->assertCreated();

    // One paper per type, and the superseded file does not linger on disk.
    expect(SeekerDocument::count())->toBe(1);
    expect(SeekerDocument::first()->fichier)->toBe('nouveau.pdf');
    Storage::disk('local')->assertMissing($first);
});

it('refuses a file type the agency does not accept', function () {
    $seeker = makeFiler();

    $this->actingAs($seeker->user, 'sanctum')
        ->postJson("/api/v1/job-seekers/{$seeker->identifiant_anpe}/documents", [
            'type' => 'diplome',
            'fichier' => UploadedFile::fake()->create('script.exe', 10, 'application/x-msdownload'),
        ])
        ->assertStatus(422);
});

it('keeps one seeker out of another seeker file', function () {
    $owner = makeFiler();
    $other = makeFiler();

    // Identity papers and diplomas: only the holder and the agency.
    $this->actingAs($other->user, 'sanctum')
        ->getJson("/api/v1/job-seekers/{$owner->identifiant_anpe}/documents")
        ->assertForbidden();

    $this->actingAs($other->user, 'sanctum')
        ->postJson("/api/v1/job-seekers/{$owner->identifiant_anpe}/documents", [
            'type' => 'diplome',
            'fichier' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf'),
        ])
        ->assertForbidden();
});

it('lets a counsellor read the file they must check', function () {
    $seeker = makeFiler();

    $this->actingAs($seeker->user, 'sanctum')
        ->postJson("/api/v1/job-seekers/{$seeker->identifiant_anpe}/documents", [
            'type' => 'piece_identite',
            'fichier' => UploadedFile::fake()->create('cni.pdf', 10, 'application/pdf'),
        ])->assertCreated();

    $this->actingAs($this->agent, 'sanctum')
        ->getJson("/api/v1/job-seekers/{$seeker->identifiant_anpe}/documents")
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

it('removes the stored file when the seeker withdraws the document', function () {
    $seeker = makeFiler();

    $this->actingAs($seeker->user, 'sanctum')
        ->postJson("/api/v1/job-seekers/{$seeker->identifiant_anpe}/documents", [
            'type' => 'diplome',
            'fichier' => UploadedFile::fake()->create('d.pdf', 10, 'application/pdf'),
        ])->assertCreated();

    $document = SeekerDocument::first();

    $this->actingAs($seeker->user, 'sanctum')
        ->deleteJson("/api/v1/job-seekers/{$seeker->identifiant_anpe}/documents/{$document->id}")
        ->assertNoContent();

    expect(SeekerDocument::count())->toBe(0);
    Storage::disk('local')->assertMissing($document->chemin);
});

it('lets the seeker correct their own profile but not another one', function () {
    $seeker = makeFiler();
    $other = makeFiler();

    $this->actingAs($seeker->user, 'sanctum')
        ->patchJson("/api/v1/job-seekers/{$seeker->identifiant_anpe}", [
            'metier' => 'Developpeuse web',
            'disponibilite' => 'immediate',
        ])
        ->assertOk()
        ->assertJsonPath('data.metier', 'Developpeuse web');

    $this->actingAs($other->user, 'sanctum')
        ->patchJson("/api/v1/job-seekers/{$seeker->identifiant_anpe}", ['metier' => 'Pirate'])
        ->assertForbidden();

    expect($seeker->fresh()->metier)->toBe('Developpeuse web');
});

it('recomputes completeness from what the profile now holds', function () {
    $seeker = makeFiler();

    $this->actingAs($seeker->user, 'sanctum')
        ->patchJson("/api/v1/job-seekers/{$seeker->identifiant_anpe}", [
            'metier' => 'Comptable',
            'sexe' => 'F',
            'experience' => '3_5_ans',
            'profil_resume' => 'Cinq ans en cabinet.',
            'disponibilite' => 'immediate',
            'secteur' => 'commerce',
            'niveau_etudes' => 'licence',
        ])
        ->assertOk()
        // The score is the agency's, derived from the record, never sent in.
        ->assertJsonPath('data.completude', 100);
});

it('ignores a completeness score the seeker tries to set', function () {
    $seeker = makeFiler();

    $this->actingAs($seeker->user, 'sanctum')
        ->patchJson("/api/v1/job-seekers/{$seeker->identifiant_anpe}", [
            'completude' => 100,
            'identifiant_anpe' => 'ANPE-NE-2026-999999',
        ])
        ->assertOk();

    $fresh = $seeker->fresh();
    expect($fresh->identifiant_anpe)->toBe($seeker->identifiant_anpe);
    expect($fresh->completude)->toBeLessThan(100);
});

it('lists employers for staff, scoped to the agent region', function () {
    $niamey = Region::where('code', 'niamey')->value('id');
    $tahoua = Region::where('code', 'tahoua')->value('id');

    Employer::create(['identifiant_employeur' => 'EMP-NE-2026-00001',
        'raison_sociale' => 'Societe Niamey', 'region_id' => $niamey, 'statut' => 'valide']);
    Employer::create(['identifiant_employeur' => 'EMP-NE-2026-00002',
        'raison_sociale' => 'Societe Tahoua', 'region_id' => $tahoua, 'statut' => 'valide']);

    $regional = User::create([
        'name' => 'Conseiller Tahoua',
        'email' => 'tahoua@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'conseiller',
        'statut' => 'valide',
        'region_id' => $tahoua,
    ]);

    // A regional agent sees their own region's companies and no others.
    $this->actingAs($regional, 'sanctum')
        ->getJson('/api/v1/employers')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.raison_sociale', 'Societe Tahoua');

    // The national agent has no region of their own and sees both.
    $this->actingAs($this->agent, 'sanctum')
        ->getJson('/api/v1/employers')
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

it('keeps the employer listing away from a job seeker', function () {
    $seeker = makeFiler();

    $this->actingAs($seeker->user, 'sanctum')
        ->getJson('/api/v1/employers')
        ->assertForbidden();
});

it('lets a counsellor verify a filed document', function () {
    $seeker = makeFiler();

    $document = SeekerDocument::create([
        'job_seeker_id' => $seeker->id,
        'type' => 'piece_identite',
        'fichier' => 'cni.pdf',
        'chemin' => 'documents/cni.pdf',
        'taille_ko' => 120,
        'statut' => 'en_attente',
    ]);

    $this->actingAs($this->agent, 'sanctum')
        ->patchJson(
            "/api/v1/job-seekers/{$seeker->identifiant_anpe}/documents/{$document->id}",
            ['statut' => 'verifie'],
        )
        ->assertOk()
        ->assertJsonPath('data.statut', 'verifie');

    expect($document->fresh()->statut)->toBe('verifie');
});

it('requires a reason to refuse a document', function () {
    $seeker = makeFiler();

    $document = SeekerDocument::create([
        'job_seeker_id' => $seeker->id,
        'type' => 'diplome',
        'fichier' => 'diplome.pdf',
        'chemin' => 'documents/diplome.pdf',
        'taille_ko' => 90,
        'statut' => 'en_attente',
    ]);

    $url = "/api/v1/job-seekers/{$seeker->identifiant_anpe}/documents/{$document->id}";

    // A refusal the seeker cannot act on is no use to them.
    $this->actingAs($this->agent, 'sanctum')
        ->patchJson($url, ['statut' => 'rejete'])
        ->assertStatus(422);

    $this->actingAs($this->agent, 'sanctum')
        ->patchJson($url, ['statut' => 'rejete', 'motif' => 'Document illisible.'])
        ->assertOk()
        ->assertJsonPath('data.motif', 'Document illisible.');

    expect($document->fresh()->statut)->toBe('rejete');
});

it('refuses a seeker ruling on their own documents', function () {
    $seeker = makeFiler();

    $document = SeekerDocument::create([
        'job_seeker_id' => $seeker->id,
        'type' => 'piece_identite',
        'fichier' => 'cni.pdf',
        'chemin' => 'documents/cni.pdf',
        'taille_ko' => 120,
        'statut' => 'en_attente',
    ]);

    // Otherwise the status says nothing: anyone could mark their own
    // papers verified.
    $this->actingAs($seeker->user, 'sanctum')
        ->patchJson(
            "/api/v1/job-seekers/{$seeker->identifiant_anpe}/documents/{$document->id}",
            ['statut' => 'verifie'],
        )
        ->assertForbidden();

    expect($document->fresh()->statut)->toBe('en_attente');
});

it('clears the reason when a refused document is later accepted', function () {
    $seeker = makeFiler();

    $document = SeekerDocument::create([
        'job_seeker_id' => $seeker->id,
        'type' => 'diplome',
        'fichier' => 'diplome.pdf',
        'chemin' => 'documents/diplome.pdf',
        'taille_ko' => 90,
        'statut' => 'rejete',
        'motif' => 'Document illisible.',
    ]);

    $this->actingAs($this->agent, 'sanctum')
        ->patchJson(
            "/api/v1/job-seekers/{$seeker->identifiant_anpe}/documents/{$document->id}",
            ['statut' => 'verifie'],
        )
        ->assertOk()
        ->assertJsonPath('data.motif', null);
});
