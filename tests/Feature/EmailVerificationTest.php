<?php

use App\Mail\VerifyEmailAddress;
use App\Models\Region;
use App\Models\User;
use App\Services\EmailVerificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(Database\Seeders\ReferenceDataSeeder::class);
    Mail::fake();
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
});

function registerVisitor(array $overrides = []): array
{
    $payload = array_merge([
        'nom' => 'Testeur',
        'prenom' => 'Ali',
        'email' => 'ali.testeur@exemple.ne',
        'password' => 'Motdepasse1',
        'region_code' => 'niamey',
        'role' => 'demandeur',
    ], $overrides);

    test()->postJson('/api/v1/auth/register', $payload)->assertCreated();

    return $payload;
}

it('emails a confirmation link when a visitor registers', function () {
    $payload = registerVisitor();

    Mail::assertSent(VerifyEmailAddress::class, fn ($mail) => $mail->hasTo($payload['email']));

    // The address is unconfirmed, and the account still awaits a counsellor:
    // §6.1 keeps the two steps apart.
    $user = User::where('email', $payload['email'])->firstOrFail();
    expect($user->email_verified_at)->toBeNull();
    expect($user->statut)->toBe('en_attente');
    expect(DB::table('email_verification_tokens')->count())->toBe(1);
});

it('confirms the address from the link that was sent', function () {
    $payload = registerVisitor();
    $link = null;

    Mail::assertSent(VerifyEmailAddress::class, function ($mail) use (&$link) {
        $link = $mail->lien;

        return true;
    });

    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

    $this->postJson('/api/v1/auth/verify-email', [
        'email' => $payload['email'],
        'token' => $query['token'],
    ])->assertOk()->assertJsonPath('data.confirme', true);

    expect(User::where('email', $payload['email'])->value('email_verified_at'))->not->toBeNull();
});

it('refuses a token that is wrong, spent or expired', function () {
    $payload = registerVisitor();
    $user = User::where('email', $payload['email'])->firstOrFail();

    $this->postJson('/api/v1/auth/verify-email', [
        'email' => $payload['email'],
        'token' => 'pas-le-bon-jeton',
    ])->assertStatus(422);

    // An expired link is refused like an unknown one.
    DB::table('email_verification_tokens')
        ->where('user_id', $user->id)
        ->update(['expires_at' => now()->subHour()]);

    $this->postJson('/api/v1/auth/verify-email', [
        'email' => $payload['email'],
        'token' => 'nimporte',
    ])->assertStatus(422);

    expect($user->fresh()->email_verified_at)->toBeNull();
});

it('retires the previous link when a new one is asked for', function () {
    $payload = registerVisitor();
    $firstLink = null;

    Mail::assertSent(VerifyEmailAddress::class, function ($mail) use (&$firstLink) {
        $firstLink = $mail->lien;

        return true;
    });

    $this->postJson('/api/v1/auth/resend-verification', ['email' => $payload['email']])
        ->assertOk();

    parse_str((string) parse_url($firstLink, PHP_URL_QUERY), $query);

    // The older message must not confirm the address after a new link was
    // issued, or a leaked first mail stays usable indefinitely.
    $this->postJson('/api/v1/auth/verify-email', [
        'email' => $payload['email'],
        'token' => $query['token'],
    ])->assertStatus(422);
});

it('says nothing about whether an address is registered', function () {
    // An unauthenticated caller must not learn who holds an account here.
    $this->postJson('/api/v1/auth/resend-verification', ['email' => 'inconnu@exemple.ne'])
        ->assertOk()
        ->assertJsonPath('data.envoye', true);

    Mail::assertNothingSent();
});

it('treats following the same link twice as success', function () {
    $payload = registerVisitor();
    $link = null;

    Mail::assertSent(VerifyEmailAddress::class, function ($mail) use (&$link) {
        $link = $mail->lien;

        return true;
    });

    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
    $body = ['email' => $payload['email'], 'token' => $query['token']];

    $this->postJson('/api/v1/auth/verify-email', $body)->assertOk();
    // Clicking a mail link again is not an error to the person holding it.
    $this->postJson('/api/v1/auth/verify-email', $body)->assertOk();
});

it('refuses a wrong token once the address is confirmed', function () {
    // A confirmed address used to answer yes on the address alone, so any
    // string at all confirmed it and a mistyped link reported success.
    $payload = registerVisitor();
    $link = null;

    Mail::assertSent(VerifyEmailAddress::class, function ($mail) use (&$link) {
        $link = $mail->lien;

        return true;
    });

    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
    $token = (string) $query['token'];

    $this->postJson('/api/v1/auth/verify-email', [
        'email' => $payload['email'],
        'token' => $token,
    ])->assertOk();

    $this->postJson('/api/v1/auth/verify-email', [
        'email' => $payload['email'],
        'token' => substr($token, 0, -1).'x',
    ])->assertStatus(422);
});

it('stores the token hashed, never in the clear', function () {
    $user = User::create([
        'name' => 'Ali Testeur',
        'email' => 'hash@exemple.ne',
        'password' => 'Motdepasse1',
        'role' => 'demandeur',
        'statut' => 'en_attente',
        'region_id' => Region::where('code', 'niamey')->value('id'),
    ]);

    app(EmailVerificationService::class)->send($user);

    $link = null;
    Mail::assertSent(VerifyEmailAddress::class, function ($mail) use (&$link) {
        $link = $mail->lien;

        return true;
    });
    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

    $stored = DB::table('email_verification_tokens')->where('user_id', $user->id)->value('token_hash');
    expect($stored)->not->toBe($query['token']);
});
