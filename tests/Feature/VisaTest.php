<?php

use App\Models\Employer;
use App\Models\Region;
use App\Models\Sector;
use App\Models\User;
use App\Models\VisaApplication;
use App\Models\VisaWorkflowStep;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(Database\Seeders\ReferenceDataSeeder::class);

    $this->employer = Employer::create([
        'identifiant_employeur' => 'EMP-NE-2026-00001',
        'raison_sociale' => 'SOMAIR Mines SA',
        'sector_id' => Sector::where('code', 'mines_energie')->value('id'),
        'region_id' => Region::where('code', 'agadez')->value('id'),
        'statut' => 'valide',
    ]);

    $this->agent = User::create([
        'name' => 'Agent Visas',
        'email' => 'visas@anpe.ne',
        'password' => 'motdepasse1',
        'role' => 'agent_visas',
        'statut' => 'valide',
    ]);
});

function makeVisa(): VisaApplication
{
    return VisaApplication::create([
        'reference' => 'VT-2026-00001',
        'employer_id' => test()->employer->id,
        'travailleur_nom' => 'Kumar',
        'travailleur_prenom' => 'Rajesh',
        'nationalite' => 'Indienne',
        'date_naissance' => '1988-03-14',
        'passeport' => 'M4821997',
        'poste' => 'Ingenieur geotechnique',
        'type_contrat' => 'cdd',
        'duree_mois' => 24,
        'statut' => 'en_cours',
        // The agent's own step. Starting at the first one put the file on
        // the employer's step, which the agent may not act on: only the
        // role a step belongs to can decide it.
        'etape_courante_id' => VisaWorkflowStep::where('acteur', 'agent_visas')
            ->orderBy('ordre')
            ->value('id'),
        'date_depot' => now(),
    ]);
}

it('lists the whole circuit, not only the steps already taken', function () {
    makeVisa();

    $response = $this->actingAs($this->agent, 'sanctum')
        ->getJson('/api/v1/visas/VT-2026-00001')
        ->assertOk();

    // The screen draws the whole path and marks where the file stands.
    expect($response->json('data.etapes'))->toHaveCount(7);
    expect(array_sum(array_column($response->json('data.etapes'), 'sla_jours')))->toBe(15);
});

it('requires a reason to refuse or to ask for more', function () {
    makeVisa();

    $this->actingAs($this->agent, 'sanctum')
        ->patchJson('/api/v1/visas/VT-2026-00001/actions', ['action' => 'rejeter'])
        ->assertStatus(422);

    $this->actingAs($this->agent, 'sanctum')
        ->patchJson('/api/v1/visas/VT-2026-00001/actions', [
            'action' => 'demander_complement',
        ])
        ->assertStatus(422);
});

it('advances to the next step of the configured circuit', function () {
    makeVisa();

    $response = $this->actingAs($this->agent, 'sanctum')
        ->patchJson('/api/v1/visas/VT-2026-00001/actions', ['action' => 'valider'])
        ->assertOk();

    $agentStep = VisaWorkflowStep::where('acteur', 'agent_visas')
        ->orderBy('ordre')
        ->first();
    $next = VisaWorkflowStep::where('ordre', '>', $agentStep->ordre)
        ->orderBy('ordre')
        ->first();
    expect($response->json('data.etape_courante'))->toBe($next->code);
    expect($response->json('data.statut'))->toBe('en_cours');
});

it('records every action in the audit log', function () {
    makeVisa();

    $this->actingAs($this->agent, 'sanctum')
        ->patchJson('/api/v1/visas/VT-2026-00001/actions', [
            'action' => 'rejeter',
            'commentaire' => 'Piece manquante.',
        ])
        ->assertOk();

    // A refusal is a sensitive decision, so it is logged as one.
    $this->assertDatabaseHas('audit_logs', [
        'module' => 'visas',
        'entite' => 'VT-2026-00001',
        'criticite' => 'elevee',
    ]);
});

it('requires authentication', function () {
    $this->getJson('/api/v1/visas')->assertUnauthorized();
    $this->postJson('/api/v1/visas', [])->assertUnauthorized();
});
