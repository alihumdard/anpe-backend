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
 * Who may edit an offer, and who may publish one.
 *
 * Both routes carried auth:sanctum and nothing else, so any signed-in
 * account could rewrite or publish any employer's offer. Publishing is
 * separately the agency's call: §6.2 puts an offer in front of a
 * conseiller before it goes public.
 */
beforeEach(function () {
    $this->seed(Database\Seeders\ReferenceDataSeeder::class);

    $region = Region::where('code', 'niamey')->value('id');
    $sector = Sector::where('code', 'btp')->first();

    $make = fn (string $role, string $email) => User::create([
        'name' => ucfirst($role) . ' Test',
        'email' => $email,
        'password' => 'Motdepasse1',
        'role' => $role,
        'statut' => 'valide',
        'region_id' => $region,
    ]);

    $this->seekerUser = $make('demandeur', 'seeker@exemple.ne');
    $this->ownerUser = $make('employeur', 'owner@exemple.ne');
    $this->otherUser = $make('employeur', 'other@exemple.ne');
    $this->staff = $make('conseiller', 'conseiller@anpe.ne');

    $attach = function (User $u, string $id, string $nom) use ($sector, $region) {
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

    $this->owner = $attach($this->ownerUser, 'EMP-NE-2026-00001', 'Niger BTP');
    $attach($this->otherUser, 'EMP-NE-2026-00002', 'Sahel SA');

    $this->offer = JobOffer::create([
        'reference' => 'OE-2026-00001',
        'employer_id' => $this->owner->id,
        'intitule' => 'Macon',
        'description' => 'Description de poste.',
        'sector_id' => $sector->id,
        'region_id' => $region,
        'statut' => 'publiee',
        'date_publication' => now(),
    ]);
});

it('lets the employer edit their own offer', function () {
    $this->actingAs($this->ownerUser)
        ->patchJson('/api/v1/offers/OE-2026-00001', ['intitule' => 'Macon qualifie'])
        ->assertOk();

    expect($this->offer->fresh()->intitule)->toBe('Macon qualifie');
});

it('refuses an employer editing an offer that is not theirs', function () {
    $this->actingAs($this->otherUser)
        ->patchJson('/api/v1/offers/OE-2026-00001', ['intitule' => 'Detourne'])
        ->assertForbidden();

    expect($this->offer->fresh()->intitule)->toBe('Macon');
});

it('refuses a job seeker editing an offer', function () {
    $this->actingAs($this->seekerUser)
        ->patchJson('/api/v1/offers/OE-2026-00001', ['intitule' => 'Detourne'])
        ->assertForbidden();
});

it('lets the employer withdraw their own offer', function () {
    $this->actingAs($this->ownerUser)
        ->patchJson('/api/v1/offers/OE-2026-00001/status', ['statut' => 'archivee'])
        ->assertOk();

    expect($this->offer->fresh()->statut)->toBe('archivee');
});

it('does not let the employer publish their own offer', function () {
    $this->actingAs($this->ownerUser)
        ->patchJson('/api/v1/offers/OE-2026-00001/status', ['statut' => 'publiee'])
        ->assertForbidden();
});

it('does not let the employer reject an offer', function () {
    $this->actingAs($this->ownerUser)
        ->patchJson('/api/v1/offers/OE-2026-00001/status',
            ['statut' => 'rejetee', 'motif' => 'Peu importe.'])
        ->assertForbidden();
});

it('lets staff publish an offer', function () {
    $this->actingAs($this->staff)
        ->patchJson('/api/v1/offers/OE-2026-00001/status', ['statut' => 'publiee'])
        ->assertOk();
});

it('refuses a job seeker changing an offer status', function () {
    $this->actingAs($this->seekerUser)
        ->patchJson('/api/v1/offers/OE-2026-00001/status', ['statut' => 'archivee'])
        ->assertForbidden();
});

it('lets the employer suspend and close their own offer', function () {
    $this->actingAs($this->ownerUser)
        ->patchJson('/api/v1/offers/OE-2026-00001/status', ['statut' => 'suspendue'])
        ->assertOk();
    expect($this->offer->fresh()->statut)->toBe('suspendue');

    $this->actingAs($this->ownerUser)
        ->patchJson('/api/v1/offers/OE-2026-00001/status', ['statut' => 'cloturee'])
        ->assertOk();
    expect($this->offer->fresh()->statut)->toBe('cloturee');
});

it('does not let the employer republish a suspended offer', function () {
    // §9.1 gives "publiée" to the conseiller. The employer sends it
    // back for review instead.
    $this->offer->update(['statut' => 'suspendue']);

    $this->actingAs($this->ownerUser)
        ->patchJson('/api/v1/offers/OE-2026-00001/status', ['statut' => 'publiee'])
        ->assertForbidden();

    $this->actingAs($this->ownerUser)
        ->patchJson('/api/v1/offers/OE-2026-00001/status', ['statut' => 'en_attente'])
        ->assertOk();

    expect($this->offer->fresh()->statut)->toBe('en_attente');
});
