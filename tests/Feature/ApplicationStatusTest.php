<?php

use App\Models\Application;
use App\Models\Employer;
use App\Models\JobOffer;
use App\Models\JobSeeker;
use App\Models\Region;
use App\Models\Sector;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/**
 * Who may move a candidature along, and what each move records.
 *
 * The route carried auth:sanctum and nothing else, so every signed-in
 * account could rule on every application — a job seeker included, on
 * their own. These cover the rule that replaced it.
 */
beforeEach(function () {
    $this->seed(Database\Seeders\ReferenceDataSeeder::class);

    $region = Region::where('code', 'niamey')->value('id');
    $sector = Sector::where('code', 'btp')->first();

    $make = function (string $role, string $email) use ($region) {
        return User::create([
            'name' => ucfirst($role) . ' Test',
            'email' => $email,
            'password' => 'Motdepasse1',
            'role' => $role,
            'statut' => 'valide',
            'region_id' => $region,
        ]);
    };

    $this->seekerUser = $make('demandeur', 'seeker@exemple.ne');
    $this->ownerUser = $make('employeur', 'owner@exemple.ne');
    $this->otherUser = $make('employeur', 'other@exemple.ne');
    $this->staff = $make('conseiller', 'conseiller@anpe.ne');

    $this->seeker = JobSeeker::create([
        'user_id' => $this->seekerUser->id,
        'identifiant_anpe' => 'ANPE-NE-2026-000001',
        'region_id' => $region,
        'sector_id' => $sector->id,
        'completude' => 80,
    ]);

    // An account is attached to its company through employer_users,
    // the pivot /me/employer reads; employers carry no user_id.
    $employer = function (User $u, string $id, string $nom) use ($sector, $region) {
        $company = Employer::create([
            'identifiant_employeur' => $id,
            'raison_sociale' => $nom,
            'sector_id' => $sector->id,
            'region_id' => $region,
            'statut' => 'valide',
        ]);

        DB::table('employer_users')->insert([
            'employer_id' => $company->id,
            'user_id' => $u->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $company;
    };

    $this->owner = $employer($this->ownerUser, 'EMP-NE-2026-00001', 'Niger BTP');
    $this->other = $employer($this->otherUser, 'EMP-NE-2026-00002', 'Sahel SA');

    $offer = JobOffer::create([
        'reference' => 'OE-2026-00001',
        'employer_id' => $this->owner->id,
        'intitule' => 'Macon',
        'description' => 'Description de poste.',
        'sector_id' => $sector->id,
        'region_id' => $region,
        'statut' => 'publiee',
        'date_publication' => now(),
    ]);

    $this->application = Application::create([
        'reference' => 'CD-2026-00001',
        'job_offer_id' => $offer->id,
        'job_seeker_id' => $this->seeker->id,
        'statut' => 'recue',
        'score' => 70,
        'date_candidature' => now(),
    ]);
});

$patch = fn (string $statut, array $extra = []) => array_merge(['statut' => $statut], $extra);

it('lets the employer who owns the offer move the candidature along', function () use ($patch) {
    $this->actingAs($this->ownerUser)
        ->patchJson('/api/v1/applications/CD-2026-00001/status', $patch('preselectionnee'))
        ->assertOk()
        ->assertJsonPath('data.statut', 'preselectionnee');

    expect($this->application->fresh()->statut)->toBe('preselectionnee');
});

it('lets staff move the candidature along', function () use ($patch) {
    $this->actingAs($this->staff)
        ->patchJson('/api/v1/applications/CD-2026-00001/status', $patch('entretien'))
        ->assertOk();
});

it('refuses an employer who does not own the offer', function () use ($patch) {
    $this->actingAs($this->otherUser)
        ->patchJson('/api/v1/applications/CD-2026-00001/status', $patch('retenue'))
        ->assertForbidden();

    expect($this->application->fresh()->statut)->toBe('recue');
});

it('refuses the job seeker whose application it is', function () use ($patch) {
    $this->actingAs($this->seekerUser)
        ->patchJson('/api/v1/applications/CD-2026-00001/status', $patch('retenue'))
        ->assertForbidden();

    expect($this->application->fresh()->statut)->toBe('recue');
});

it('requires a reason when the candidature is rejected', function () use ($patch) {
    $this->actingAs($this->ownerUser)
        ->patchJson('/api/v1/applications/CD-2026-00001/status', $patch('rejetee'))
        ->assertStatus(422)
        ->assertJsonValidationErrors('commentaire');
});

it('records the reason it was given with the rejection', function () use ($patch) {
    $this->actingAs($this->ownerUser)
        ->patchJson('/api/v1/applications/CD-2026-00001/status',
            $patch('rejetee', ['commentaire' => 'Profil trop eloigne du poste.']))
        ->assertOk();

    $row = DB::table('application_status_history')
        ->where('application_id', $this->application->id)
        ->where('statut', 'rejetee')
        ->first();

    expect($row)->not->toBeNull()
        ->and($row->commentaire)->toBe('Profil trop eloigne du poste.')
        ->and($row->auteur_id)->toBe($this->ownerUser->id);
});

it('keeps the interview details it is given', function () use ($patch) {
    $this->actingAs($this->ownerUser)
        ->patchJson('/api/v1/applications/CD-2026-00001/status', $patch('entretien', [
            'entretien' => [
                'date' => '2027-01-15 09:30:00',
                'lieu' => 'Siege ANPE, Niamey',
                'type' => 'presentiel',
            ],
        ]))
        ->assertOk();

    $fresh = $this->application->fresh();
    expect($fresh->statut)->toBe('entretien')
        ->and($fresh->entretien_lieu)->toBe('Siege ANPE, Niamey')
        ->and($fresh->entretien_type)->toBe('presentiel');
});

it('refuses a status the lifecycle does not define', function () use ($patch) {
    $this->actingAs($this->ownerUser)
        ->patchJson('/api/v1/applications/CD-2026-00001/status', $patch('embauchee'))
        ->assertStatus(422)
        ->assertJsonValidationErrors('statut');
});
