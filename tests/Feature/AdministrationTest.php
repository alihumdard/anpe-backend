<?php

use App\Models\Region;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(Database\Seeders\ReferenceDataSeeder::class);

    $this->administrator = User::create([
        'name' => 'Administrateur ANPE',
        'email' => 'admin@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'administrateur',
        'statut' => 'valide',
        'matricule' => 'ANPE-AG-001',
    ]);

    $this->counsellor = User::create([
        'name' => 'Conseiller Niamey',
        'email' => 'conseiller@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'conseiller',
        'statut' => 'valide',
        'matricule' => 'ANPE-AG-002',
        'region_id' => Region::where('code', 'niamey')->value('id'),
    ]);
});

it('reserves account creation to the administrator', function () {
    $payload = [
        'nom' => 'Garba',
        'prenom' => 'Moussa',
        'email' => 'moussa@anpe.ne',
        'role' => 'conseiller',
    ];

    // The permission matrix is checked on the server, not only in the screen.
    $this->actingAs($this->counsellor, 'sanctum')
        ->postJson('/api/v1/admin/users', $payload)
        ->assertForbidden();

    $this->actingAs($this->administrator, 'sanctum')
        ->postJson('/api/v1/admin/users', $payload)
        ->assertCreated()
        // A new account cannot sign in until it is activated.
        ->assertJsonPath('data.statut', 'en_attente');
});

it('issues an activation code whose hash alone is stored', function () {
    $response = $this->actingAs($this->administrator, 'sanctum')
        ->postJson('/api/v1/admin/users/ANPE-AG-002/activation-code')
        ->assertOk();

    $code = $response->json('data.code');
    expect($code)->toHaveLength(6);

    // The code is returned once; only its hash survives in the database.
    $stored = DB::table('activation_codes')->latest('id')->first();
    expect($stored->code_hash)->not->toBe($code);
    expect(Hash::check($code, $stored->code_hash))->toBeTrue();
});

it('requires a reason to disable an account, and logs it', function () {
    $this->actingAs($this->administrator, 'sanctum')
        ->patchJson('/api/v1/admin/users/ANPE-AG-002', ['statut' => 'desactive'])
        ->assertStatus(422);

    $this->actingAs($this->administrator, 'sanctum')
        ->patchJson('/api/v1/admin/users/ANPE-AG-002', [
            'statut' => 'desactive',
            'motif' => 'Depart de l agence.',
        ])
        ->assertOk()
        ->assertJsonPath('data.statut', 'desactive');

    // Disabling an account is a sensitive change.
    $this->assertDatabaseHas('audit_logs', [
        'module' => 'administration',
        'entite' => 'ANPE-AG-002',
        'criticite' => 'elevee',
    ]);
});

it('scopes supervision to the agent region', function () {
    // Supervision belongs to the director and the administrator; the
    // counsellor does not hold `superviser_agents`. A director placed in
    // one region still exercises the regional scope this asserts.
    $regional = User::create([
        'name' => 'Directeur Niamey',
        'email' => 'directeur.niamey@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'directeur',
        'statut' => 'valide',
        'matricule' => 'ANPE-AG-009',
        'region_id' => Region::where('code', 'niamey')->value('id'),
    ]);

    $response = $this->actingAs($regional, 'sanctum')
        ->getJson('/api/v1/supervision/agents')
        ->assertOk();

    // A regional agent supervises their own region and no other.
    $regions = collect($response->json('data'))->pluck('region_code')->unique();
    expect($regions->all())->toBe(['niamey']);
});

it('keeps the audit log read-only', function () {
    $this->actingAs($this->administrator, 'sanctum')
        ->getJson('/api/v1/admin/audit')
        ->assertOk();

    // There is no route to change or remove an entry, by design.
    $this->actingAs($this->administrator, 'sanctum')
        ->deleteJson('/api/v1/admin/audit/1')
        ->assertNotFound();
});

it('records creating an account and issuing its code', function () {
    // Both are acts only an administrator can take, and neither reached
    // the journal §5.3 keeps for traceability.
    $matricule = $this->actingAs($this->administrator, 'sanctum')
        ->postJson('/api/v1/admin/users', [
            'nom' => 'Garba',
            'prenom' => 'Moussa',
            'email' => 'moussa@anpe.ne',
            'role' => 'conseiller',
        ])
        ->assertCreated()
        ->json('data.matricule');

    $this->actingAs($this->administrator, 'sanctum')
        ->postJson("/api/v1/admin/users/{$matricule}/activation-code")
        ->assertOk();

    $entries = DB::table('audit_logs')->where('entite', $matricule)->get();

    expect($entries->pluck('action'))
        ->toContain('compte.creation')
        ->toContain('compte.code_activation');

    // The code itself is never written down: only its hash is stored.
    foreach ($entries as $entry) {
        expect((string) $entry->valeurs_apres)->not->toMatch('/\b\d{6}\b/');
    }
});
