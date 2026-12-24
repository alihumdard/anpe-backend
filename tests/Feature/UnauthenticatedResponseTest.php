<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Section 8.1 asks for clear error codes. A signed-out call to a protected
 * endpoint used to answer 500: Laravel builds a redirect to a "login" route
 * before rendering, and this API-only application defines none, so the
 * redirect itself threw. A client cannot tell "sign in again" from "the
 * server is broken" when both arrive as a 500.
 */
it('answers 401, not 500, when a protected endpoint is called signed out', function (string $path) {
    $this->getJson($path)
        ->assertStatus(401)
        ->assertJson(['message' => 'Authentification requise.']);
})->with([
    '/api/v1/offers',
    '/api/v1/visas',
    '/api/v1/supervision/summary',
    '/api/v1/stats/dashboard',
]);

it('leaves the public endpoints reachable', function (string $path) {
    $this->seed(Database\Seeders\ReferenceDataSeeder::class);

    $this->getJson($path)->assertOk();
})->with([
    '/api/v1/reference/regions',
    '/api/v1/offers/public',
    '/api/v1/offers/facets',
]);
