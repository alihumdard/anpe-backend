<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(Database\Seeders\ReferenceDataSeeder::class);
});

it('keeps the matching weights at a total of 100', function () {
    $response = $this->getJson('/api/v1/admin/matching')->assertOk();

    // The specification requires exactly 100; the interface refuses to save
    // anything else, and this is the guard behind it.
    expect($response->json('data.total'))->toBe(100);
});

it('describes the visa circuit as seven steps over fifteen days', function () {
    $response = $this->getJson('/api/v1/admin/visa-workflow')->assertOk();

    $steps = $response->json('data.etapes');
    expect($steps)->toHaveCount(7);
    expect(array_sum(array_column($steps, 'delai_jours')))->toBe(15);
    expect($response->json('data.documents_requis'))->toHaveCount(5);
});

it('reserves agent account management to the administrator', function () {
    $data = $this->getJson('/api/v1/admin/roles')->assertOk()->json('data');

    // The screen reads the roles and one row per permission: the nine
    // features of the architecture document's §5.3 table.
    expect($data['roles'])->toHaveCount(7);
    expect($data['features'])->toHaveCount(9);

    $feature = collect($data['features'])
        ->firstWhere('feature', 'gerer_comptes_agents');

    expect($feature['roles']['administrateur'])->toBeTrue();
    foreach (['directeur', 'conseiller', 'agent_visas', 'demandeur', 'employeur'] as $role) {
        expect($feature['roles'][$role])->toBeFalse();
    }
});

it('serves the eight regions of Niger', function () {
    expect($this->getJson('/api/v1/reference/regions')->assertOk()->json('data'))
        ->toHaveCount(8);
});
