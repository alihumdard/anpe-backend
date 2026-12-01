<?php

use App\Services\DocumentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(Database\Seeders\ReferenceDataSeeder::class);
    Storage::fake('local');
});

it('generates each of the four templates as a PDF', function (string $type, array $data) {
    $result = app(DocumentService::class)->generate($type, $data);

    expect($result['reference'])->toStartWith('ANPE/');
    Storage::disk('local')->assertExists($result['chemin']);

    $pdf = Storage::disk('local')->get($result['chemin']);
    expect(substr($pdf, 0, 4))->toBe('%PDF');
    // The verification QR must actually be embedded, not silently dropped.
    expect($pdf)->toContain('/Subtype /Image');
})->with([
    ['accuse_reception', [
        'dossier' => 'VISA-2026-0042', 'employeur' => 'SOMAIR', 'travailleur' => 'R. Kumar',
        'nationalite' => 'Indienne', 'poste' => 'Ingenieur', 'date_depot' => '24/11/2026',
        'date_reponse' => '09/12/2026',
    ]],
    ['autorisation_visa', [
        'dossier' => 'VISA-2026-0042', 'travailleur' => 'R. Kumar', 'nationalite' => 'Indienne',
        'passeport' => 'M4821997', 'employeur' => 'SOMAIR', 'poste' => 'Ingenieur',
        'type_contrat' => 'CDD', 'duree_mois' => 24, 'valable_du' => '01/01/2027',
        'valable_au' => '31/12/2028',
    ]],
    ['notification_rejet', [
        'dossier' => 'VISA-2026-0051', 'employeur' => 'Niger BTP', 'travailleur' => 'J. Doe',
        'poste' => 'Chef de chantier', 'etape' => 'Instruction', 'date_decision' => '28/11/2026',
        'motif' => 'Profil disponible localement.',
    ]],
    ['carte_anpe', [
        'numero' => 'ANPE-NE-2026-000318', 'titulaire' => 'Aminata Ibrahim',
        'date_naissance' => '14/03/1998', 'region' => 'Niamey', 'qualification' => 'Licence',
        'date_emission' => '29/11/2026', 'date_expiration' => '29/11/2027',
    ]],
]);

it('confirms a genuine document and rejects a forged code', function () {
    $service = app(DocumentService::class);

    $result = $service->generate('carte_anpe', [
        'numero' => 'ANPE-NE-2026-000001', 'titulaire' => 'Aminata Ibrahim',
        'date_naissance' => '14/03/1998', 'region' => 'Niamey', 'qualification' => 'Licence',
        'date_emission' => '29/11/2026', 'date_expiration' => '29/11/2027',
    ]);

    $this->getJson('/api/v1/verification/' . $result['qr_token'])
        ->assertOk()
        ->assertJsonPath('data.valide', true)
        ->assertJsonPath('data.reference', $result['reference']);

    $this->getJson('/api/v1/verification/pasunvraicode')
        ->assertNotFound()
        ->assertJsonPath('data.valide', false);
});

it('discloses no personal data on the public verification page', function () {
    $service = app(DocumentService::class);

    $result = $service->generate('carte_anpe', [
        'numero' => 'ANPE-NE-2026-000002', 'titulaire' => 'Aminata Ibrahim',
        'date_naissance' => '14/03/1998', 'region' => 'Niamey', 'qualification' => 'Licence',
        'date_emission' => '29/11/2026', 'date_expiration' => '29/11/2027',
    ]);

    $body = $this->getJson('/api/v1/verification/' . $result['qr_token'])->content();

    // Scanning a printed document must reveal nothing about its holder.
    expect($body)->not->toContain('Aminata')
        ->and($body)->not->toContain('Ibrahim')
        ->and($body)->not->toContain('14/03/1998');
});

it('keeps the verification token short enough to scan', function () {
    $token = app(DocumentService::class)->mintToken('carte_anpe', 1);

    // An encrypted payload ran to ~340 characters and produced a QR too
    // dense to read from paper.
    expect(strlen($token))->toBeLessThanOrEqual(64);
});
