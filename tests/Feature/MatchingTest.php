<?php

use App\Models\Employer;
use App\Models\JobOffer;
use App\Models\JobSeeker;
use App\Models\QualificationLevel;
use App\Models\Region;
use App\Models\Sector;
use App\Models\Skill;
use App\Models\User;
use App\Services\MatchingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(Database\Seeders\ReferenceDataSeeder::class);

    $this->sector = Sector::where('code', 'btp')->first();
    $this->niamey = Region::where('code', 'niamey')->value('id');

    $user = User::create([
        'name' => 'Moussa Garba',
        'email' => 'moussa@exemple.ne',
        'password' => 'Motdepasse1',
        'role' => 'demandeur',
        'statut' => 'valide',
        'region_id' => $this->niamey,
    ]);

    $this->seeker = JobSeeker::create([
        'user_id' => $user->id,
        'identifiant_anpe' => 'ANPE-NE-2026-000001',
        'region_id' => $this->niamey,
        'sector_id' => $this->sector->id,
        'qualification_level_id' => QualificationLevel::where('code', 'licence')->value('id'),
        'experience' => 'plus_5_ans',
        'disponibilite' => 'immediate',
        'completude' => 90,
    ]);

    $this->employer = Employer::create([
        'identifiant_employeur' => 'EMP-NE-2026-00001',
        'raison_sociale' => 'Niger BTP',
        'sector_id' => $this->sector->id,
        'region_id' => $this->niamey,
        'statut' => 'valide',
    ]);
});

function offerWithSkills(array $skillNames, array $attributes = []): JobOffer
{
    $offer = JobOffer::create(array_merge([
        'reference' => 'OE-2026-' . str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
        'employer_id' => test()->employer->id,
        'intitule' => 'Chef de chantier',
        'sector_id' => test()->sector->id,
        'region_id' => test()->niamey,
        'qualification_level_id' => QualificationLevel::where('code', 'licence')->value('id'),
        'experience' => 'plus_5_ans',
        'nombre_postes' => 1,
        'statut' => 'publiee',
        'date_publication' => now()->subDay(),
    ], $attributes));

    $skills = Skill::whereIn('nom', $skillNames)->get();
    $offer->skills()->sync($skills->mapWithKeys(fn ($s) => [$s->id => ['nom' => $s->nom]])->all());

    return $offer->load('skills');
}

function giveSeekerSkills(array $names): void
{
    foreach ($names as $name) {
        DB::table('cv_skills')->insert([
            'job_seeker_id' => test()->seeker->id,
            'nom' => $name,
            'niveau' => 'intermediaire',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

it('awards a perfect score when everything matches', function () {
    $names = ['Lecture de plans', 'AutoCAD', 'Gestion de chantier'];
    giveSeekerSkills($names);
    $offer = offerWithSkills($names);

    $result = app(MatchingService::class)->score($this->seeker, $offer);

    // Same skills, same region, equal experience and diploma, available now.
    expect($result['score'])->toBe(100);
    expect(array_sum(array_column($result['detail'], 'obtenu')))->toBe(100);
});

it('never exceeds the configured total', function () {
    giveSeekerSkills(['Lecture de plans']);
    $offer = offerWithSkills(['Lecture de plans', 'AutoCAD']);

    $result = app(MatchingService::class)->score($this->seeker, $offer);

    // The weights total 100, so no combination may score above it.
    expect($result['score'])->toBeLessThanOrEqual(100);
    expect($result['detail']['competences']['obtenu'])->toBeLessThanOrEqual(40);
    // And each criterion says what it was worth, which is what the
    // screens need to show "20 / 40" rather than a bare 20.
    expect($result['detail']['competences']['total'])->toBe(40);
});

it('scores an offer in another region lower than one at home', function () {
    $names = ['Lecture de plans'];
    giveSeekerSkills($names);

    $home = offerWithSkills($names);
    $away = offerWithSkills($names, [
        'region_id' => Region::where('code', 'zinder')->value('id'),
    ]);

    $service = app(MatchingService::class);

    expect($service->score($this->seeker, $home)['score'])
        ->toBeGreaterThan($service->score($this->seeker, $away)['score']);
});

it('follows the weights an administrator changes', function () {
    $names = ['Lecture de plans'];
    giveSeekerSkills($names);
    $offer = offerWithSkills($names);

    $before = app(MatchingService::class)->score($this->seeker, $offer);

    // Move the whole weight onto location; the score must follow, because
    // the weights are read on every call rather than hardcoded.
    DB::table('matching_weights')->update(['poids' => 0]);
    DB::table('matching_weights')->where('critere', 'localisation')->update(['poids' => 100]);

    $after = app(MatchingService::class)->score($this->seeker, $offer);

    expect($after['detail']['localisation']['obtenu'])->toBe(100);
    expect($after['detail']['localisation']['total'])->toBe(100);
    expect($after['detail']['competences']['obtenu'])->toBe(0);
    expect($after)->not->toBe($before);
});

it('returns offers sorted by score', function () {
    $names = ['Lecture de plans', 'AutoCAD'];
    giveSeekerSkills($names);

    offerWithSkills($names);
    offerWithSkills(['Soudure']);

    $agent = User::create([
        'name' => 'Conseiller Niamey',
        'email' => 'conseiller@anpe.ne',
        'password' => 'Motdepasse1',
        'role' => 'conseiller',
        'statut' => 'valide',
    ]);

    $response = $this->actingAs($agent, 'sanctum')
        ->getJson('/api/v1/job-seekers/ANPE-NE-2026-000001/recommended-offers')
        ->assertOk();

    $scores = array_column($response->json('data'), 'score');
    expect($scores)->toBe(array_reverse(collect($scores)->sort()->values()->all()));
});
