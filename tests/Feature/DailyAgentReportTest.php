<?php

use App\Models\Region;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

/**
 * §10.3 — the daily report the directors receive at 18h00 Niger time.
 *
 * daily_agent_reports was read by the supervision screens and written by
 * nothing, so every stored report was a row that never existed.
 */
beforeEach(function () {
    $this->seed(Database\Seeders\ReferenceDataSeeder::class);

    $this->conseiller = User::create([
        'name' => 'Conseiller Niamey',
        'email' => 'conseiller@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'conseiller',
        'statut' => 'valide',
        'matricule' => 'ANPE-AG-001',
        'region_id' => Region::where('code', 'niamey')->value('id'),
    ]);
});

function anActivity(string $type, string $at): void
{
    DB::table('user_activity')->insert([
        'user_id' => test()->conseiller->id,
        'type' => $type,
        'libelle' => 'Action',
        'effectue_at' => $at,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function theReport(): ?object
{
    return DB::table('daily_agent_reports')
        ->where('user_id', test()->conseiller->id)
        ->first();
}

it('stores a report per agent for the day', function () {
    anActivity('validation_compte', '2026-12-20 09:00:00');
    anActivity('validation_offre', '2026-12-20 10:00:00');
    anActivity('traitement_visa', '2026-12-20 11:00:00');

    $this->artisan('anpe:daily-reports', ['--date' => '2026-12-20', '--no-mail' => true])
        ->assertExitCode(0);

    $report = theReport();

    expect($report)->not->toBeNull();
    expect($report->comptes_valides)->toBe(1);
    expect($report->offres_validees)->toBe(1);
    expect($report->dossiers_traites)->toBe(1);
    expect($report->autres_actions)->toBe(0);
});

it('files an unrecognised action under other work rather than losing it', function () {
    anActivity('autre', '2026-12-20 09:00:00');

    $this->artisan('anpe:daily-reports', ['--date' => '2026-12-20', '--no-mail' => true]);

    expect(theReport()->autres_actions)->toBe(1);
});

it('does not duplicate the report when the command runs twice', function () {
    anActivity('validation_compte', '2026-12-20 09:00:00');

    $this->artisan('anpe:daily-reports', ['--date' => '2026-12-20', '--no-mail' => true]);
    $this->artisan('anpe:daily-reports', ['--date' => '2026-12-20', '--no-mail' => true]);

    expect(
        DB::table('daily_agent_reports')
            ->where('user_id', $this->conseiller->id)
            ->where('date_rapport', '2026-12-20')
            ->count()
    )->toBe(1);
});

it('corrects the day on a re-run instead of stacking a second row', function () {
    anActivity('validation_compte', '2026-12-20 09:00:00');
    $this->artisan('anpe:daily-reports', ['--date' => '2026-12-20', '--no-mail' => true]);

    anActivity('validation_compte', '2026-12-20 10:00:00');
    $this->artisan('anpe:daily-reports', ['--date' => '2026-12-20', '--no-mail' => true]);

    expect(theReport()->comptes_valides)->toBe(2);
});

it('leaves the handling time unknown when there is too little to measure', function () {
    // One action gives no interval at all. Reporting "0 min" would be a
    // figure a director could act on, and it would be made up.
    anActivity('validation_compte', '2026-12-20 09:00:00');

    $this->artisan('anpe:daily-reports', ['--date' => '2026-12-20', '--no-mail' => true]);

    expect(theReport()->delai_moyen)->toBeNull();
});

it('measures the handling time once there is an interval', function () {
    anActivity('validation_compte', '2026-12-20 09:00:00');
    anActivity('validation_offre', '2026-12-20 09:30:00');

    $this->artisan('anpe:daily-reports', ['--date' => '2026-12-20', '--no-mail' => true]);

    expect(theReport()->delai_moyen)->toBe('30 min');
});

it('reads a long gap in hours rather than in many minutes', function () {
    anActivity('validation_compte', '2026-12-20 09:00:00');
    anActivity('validation_offre', '2026-12-20 11:30:00');

    $this->artisan('anpe:daily-reports', ['--date' => '2026-12-20', '--no-mail' => true]);

    expect(theReport()->delai_moyen)->toBe('2h30');
});

it('does not report on a job seeker', function () {
    $seeker = User::create([
        'name' => 'Aminata Souleymane',
        'email' => 'aminata@exemple.ne',
        'password' => 'Motdepasse1',
        'role' => 'demandeur',
        'statut' => 'valide',
    ]);

    $this->artisan('anpe:daily-reports', ['--date' => '2026-12-20', '--no-mail' => true]);

    expect(DB::table('daily_agent_reports')->where('user_id', $seeker->id)->count())->toBe(0);
});

it('mails the day to a director', function () {
    Mail::fake();

    User::create([
        'name' => 'Directeur General',
        'email' => 'dg@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'directeur',
        'statut' => 'valide',
    ]);

    anActivity('validation_compte', '2026-12-20 09:00:00');

    $this->artisan('anpe:daily-reports', ['--date' => '2026-12-20']);

    Mail::assertSent(App\Mail\DailyAgentReport::class);
});

it('does not send another region figures', function () {
    Mail::fake();

    // §5.2: Tahoua's director must not read Niamey's figures. The only agent
    // who worked that day sits in Niamey, so Tahoua's day is empty and no
    // mail goes out at all.
    User::create([
        'name' => 'Directeur Tahoua',
        'email' => 'dr.tahoua@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'directeur',
        'statut' => 'valide',
        'region_id' => Region::where('code', 'tahoua')->value('id'),
    ]);

    anActivity('validation_compte', '2026-12-20 09:00:00');

    $this->artisan('anpe:daily-reports', ['--date' => '2026-12-20']);

    Mail::assertNothingSent();
});

it('sends a regional director the agents of their own region', function () {
    Mail::fake();

    $tahoua = Region::where('code', 'tahoua')->value('id');

    User::create([
        'name' => 'Directeur Tahoua',
        'email' => 'dr.tahoua@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'directeur',
        'statut' => 'valide',
        'region_id' => $tahoua,
    ]);

    $local = User::create([
        'name' => 'Conseiller Tahoua',
        'email' => 'c.tahoua@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'conseiller',
        'statut' => 'valide',
        'matricule' => 'ANPE-AG-002',
        'region_id' => $tahoua,
    ]);

    DB::table('user_activity')->insert([
        'user_id' => $local->id,
        'type' => 'validation_compte',
        'libelle' => 'Action',
        'effectue_at' => '2026-12-20 09:00:00',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Niamey worked that day too, and must not appear in Tahoua's mail.
    anActivity('validation_offre', '2026-12-20 09:00:00');

    $this->artisan('anpe:daily-reports', ['--date' => '2026-12-20']);

    Mail::assertSent(App\Mail\DailyAgentReport::class, function ($mail) {
        $names = array_map(fn ($r) => $r->name, $mail->lignes);

        return in_array('Conseiller Tahoua', $names, true)
            && ! in_array('Conseiller Niamey', $names, true);
    });
});

it('sends nothing when asked not to mail', function () {
    Mail::fake();

    User::create([
        'name' => 'Directeur General',
        'email' => 'dg@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'directeur',
        'statut' => 'valide',
    ]);

    anActivity('validation_compte', '2026-12-20 09:00:00');

    $this->artisan('anpe:daily-reports', ['--date' => '2026-12-20', '--no-mail' => true]);

    Mail::assertNothingSent();
});
