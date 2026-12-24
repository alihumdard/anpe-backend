<?php

use App\Models\Employer;
use App\Models\Region;
use App\Models\Sector;
use App\Models\User;
use App\Models\VisaApplication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

/**
 * The pieces filed against a visa application — §9.5, step 2.
 *
 * The circuit had no way to attach a passport or a contract, so its
 * "contrôle des pièces" step had nothing to control.
 */
beforeEach(function () {
    Storage::fake('local');
    $this->seed(Database\Seeders\ReferenceDataSeeder::class);

    $this->employer = Employer::create([
        'identifiant_employeur' => 'EMP-NE-2026-00001',
        'raison_sociale' => 'SOMAIR Mines SA',
        'sector_id' => Sector::where('code', 'mines_energie')->value('id'),
        'region_id' => Region::where('code', 'agadez')->value('id'),
        'statut' => 'valide',
    ]);

    $this->patron = User::create([
        'name' => 'Patron SOMAIR',
        'email' => 'patron@somair.ne',
        'password' => 'Motdepasse1',
        'role' => 'employeur',
        'statut' => 'valide',
    ]);

    DB::table('employer_users')->insert([
        'employer_id' => $this->employer->id,
        'user_id' => $this->patron->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->agent = User::create([
        'name' => 'Agent Visas',
        'email' => 'visas@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'agent_visas',
        'statut' => 'valide',
    ]);

    $this->dossier = VisaApplication::create([
        'reference' => 'VT-2026-00001',
        'employer_id' => $this->employer->id,
        'travailleur_nom' => 'Kumar',
        'travailleur_prenom' => 'Rajesh',
        'nationalite' => 'Indienne',
        'date_naissance' => '1988-03-14',
        'passeport' => 'M4821997',
        'poste' => 'Ingenieur geotechnique',
        'type_contrat' => 'cdd',
        'duree_mois' => 24,
        'statut' => 'en_cours',
        'date_depot' => now(),
    ]);
});

it('lists every required piece, as a fresh file awaiting all of them', function () {
    $response = $this->actingAs($this->patron)
        ->getJson('/api/v1/visas/VT-2026-00001/documents')
        ->assertOk();

    expect($response->json('data'))->not->toBeEmpty();
    expect(collect($response->json('data'))->pluck('statut')->unique()->all())
        ->toBe(['a_fournir']);
    expect($response->json('meta.dossier_complet'))->toBeFalse();
});

it('accepts a piece filed by the employer', function () {
    $this->actingAs($this->patron)
        ->postJson('/api/v1/visas/VT-2026-00001/documents', [
            'type' => 'passeport',
            'fichier' => UploadedFile::fake()->create('passeport.pdf', 120, 'application/pdf'),
        ])
        ->assertCreated()
        ->assertJsonPath('data.type', 'passeport')
        ->assertJsonPath('data.statut', 'depose');

    expect(DB::table('visa_documents')->count())->toBe(1);
});

it('keeps the upload off the public disk', function () {
    $this->actingAs($this->patron)
        ->postJson('/api/v1/visas/VT-2026-00001/documents', [
            'type' => 'passeport',
            'fichier' => UploadedFile::fake()->create('passeport.pdf', 120, 'application/pdf'),
        ])
        ->assertCreated();

    $chemin = DB::table('visa_documents')->value('chemin');

    expect($chemin)->toStartWith('visa-documents/');
    Storage::disk('local')->assertExists($chemin);
});

it('refuses a piece the reference table does not name', function () {
    $this->actingAs($this->patron)
        ->postJson('/api/v1/visas/VT-2026-00001/documents', [
            'type' => 'selfie',
            'fichier' => UploadedFile::fake()->create('selfie.pdf', 10, 'application/pdf'),
        ])
        ->assertStatus(422);
});

it('refuses an executable dressed as a piece', function () {
    $this->actingAs($this->patron)
        ->postJson('/api/v1/visas/VT-2026-00001/documents', [
            'type' => 'passeport',
            'fichier' => UploadedFile::fake()->create('virus.exe', 10, 'application/x-msdownload'),
        ])
        ->assertStatus(422);
});

it('replaces a re-filed piece rather than keeping both', function () {
    foreach (['premier.pdf', 'second.pdf'] as $nom) {
        $this->actingAs($this->patron)
            ->postJson('/api/v1/visas/VT-2026-00001/documents', [
                'type' => 'passeport',
                'fichier' => UploadedFile::fake()->create($nom, 60, 'application/pdf'),
            ])
            ->assertCreated();
    }

    expect(DB::table('visa_documents')->where('type', 'passeport')->count())->toBe(1);
    expect(DB::table('visa_documents')->value('fichier'))->toBe('second.pdf');
});

it('keeps one employer out of another employer\'s file', function () {
    $autre = User::create([
        'name' => 'Patron Autre',
        'email' => 'patron@autre.ne',
        'password' => 'Motdepasse1',
        'role' => 'employeur',
        'statut' => 'valide',
    ]);

    $this->actingAs($autre)
        ->getJson('/api/v1/visas/VT-2026-00001/documents')
        ->assertStatus(403);

    $this->actingAs($autre)
        ->postJson('/api/v1/visas/VT-2026-00001/documents', [
            'type' => 'passeport',
            'fichier' => UploadedFile::fake()->create('passeport.pdf', 60, 'application/pdf'),
        ])
        ->assertStatus(403);
});

it('lets an ANPE agent rule on a filed piece', function () {
    $this->actingAs($this->patron)
        ->postJson('/api/v1/visas/VT-2026-00001/documents', [
            'type' => 'passeport',
            'fichier' => UploadedFile::fake()->create('passeport.pdf', 60, 'application/pdf'),
        ])->assertCreated();

    $id = DB::table('visa_documents')->value('id');

    $this->actingAs($this->agent)
        ->patchJson("/api/v1/visas/VT-2026-00001/documents/{$id}", ['statut' => 'valide'])
        ->assertOk()
        ->assertJsonPath('data.statut', 'valide');
});

it('will not let the employer rule on their own piece', function () {
    $this->actingAs($this->patron)
        ->postJson('/api/v1/visas/VT-2026-00001/documents', [
            'type' => 'passeport',
            'fichier' => UploadedFile::fake()->create('passeport.pdf', 60, 'application/pdf'),
        ])->assertCreated();

    $id = DB::table('visa_documents')->value('id');

    $this->actingAs($this->patron)
        ->patchJson("/api/v1/visas/VT-2026-00001/documents/{$id}", ['statut' => 'valide'])
        ->assertStatus(403);
});

it('requires a reason when a piece is refused', function () {
    $this->actingAs($this->patron)
        ->postJson('/api/v1/visas/VT-2026-00001/documents', [
            'type' => 'passeport',
            'fichier' => UploadedFile::fake()->create('passeport.pdf', 60, 'application/pdf'),
        ])->assertCreated();

    $id = DB::table('visa_documents')->value('id');

    // §9.5: every decision in the circuit is motivated.
    $this->actingAs($this->agent)
        ->patchJson("/api/v1/visas/VT-2026-00001/documents/{$id}", ['statut' => 'rejete'])
        ->assertStatus(422);

    $this->actingAs($this->agent)
        ->patchJson("/api/v1/visas/VT-2026-00001/documents/{$id}", [
            'statut' => 'rejete',
            'motif' => 'Passeport expire depuis mars 2026.',
        ])
        ->assertOk()
        ->assertJsonPath('data.motif', 'Passeport expire depuis mars 2026.');
});

it('reports the file complete once every obligatory piece is in', function () {
    $obligatoires = DB::table('visa_required_documents')
        ->where('obligatoire', true)
        ->pluck('code');

    foreach ($obligatoires as $code) {
        $this->actingAs($this->patron)
            ->postJson('/api/v1/visas/VT-2026-00001/documents', [
                'type' => $code,
                'fichier' => UploadedFile::fake()->create("{$code}.pdf", 60, 'application/pdf'),
            ])
            ->assertCreated();
    }

    $response = $this->actingAs($this->patron)
        ->getJson('/api/v1/visas/VT-2026-00001/documents')
        ->assertOk();

    expect($response->json('meta.pieces_manquantes'))->toBe([]);
    expect($response->json('meta.dossier_complet'))->toBeTrue();
});

it('streams a filed piece back to its employer', function () {
    $this->actingAs($this->patron)
        ->postJson('/api/v1/visas/VT-2026-00001/documents', [
            'type' => 'passeport',
            'fichier' => UploadedFile::fake()->create('passeport.pdf', 60, 'application/pdf'),
        ])->assertCreated();

    $id = DB::table('visa_documents')->value('id');

    $this->actingAs($this->patron)
        ->get("/api/v1/visas/VT-2026-00001/documents/{$id}/download")
        ->assertOk();
});

it('refuses a signed-out caller', function () {
    $this->getJson('/api/v1/visas/VT-2026-00001/documents')->assertStatus(401);
});
