<?php

use App\Models\Employer;
use App\Models\Region;
use App\Models\Sector;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Registering as an employer registers a company.
 *
 * The form collected a company name, an RCCM and a sector, and the
 * endpoint ignored all three: it created a user and nothing else, so
 * every employer who signed up had no company for their workspace to
 * scope itself to. The NIF is the fourth, asked for by the agency.
 */
beforeEach(function () {
    $this->seed(Database\Seeders\ReferenceDataSeeder::class);
    $this->region = Region::where('code', 'niamey')->value('code');
});

function employerPayload(array $overrides = []): array
{
    return array_merge([
        'nom' => 'Souleymane',
        'prenom' => 'Ibrahim',
        'email' => 'rh'.random_int(1000, 9999).'@entreprise.ne',
        'telephone' => '90112233',
        'password' => 'Motdepasse1',
        'region_code' => 'niamey',
        'role' => 'employeur',
        'raison_sociale' => 'Sahel Industries',
        'rccm' => 'NI-NIA-2026-B-1234',
        'nif' => '1234567/A',
        'secteur' => 'btp',
    ], $overrides);
}

it('creates the company and attaches the account to it', function () {
    $payload = employerPayload();

    $this->postJson('/api/v1/auth/register', $payload)->assertCreated();

    $employer = Employer::where('raison_sociale', 'Sahel Industries')->first();

    expect($employer)->not->toBeNull()
        ->and($employer->rccm)->toBe('NI-NIA-2026-B-1234')
        ->and($employer->nif)->toBe('1234567/A')
        ->and($employer->statut)->toBe('en_attente')
        ->and($employer->sector_id)->toBe(Sector::where('code', 'btp')->value('id'))
        ->and($employer->identifiant_employeur)->toStartWith('EMP-NE-');

    $user = User::where('email', $payload['email'])->first();

    expect(DB::table('employer_users')
        ->where('user_id', $user->id)
        ->where('employer_id', $employer->id)
        ->exists())->toBeTrue();
});

it('requires the NIF', function () {
    $this->postJson('/api/v1/auth/register', employerPayload(['nif' => '']))
        ->assertStatus(422)
        ->assertJsonValidationErrors('nif');
});

it('requires the company name, the RCCM and the sector', function () {
    $this->postJson('/api/v1/auth/register', employerPayload([
        'raison_sociale' => '', 'rccm' => '', 'secteur' => '',
    ]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['raison_sociale', 'rccm', 'secteur']);
});

it('refuses a sector that is not in the reference list', function () {
    $this->postJson('/api/v1/auth/register', employerPayload(['secteur' => 'inexistant']))
        ->assertStatus(422)
        ->assertJsonValidationErrors('secteur');
});

it('asks a job seeker for none of it', function () {
    $this->postJson('/api/v1/auth/register', [
        'nom' => 'Garba', 'prenom' => 'Amina',
        'email' => 'amina'.random_int(1000, 9999).'@exemple.ne',
        'password' => 'Motdepasse1',
        'region_code' => 'niamey',
        'role' => 'demandeur',
    ])->assertCreated();
});

it('numbers each company after the last one issued', function () {
    $this->postJson('/api/v1/auth/register', employerPayload())->assertCreated();
    $this->postJson('/api/v1/auth/register',
        employerPayload(['raison_sociale' => 'Niger Services']))->assertCreated();

    $numbers = Employer::orderBy('id')->pluck('identifiant_employeur');

    expect($numbers->unique())->toHaveCount($numbers->count());
});
