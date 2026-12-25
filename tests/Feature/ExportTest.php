<?php

use App\Models\Employer;
use App\Models\JobOffer;
use App\Models\Region;
use App\Models\Sector;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * §12 — the exports behind the statistics screens.
 *
 * Two things matter beyond "it returns a file": §13 forbids the nominative
 * export of job seekers, and §5.2 scopes a regional user to their region.
 */
beforeEach(function () {
    $this->seed(Database\Seeders\ReferenceDataSeeder::class);

    $this->niamey = Region::where('code', 'niamey')->value('id');
    $this->tahoua = Region::where('code', 'tahoua')->value('id');

    $this->admin = User::create([
        'name' => 'Admin ANPE',
        'email' => 'admin@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'administrateur',
        'statut' => 'valide',
    ]);

    $this->employer = Employer::create([
        'identifiant_employeur' => 'EMP-NE-2026-00001',
        'raison_sociale' => 'SOMAIR Mines SA',
        'sector_id' => Sector::where('code', 'mines_energie')->value('id'),
        'region_id' => $this->niamey,
        'statut' => 'valide',
    ]);
});

function anOfferIn(int $regionId, string $reference): JobOffer
{
    return JobOffer::create([
        'reference' => $reference,
        'employer_id' => test()->employer->id,
        'intitule' => 'Soudeur industriel',
        'sector_id' => Sector::where('code', 'mines_energie')->value('id'),
        'region_id' => $regionId,
        'statut' => 'publiee',
    ]);
}

it('exports each set as a CSV', function (string $set) {
    $response = $this->actingAs($this->admin)
        ->get("/api/v1/exports/{$set}?format=csv");

    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('text/csv');
})->with(['statistiques', 'offres', 'demandeurs', 'visas', 'supervision']);

it('exports each set as a PDF', function (string $set) {
    $response = $this->actingAs($this->admin)
        ->get("/api/v1/exports/{$set}?format=pdf");

    $response->assertOk();
    expect($response->getContent())->toStartWith('%PDF-');
})->with(['statistiques', 'offres', 'visas']);

it('opens the CSV with a byte order mark so French Excel reads the accents', function () {
    $body = $this->actingAs($this->admin)
        ->get('/api/v1/exports/offres?format=csv')
        ->streamedContent();

    expect(substr($body, 0, 3))->toBe("\xEF\xBB\xBF");
});

it('separates the CSV with semicolons, as French Excel expects', function () {
    anOfferIn($this->niamey, 'OE-2026-00001');

    $body = $this->actingAs($this->admin)
        ->get('/api/v1/exports/offres?format=csv')
        ->streamedContent();

    expect($body)->toContain(';');
});

it('refuses an unknown set', function () {
    $this->actingAs($this->admin)
        ->getJson('/api/v1/exports/inventaire?format=csv')
        ->assertStatus(404);
});

it('refuses a format it cannot produce', function () {
    // No Excel library is installed, so xlsx must be refused rather than
    // served as something else under an .xlsx name.
    $this->actingAs($this->admin)
        ->getJson('/api/v1/exports/offres?format=xlsx')
        ->assertStatus(422);
});

it('refuses a user without the statistics permission', function () {
    $seeker = User::create([
        'name' => 'Aminata Souleymane',
        'email' => 'aminata@exemple.ne',
        'password' => 'Motdepasse1',
        'role' => 'demandeur',
        'statut' => 'valide',
    ]);

    $this->actingAs($seeker)
        ->getJson('/api/v1/exports/demandeurs?format=csv')
        ->assertStatus(403);
});

it('refuses an unauthenticated download', function () {
    $this->getJson('/api/v1/exports/offres?format=csv')
        ->assertStatus(401);
});

it('exports no personal detail of a job seeker', function () {
    // §13: the statistical export is anonymous. A name, an address or a
    // telephone number in this file would be a disclosure, not a statistic.
    $seeker = User::create([
        'name' => 'Aminata Souleymane',
        'email' => 'aminata@exemple.ne',
        'password' => 'Motdepasse1',
        'role' => 'demandeur',
        'statut' => 'valide',
        'telephone' => '+227 90 11 22 33',
    ]);

    $body = $this->actingAs($this->admin)
        ->get('/api/v1/exports/demandeurs?format=csv')
        ->streamedContent();

    expect($body)->not->toContain('Aminata');
    expect($body)->not->toContain('Souleymane');
    expect($body)->not->toContain('aminata@exemple.ne');
    expect($body)->not->toContain('90 11 22 33');
});

it('gives a national user every region', function () {
    anOfferIn($this->niamey, 'OE-2026-00001');
    anOfferIn($this->tahoua, 'OE-2026-00002');

    $body = $this->actingAs($this->admin)
        ->get('/api/v1/exports/offres?format=csv')
        ->streamedContent();

    expect($body)->toContain('OE-2026-00001');
    expect($body)->toContain('OE-2026-00002');
});

it('honours a region a national user asks for', function () {
    anOfferIn($this->niamey, 'OE-2026-00001');
    anOfferIn($this->tahoua, 'OE-2026-00002');

    $body = $this->actingAs($this->admin)
        ->get('/api/v1/exports/offres?format=csv&filter[region_code]=tahoua')
        ->streamedContent();

    expect($body)->toContain('OE-2026-00002');
    expect($body)->not->toContain('OE-2026-00001');
});

it('scopes a regional user to their own region', function () {
    anOfferIn($this->niamey, 'OE-2026-00001');
    anOfferIn($this->tahoua, 'OE-2026-00002');

    $regional = User::create([
        'name' => 'Directeur Niamey',
        'email' => 'dr.niamey@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'directeur',
        'statut' => 'valide',
        'region_id' => $this->niamey,
    ]);

    $body = $this->actingAs($regional)
        ->get('/api/v1/exports/offres?format=csv')
        ->streamedContent();

    expect($body)->toContain('OE-2026-00001');
    expect($body)->not->toContain('OE-2026-00002');
});

it('does not let a regional user ask for another region', function () {
    anOfferIn($this->niamey, 'OE-2026-00001');
    anOfferIn($this->tahoua, 'OE-2026-00002');

    $regional = User::create([
        'name' => 'Directeur Niamey',
        'email' => 'dr.niamey@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'directeur',
        'statut' => 'valide',
        'region_id' => $this->niamey,
    ]);

    // Asking for Tahoua explicitly must not widen what Niamey may read.
    $body = $this->actingAs($regional)
        ->get('/api/v1/exports/offres?format=csv&filter[region_code]=tahoua')
        ->streamedContent();

    expect($body)->not->toContain('OE-2026-00002');
});
