<?php

use App\Models\Region;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(Database\Seeders\ReferenceDataSeeder::class);
});

function makeUser(array $attributes = []): User
{
    return User::create(array_merge([
        'name' => 'Aminata Issoufou',
        'email' => 'aminata@exemple.ne',
        'password' => 'Motdepasse1',
        'role' => 'conseiller',
        'statut' => 'valide',
        'region_id' => Region::where('code', 'niamey')->value('id'),
    ], $attributes));
}

it('signs a validated user in and returns a token', function () {
    makeUser();

    $response = $this->postJson('/api/v1/auth/login', [
        'email' => 'aminata@exemple.ne',
        'password' => 'Motdepasse1',
    ]);

    $response->assertOk()
        ->assertJsonPath('data.user.role', 'conseiller')
        ->assertJsonPath('data.user.regionCode', 'niamey');

    expect($response->json('data.token'))->toBeString()->not->toBeEmpty();
});

it('refuses a wrong password and an unknown address with the same message', function () {
    makeUser();

    $wrongPassword = $this->postJson('/api/v1/auth/login', [
        'email' => 'aminata@exemple.ne',
        'password' => 'incorrect',
    ]);

    $unknownEmail = $this->postJson('/api/v1/auth/login', [
        'email' => 'personne@exemple.ne',
        'password' => 'Motdepasse1',
    ]);

    // Identical responses, so the endpoint cannot be used to discover which
    // addresses have accounts.
    $wrongPassword->assertStatus(422);
    $unknownEmail->assertStatus(422);
    expect($unknownEmail->json('errors.email'))
        ->toBe($wrongPassword->json('errors.email'));
});

it('refuses an account that is still awaiting validation', function () {
    makeUser(['statut' => 'en_attente']);

    $this->postJson('/api/v1/auth/login', [
        'email' => 'aminata@exemple.ne',
        'password' => 'Motdepasse1',
    ])->assertStatus(422);
});

it('registers a job seeker awaiting validation, with an identifier', function () {
    $response = $this->postJson('/api/v1/auth/register', [
        'nom' => 'Garba',
        'prenom' => 'Moussa',
        'email' => 'moussa@exemple.ne',
        'password' => 'Motdepasse1',
        'region_code' => 'maradi',
        'role' => 'demandeur',
    ]);

    $response->assertCreated()
        // A registration cannot validate itself: a counsellor decides.
        ->assertJsonPath('data.statut', 'en_attente');

    expect($response->json('data.publicId'))->toStartWith('ANPE-NE-');
    $this->assertDatabaseHas('job_seekers', [
        'identifiant_anpe' => $response->json('data.publicId'),
    ]);
});

it('revokes the token on sign out', function () {
    $user = makeUser();
    $token = $user->createToken('test')->plainTextToken;

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/v1/auth/logout')
        ->assertOk();

    // Assert on the stored token rather than a second request: the test
    // client resolves the user once per boot, so a follow-up call inside
    // the same process still sees the already-resolved user even though a
    // real one would not.
    expect($user->tokens()->count())->toBe(0);
});

it('activates an account with a single-use code', function () {
    $user = makeUser(['statut' => 'en_attente']);

    DB::table('activation_codes')->insert([
        'user_id' => $user->id,
        'code_hash' => Hash::make('123456'),
        'expires_at' => now()->addDay(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->postJson('/api/v1/auth/activate', [
        'email' => $user->email,
        'code' => '123456',
        'password' => 'Nouveaumotdepasse1',
    ])->assertOk()->assertJsonPath('data.user.statut', 'valide');

    // The code is spent: a second use fails.
    $this->postJson('/api/v1/auth/activate', [
        'email' => $user->email,
        'code' => '123456',
        'password' => 'encoreunautre',
    ])->assertStatus(422);
});
