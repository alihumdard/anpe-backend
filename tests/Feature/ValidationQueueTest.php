<?php

use App\Models\JobSeeker;
use App\Models\Region;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(Database\Seeders\ReferenceDataSeeder::class);

    $this->conseiller = User::create([
        'name' => 'Conseiller Niamey',
        'email' => 'conseiller@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'conseiller',
        'statut' => 'valide',
    ]);
});

/** A pending job seeker, with or without a confirmed address. */
function pendingSeeker(bool $emailConfirme): JobSeeker
{
    $user = User::create([
        'name' => 'Ali Testeur',
        'email' => 'ali'.random_int(1000, 9999).'@exemple.ne',
        'password' => 'Motdepasse1',
        'role' => 'demandeur',
        'statut' => 'en_attente',
        'region_id' => Region::where('code', 'niamey')->value('id'),
    ]);

    // email_verified_at is not fillable — the verification service sets it
    // with forceFill, and so does this.
    if ($emailConfirme) {
        $user->forceFill(['email_verified_at' => now()])->save();
    }

    return JobSeeker::create([
        'user_id' => $user->id,
        'identifiant_anpe' => 'ANPE-NE-2026-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
        'region_id' => $user->region_id,
        'date_naissance' => '1998-03-14',
        'completude' => 20,
    ]);
}

it('says in the queue whether the address is confirmed', function () {
    // Two files look identical to a counsellor otherwise, and the order
    // in §6.1 means one of them is not ready to be accepted.
    $confirme = pendingSeeker(true);
    $pas = pendingSeeker(false);

    $rows = collect(
        $this->actingAs($this->conseiller, 'sanctum')
            ->getJson('/api/v1/validation?filter[type]=demandeur')
            ->assertOk()
            ->json('data')
    )->keyBy('reference');

    expect($rows[$confirme->identifiant_anpe]['email_confirme'])->toBeTrue();
    expect($rows[$pas->identifiant_anpe]['email_confirme'])->toBeFalse();
});

it('refuses to validate an account whose address is unconfirmed', function () {
    $seeker = pendingSeeker(false);

    $this->actingAs($this->conseiller, 'sanctum')
        ->patchJson('/api/v1/validation/'.$seeker->identifiant_anpe, [
            'decision' => 'valide',
        ])
        ->assertStatus(422);

    expect($seeker->user->fresh()->statut)->toBe('en_attente');
});

it('validates an account whose address is confirmed', function () {
    $seeker = pendingSeeker(true);

    $this->actingAs($this->conseiller, 'sanctum')
        ->patchJson('/api/v1/validation/'.$seeker->identifiant_anpe, [
            'decision' => 'valide',
        ])
        ->assertOk();

    expect($seeker->user->fresh()->statut)->toBe('valide');
});

it('still refuses an unconfirmed account, which is how a bad file is cleared', function () {
    $seeker = pendingSeeker(false);

    $this->actingAs($this->conseiller, 'sanctum')
        ->patchJson('/api/v1/validation/'.$seeker->identifiant_anpe, [
            'decision' => 'rejete',
            'motif' => 'Dossier incomplet.',
        ])
        ->assertOk();

    expect($seeker->user->fresh()->statut)->toBe('rejete');
});

it('requires a reason to refuse', function () {
    $seeker = pendingSeeker(true);

    $this->actingAs($this->conseiller, 'sanctum')
        ->patchJson('/api/v1/validation/'.$seeker->identifiant_anpe, [
            'decision' => 'rejete',
        ])
        ->assertStatus(422);

    expect($seeker->user->fresh()->statut)->toBe('en_attente');
});

it('issues the ANPE card when the account is validated', function () {
    // §9.4: the card is created at validation, not on request.
    $seeker = pendingSeeker(true);

    expect(App\Models\AnpeCard::where('job_seeker_id', $seeker->id)->count())->toBe(0);

    $this->actingAs($this->conseiller)
        ->patchJson('/api/v1/validation/'.$seeker->identifiant_anpe, ['decision' => 'valide'])
        ->assertOk();

    $card = App\Models\AnpeCard::where('job_seeker_id', $seeker->id)->first();

    expect($card)->not->toBeNull()
        ->and($card->statut)->toBe('active')
        ->and($card->numero)->toBe($seeker->identifiant_anpe)
        ->and($card->qr_token)->not->toBeEmpty();
});

it('issues no card when the account is refused', function () {
    $seeker = pendingSeeker(true);

    $this->actingAs($this->conseiller)
        ->patchJson('/api/v1/validation/'.$seeker->identifiant_anpe,
            ['decision' => 'rejete', 'motif' => 'Dossier incomplet.'])
        ->assertOk();

    expect(App\Models\AnpeCard::where('job_seeker_id', $seeker->id)->count())->toBe(0);
});
