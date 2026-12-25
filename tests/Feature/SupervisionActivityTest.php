<?php

use App\Models\Employer;
use App\Models\JobOffer;
use App\Models\Region;
use App\Models\Sector;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * §10 — supervision only works if something records the work.
 *
 * The dashboards read user_activity in five places and nothing ever wrote
 * to it, so a director's screens were correct and permanently empty.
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

    $this->employer = Employer::create([
        'identifiant_employeur' => 'EMP-NE-2026-00001',
        'raison_sociale' => 'SOMAIR Mines SA',
        'sector_id' => Sector::where('code', 'mines_energie')->value('id'),
        'region_id' => Region::where('code', 'niamey')->value('id'),
        'statut' => 'valide',
    ]);
});

function anOffer(string $statut = 'en_attente'): JobOffer
{
    return JobOffer::create([
        'reference' => 'OE-2026-00001',
        'employer_id' => test()->employer->id,
        'intitule' => 'Soudeur industriel',
        'sector_id' => Sector::where('code', 'mines_energie')->value('id'),
        'region_id' => Region::where('code', 'niamey')->value('id'),
        'statut' => $statut,
    ]);
}

it('records an activity when a conseiller rules on an offer', function () {
    anOffer();

    $this->actingAs($this->conseiller)
        ->patchJson('/api/v1/validation/OE-2026-00001', ['decision' => 'valide'])
        ->assertOk();

    $row = DB::table('user_activity')->first();

    expect($row)->not->toBeNull();
    expect($row->type)->toBe('validation_offre');
    expect($row->user_id)->toBe($this->conseiller->id);
});

it('marks the agent active when they act', function () {
    anOffer();

    expect($this->conseiller->derniere_activite_at)->toBeNull();

    $this->actingAs($this->conseiller)
        ->patchJson('/api/v1/validation/OE-2026-00001', ['decision' => 'valide'])
        ->assertOk();

    expect($this->conseiller->fresh()->derniere_activite_at)->not->toBeNull();
});

it('does not record a job seeker as supervised work', function () {
    $seeker = User::create([
        'name' => 'Aminata Souleymane',
        'email' => 'aminata@exemple.ne',
        'password' => 'Motdepasse1',
        'role' => 'demandeur',
        'statut' => 'valide',
    ]);

    // Whatever a seeker does, an agent's day must not fill up with it.
    App\Services\ActivityLog::record(
        tap(request(), fn ($r) => $r->setUserResolver(fn () => $seeker)),
        App\Services\ActivityLog::OTHER,
        'Action du demandeur',
    );

    expect(DB::table('user_activity')->count())->toBe(0);
});

it('shows the agent online on the supervision dashboard once they act', function () {
    anOffer();

    $this->actingAs($this->conseiller)
        ->patchJson('/api/v1/validation/OE-2026-00001', ['decision' => 'valide'])
        ->assertOk();

    $admin = User::create([
        'name' => 'Admin ANPE',
        'email' => 'admin@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'administrateur',
        'statut' => 'valide',
    ]);

    $response = $this->actingAs($admin)
        ->getJson('/api/v1/supervision/summary')
        ->assertOk();

    expect($response->json('data.actions_jour'))->toBe(1);
    expect($response->json('data.en_ligne'))->toBeGreaterThanOrEqual(1);
});

it('counts the day in Niger time, not the server zone', function () {
    // 23:30 UTC is already the next day in Niamey (UTC+1). Counting the
    // day in UTC would file this action under the wrong date, and the
    // agent's screen would show a day that is over.
    $local = now()->timezone('Africa/Niamey');

    DB::table('user_activity')->insert([
        'user_id' => $this->conseiller->id,
        'type' => 'validation_compte',
        'libelle' => 'Validation acceptee',
        'effectue_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    // Reading an agent's day is a director's job, not the agent's own.
    $directeur = User::create([
        'name' => 'Directeur General',
        'email' => 'dg@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'administrateur',
        'statut' => 'valide',
    ]);

    $response = $this->actingAs($directeur)
        ->getJson('/api/v1/supervision/agents/ANPE-AG-001/report')
        ->assertOk();

    expect($response->json('data.date'))->toBe($local->toDateString());
    expect($response->json('data.comptes_valides'))->toBe(1);
});

it('records a staff sign-in as attendance', function () {
    $this->postJson('/api/v1/auth/login', [
        'email' => 'conseiller@anpe.ne',
        'password' => 'Motdepasse1',
    ])->assertOk();

    $session = DB::table('login_sessions')->first();

    expect($session)->not->toBeNull();
    expect($session->user_id)->toBe($this->conseiller->id);
    expect($session->deconnecte_at)->toBeNull();
});

it('does not record a job seeker sign-in as attendance', function () {
    User::create([
        'name' => 'Aminata Souleymane',
        'email' => 'aminata@exemple.ne',
        'password' => 'Motdepasse1',
        'role' => 'demandeur',
        'statut' => 'valide',
    ]);

    $this->postJson('/api/v1/auth/login', [
        'email' => 'aminata@exemple.ne',
        'password' => 'Motdepasse1',
    ])->assertOk();

    expect(DB::table('login_sessions')->count())->toBe(0);
});

it('closes the open session when the agent signs out', function () {
    $token = $this->postJson('/api/v1/auth/login', [
        'email' => 'conseiller@anpe.ne',
        'password' => 'Motdepasse1',
    ])->json('data.token');

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/v1/auth/logout')
        ->assertOk();

    expect(DB::table('login_sessions')->value('deconnecte_at'))->not->toBeNull();
});
