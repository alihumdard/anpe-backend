<?php

use App\Models\AnpeCard;
use App\Models\JobSeeker;
use App\Models\Region;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

function makeSeeker(string $statut = 'valide'): JobSeeker
{
    $user = User::create([
        'name' => 'Aminata Ibrahim',
        'email' => 'aminata' . random_int(1000, 9999) . '@exemple.ne',
        'password' => 'Motdepasse1',
        'role' => 'demandeur',
        'statut' => $statut,
        'region_id' => Region::where('code', 'niamey')->value('id'),
    ]);

    return JobSeeker::create([
        'user_id' => $user->id,
        'identifiant_anpe' => 'ANPE-NE-2026-' . str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
        'region_id' => $user->region_id,
        'date_naissance' => '1998-03-14',
        'completude' => 80,
    ]);
}

it('issues a card with a PDF and a verification token', function () {
    $seeker = makeSeeker();

    $response = $this->actingAs($this->agent, 'sanctum')
        ->postJson('/api/v1/cards', ['demandeur_id' => $seeker->identifiant_anpe])
        ->assertCreated()
        ->assertJsonPath('data.statut', 'active');

    $card = AnpeCard::first();
    expect($card->qr_token)->toHaveLength(32);
    Storage::disk('local')->assertExists($card->pdf_chemin);
});

it('refuses a card to an account still awaiting validation', function () {
    $seeker = makeSeeker('en_attente');

    // The card is the agency's attestation; attesting to an unchecked
    // registration would be worth nothing.
    $this->actingAs($this->agent, 'sanctum')
        ->postJson('/api/v1/cards', ['demandeur_id' => $seeker->identifiant_anpe])
        ->assertStatus(422);
});

it('refuses a second active card for the same holder', function () {
    $seeker = makeSeeker();

    $this->actingAs($this->agent, 'sanctum')
        ->postJson('/api/v1/cards', ['demandeur_id' => $seeker->identifiant_anpe])
        ->assertCreated();

    $this->actingAs($this->agent, 'sanctum')
        ->postJson('/api/v1/cards', ['demandeur_id' => $seeker->identifiant_anpe])
        ->assertStatus(422);
});

it('requires a reason to suspend or revoke, and logs it', function () {
    $seeker = makeSeeker();
    $this->actingAs($this->agent, 'sanctum')
        ->postJson('/api/v1/cards', ['demandeur_id' => $seeker->identifiant_anpe]);

    $numero = $seeker->identifiant_anpe;

    $this->actingAs($this->agent, 'sanctum')
        ->patchJson("/api/v1/cards/{$numero}", ['statut' => 'revoquee'])
        ->assertStatus(422);

    $this->actingAs($this->agent, 'sanctum')
        ->patchJson("/api/v1/cards/{$numero}", [
            'statut' => 'revoquee',
            'motif' => 'Carte perdue.',
        ])
        ->assertOk()
        ->assertJsonPath('data.statut', 'revoquee');

    $this->assertDatabaseHas('audit_logs', [
        'module' => 'cartes',
        'entite' => $numero,
        'criticite' => 'elevee',
    ]);
});

it('discloses no personal data when verifying publicly', function () {
    $seeker = makeSeeker();
    $this->actingAs($this->agent, 'sanctum')
        ->postJson('/api/v1/cards', ['demandeur_id' => $seeker->identifiant_anpe]);

    $response = $this->getJson('/api/v1/verify/' . $seeker->identifiant_anpe)
        ->assertOk()
        ->assertJsonPath('data.found', true);

    // The surname is reduced to an initial, and nothing else is exposed.
    expect($response->json('data.titulaire'))->toBe('Aminata I.');
    expect($response->content())->not->toContain('1998-03-14');

    $this->getJson('/api/v1/verify/PASUNEVRAIECARTE')
        ->assertNotFound()
        ->assertJsonPath('data.found', false);
});
