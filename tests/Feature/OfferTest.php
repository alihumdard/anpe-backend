<?php

use App\Models\Employer;
use App\Models\JobOffer;
use App\Models\Region;
use App\Models\Sector;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(Database\Seeders\ReferenceDataSeeder::class);

    $this->employer = Employer::create([
        'identifiant_employeur' => 'EMP-NE-2026-00001',
        'raison_sociale' => 'SOMAIR Mines SA',
        'sector_id' => Sector::where('code', 'mines_energie')->value('id'),
        'region_id' => Region::where('code', 'agadez')->value('id'),
        'statut' => 'valide',
    ]);
});

function makeOffer(array $attributes = []): JobOffer
{
    return JobOffer::create(array_merge([
        'reference' => 'OE-2026-' . str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
        'employer_id' => test()->employer->id,
        'intitule' => 'Ingenieur geotechnique',
        'sector_id' => Sector::where('code', 'mines_energie')->value('id'),
        'region_id' => Region::where('code', 'agadez')->value('id'),
        'nombre_postes' => 1,
        'statut' => 'publiee',
        'date_publication' => now()->subDay(),
    ], $attributes));
}

it('lists only published offers publicly', function () {
    makeOffer(['reference' => 'OE-2026-00001', 'statut' => 'publiee']);
    makeOffer(['reference' => 'OE-2026-00002', 'statut' => 'brouillon']);
    makeOffer(['reference' => 'OE-2026-00003', 'statut' => 'en_attente']);

    $response = $this->getJson('/api/v1/offers/public')->assertOk();

    // A draft must never reach the public site.
    expect($response->json('meta.total'))->toBe(1);
    expect($response->json('data.0.id'))->toBe('OE-2026-00001');
});

it('hides an offer whose closing date has passed', function () {
    makeOffer(['reference' => 'OE-2026-00010', 'date_limite' => now()->subDay()]);

    expect($this->getJson('/api/v1/offers/public')->json('meta.total'))->toBe(0);
});

it('returns relations as codes, not identifiers', function () {
    makeOffer(['reference' => 'OE-2026-00020']);

    $this->getJson('/api/v1/offers/OE-2026-00020')
        ->assertOk()
        // The frontend's JobOffer type expects codes and a public reference.
        ->assertJsonPath('data.id', 'OE-2026-00020')
        ->assertJsonPath('data.secteur', 'mines_energie')
        ->assertJsonPath('data.region_code', 'agadez');
});

it('scopes the staff listing to the agent region', function () {
    makeOffer(['reference' => 'OE-2026-00030', 'statut' => 'en_attente']);

    $niamey = Employer::create([
        'identifiant_employeur' => 'EMP-NE-2026-00002',
        'raison_sociale' => 'Niger BTP',
        'sector_id' => Sector::where('code', 'btp')->value('id'),
        'region_id' => Region::where('code', 'niamey')->value('id'),
        'statut' => 'valide',
    ]);
    makeOffer([
        'reference' => 'OE-2026-00031',
        'employer_id' => $niamey->id,
        'region_id' => Region::where('code', 'niamey')->value('id'),
    ]);

    $agent = User::create([
        'name' => 'Conseiller Agadez',
        'email' => 'agadez@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'conseiller',
        'statut' => 'valide',
        'region_id' => Region::where('code', 'agadez')->value('id'),
    ]);

    $response = $this->actingAs($agent, 'sanctum')
        ->getJson('/api/v1/offers')
        ->assertOk();

    // An agent sees their own region and no other.
    expect($response->json('meta.total'))->toBe(1);
    expect($response->json('data.0.region_code'))->toBe('agadez');
});

it('requires authentication to list or create', function () {
    $this->getJson('/api/v1/offers')->assertUnauthorized();
    $this->postJson('/api/v1/offers', [])->assertUnauthorized();
});

it('requires a reason to refuse an offer, and records the decision', function () {
    makeOffer(['reference' => 'OE-2026-00040', 'statut' => 'en_attente']);

    $director = User::create([
        'name' => 'Directeur General',
        'email' => 'directeur@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'directeur',
        'statut' => 'valide',
    ]);

    $this->actingAs($director, 'sanctum')
        ->patchJson('/api/v1/offers/OE-2026-00040/status', ['statut' => 'rejetee'])
        ->assertStatus(422);

    $this->actingAs($director, 'sanctum')
        ->patchJson('/api/v1/offers/OE-2026-00040/status', [
            'statut' => 'rejetee',
            'motif' => 'Description insuffisante.',
        ])
        ->assertOk()
        ->assertJsonPath('data.statut', 'rejetee');

    // job_offers has no motif column, so the reason lives in the audit log.
    $this->assertDatabaseHas('audit_logs', [
        'module' => 'offres',
        'entite' => 'OE-2026-00040',
    ]);
});

it('sets the publication date when an offer is published', function () {
    makeOffer(['reference' => 'OE-2026-00050', 'statut' => 'en_attente', 'date_publication' => null]);

    $director = User::create([
        'name' => 'Directeur General',
        'email' => 'directeur2@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'directeur',
        'statut' => 'valide',
    ]);

    $response = $this->actingAs($director, 'sanctum')
        ->patchJson('/api/v1/offers/OE-2026-00050/status', ['statut' => 'publiee'])
        ->assertOk();

    expect($response->json('data.date_publication'))->not->toBeNull();
});
