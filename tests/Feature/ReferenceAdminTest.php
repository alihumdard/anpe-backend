<?php

use App\Models\ContractType;
use App\Models\Employer;
use App\Models\QualificationLevel;
use App\Models\Region;
use App\Models\Sector;
use App\Models\Skill;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(Database\Seeders\ReferenceDataSeeder::class);

    $this->admin = User::create([
        'name' => 'Administrateur ANPE',
        'email' => 'admin@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'administrateur',
        'statut' => 'valide',
    ]);

    $this->agent = User::create([
        'name' => 'Conseiller Niamey',
        'email' => 'conseiller@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'conseiller',
        'statut' => 'valide',
    ]);
});

it('adds an entry to each reference list', function () {
    $cases = [
        ['sectors', ['code' => 'tourisme', 'nom' => 'Tourisme']],
        ['skills', ['nom' => 'Soudure TIG']],
        ['qualification-levels', ['code' => 'post_doc', 'nom' => 'Post-doctorat', 'rang' => 8]],
        ['contract-types', ['code' => 'portage', 'nom' => 'Portage salarial']],
    ];

    foreach ($cases as [$list, $payload]) {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/admin/reference/{$list}", $payload)
            ->assertCreated()
            ->assertJsonPath('data.nom', $payload['nom']);
    }

    expect(Sector::where('code', 'tourisme')->exists())->toBeTrue();
    expect(Skill::where('nom', 'Soudure TIG')->exists())->toBeTrue();
    expect(QualificationLevel::where('code', 'post_doc')->exists())->toBeTrue();
    expect(ContractType::where('code', 'portage')->exists())->toBeTrue();
});

it('keeps an entry the records still point at', function () {
    $sector = Sector::where('code', 'sante')->firstOrFail();

    Employer::create([
        'identifiant_employeur' => 'EMP-NE-2026-00001',
        'raison_sociale' => 'Clinique du Fleuve',
        'sector_id' => $sector->id,
        'region_id' => Region::where('code', 'niamey')->value('id'),
        'statut' => 'valide',
    ]);

    // Deleting it would leave that employer pointing at nothing.
    $this->actingAs($this->admin, 'sanctum')
        ->deleteJson("/api/v1/admin/reference/sectors/{$sector->id}")
        ->assertStatus(422);

    expect(Sector::find($sector->id))->not->toBeNull();
});

it('removes an entry nothing uses, and reports the count either way', function () {
    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/reference/sectors', ['code' => 'tourisme', 'nom' => 'Tourisme'])
        ->assertCreated()
        // The screen greys out the delete action from this, rather than
        // offering one the server will refuse.
        ->assertJsonPath('data.utilisations', 0);

    $created = Sector::where('code', 'tourisme')->firstOrFail();

    $this->actingAs($this->admin, 'sanctum')
        ->deleteJson("/api/v1/admin/reference/sectors/{$created->id}")
        ->assertNoContent();

    expect(Sector::where('code', 'tourisme')->exists())->toBeFalse();
});

it('renames an entry that is in use', function () {
    $sector = Sector::where('code', 'sante')->firstOrFail();

    // Correcting a label is safe; it is the identity that must not vanish.
    $this->actingAs($this->admin, 'sanctum')
        ->patchJson("/api/v1/admin/reference/sectors/{$sector->id}", ['nom' => 'Sante publique'])
        ->assertOk()
        ->assertJsonPath('data.nom', 'Sante publique');
});

it('refuses a duplicate code and a code that is not a slug', function () {
    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/reference/sectors', ['code' => 'sante', 'nom' => 'Autre'])
        ->assertStatus(422);

    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/reference/sectors', ['code' => 'Sante Publique!', 'nom' => 'Autre'])
        ->assertStatus(422);
});

it('lets an entry keep its own code when renamed', function () {
    $sector = Sector::where('code', 'sante')->firstOrFail();

    // The uniqueness rule must ignore the row being edited, or saving a
    // name change would collide with the entry's own code.
    $this->actingAs($this->admin, 'sanctum')
        ->patchJson("/api/v1/admin/reference/sectors/{$sector->id}", [
            'code' => 'sante',
            'nom' => 'Sante et action sociale',
        ])
        ->assertOk();
});

it('answers 404 for a list that does not exist', function () {
    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/v1/admin/reference/couleurs')
        ->assertNotFound();
});

it('keeps the reference lists to the administrator', function () {
    // §5.3 "Parametres et circuits" is the administrator's alone.
    $this->actingAs($this->agent, 'sanctum')
        ->getJson('/api/v1/admin/reference/sectors')
        ->assertForbidden();

    $this->actingAs($this->agent, 'sanctum')
        ->postJson('/api/v1/admin/reference/sectors', ['code' => 'x', 'nom' => 'X'])
        ->assertForbidden();

    // Signed out, the request is refused before it reaches the list.
    $this->getJson('/api/v1/admin/reference/sectors')
        ->assertStatus(403);
});

it('records every change to a reference list in the journal', function () {
    // §5.3 keeps a journal for traceability. These lists feed every
    // filter and form, and changing one went unrecorded entirely.
    $created = $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/v1/admin/reference/sectors', [
            'nom' => 'Menuiserie',
            'code' => 'menuiserie',
        ])
        ->assertCreated()
        ->json('data.id');

    $this->actingAs($this->admin, 'sanctum')
        ->patchJson("/api/v1/admin/reference/sectors/{$created}", [
            'nom' => 'Menuiserie & Ébénisterie',
        ])
        ->assertOk();

    $this->actingAs($this->admin, 'sanctum')
        ->deleteJson("/api/v1/admin/reference/sectors/{$created}")
        ->assertNoContent();

    $actions = DB::table('audit_logs')
        ->where('module', 'administration')
        ->pluck('action');

    expect($actions)->toContain('referentiel.creation');
    expect($actions)->toContain('referentiel.modification');
    expect($actions)->toContain('referentiel.suppression');
});
