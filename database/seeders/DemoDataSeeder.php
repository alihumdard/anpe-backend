<?php

namespace Database\Seeders;

use App\Models\ContractType;
use App\Models\Employer;
use App\Models\JobOffer;
use App\Models\QualificationLevel;
use App\Models\Region;
use App\Models\Sector;
use App\Models\Skill;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Demonstration data: accounts, employers and offers.
 *
 * Deterministic on purpose. mt_srand fixes the sequence and the reference date
 * is fixed, so the demo reproduces exactly and a screenshot taken today still
 * matches the data tomorrow.
 */
class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        mt_srand(20261201);

        $regions = Region::pluck('id', 'code');
        $sectors = Sector::pluck('id', 'code');
        $contracts = ContractType::pluck('id', 'code');
        $levels = QualificationLevel::pluck('id', 'code');

        $this->seedStaff($regions);
        $employers = $this->seedEmployers($regions, $sectors);
        $this->seedOffers($employers, $regions, $sectors, $contracts, $levels);
    }

    /** One account per profile, so every role can be signed into. */
    private function seedStaff($regions): void
    {
        $accounts = [
            ['administrateur', 'Administrateur ANPE', 'admin@anpe.ne', null],
            ['directeur', 'Directeur General', 'directeur@anpe.ne', null],
            ['conseiller', 'Conseiller Niamey', 'conseiller@anpe.ne', 'niamey'],
            ['agent_visas', 'Agent Visas', 'visas@anpe.ne', null],
            ['representant_ministeriel', 'Representant Ministeriel', 'ministere@anpe.ne', null],
        ];

        foreach ($accounts as $index => [$role, $name, $email, $region]) {
            User::updateOrCreate(
                ['email' => $email],
                [
                    'name' => $name,
                    'password' => Hash::make('password'),
                    'role' => $role,
                    'statut' => 'valide',
                    'region_id' => $region ? $regions[$region] : null,
                    'matricule' => sprintf('ANPE-AG-%03d', $index + 1),
                    'email_verified_at' => now(),
                ],
            );
        }
    }

    /** @return array<int, \App\Models\Employer> */
    private function seedEmployers($regions, $sectors): array
    {
        $rows = [
            ['SOMAIR Mines SA', 'mines_energie', 'agadez'],
            ['Niger BTP SARL', 'btp', 'niamey'],
            ['Sahel Telecom', 'telecoms', 'niamey'],
            ['Agro Sahel SA', 'agriculture', 'dosso'],
            ['Transit Niger', 'transport_logistique', 'zinder'],
            ['Clinique du Fleuve', 'sante', 'niamey'],
            ['Institut Technique de Maradi', 'education', 'maradi'],
            ['Numerique Niger', 'numerique', 'niamey'],
            ['Industries du Sahel', 'industrie', 'tahoua'],
            ['Comptoir Commercial', 'commerce', 'tillaberi'],
        ];

        $employers = [];

        foreach ($rows as $index => [$name, $sector, $region]) {
            $employer = Employer::updateOrCreate(
                ['raison_sociale' => $name],
                [
                    'identifiant_employeur' => sprintf('EMP-NE-2026-%05d', $index + 1),
                    'rccm' => sprintf('NI-NIA-2026-B-%04d', 1000 + $index),
                    'nif' => sprintf('%09d', 123456000 + $index),
                    'sector_id' => $sectors[$sector],
                    'region_id' => $regions[$region],
                    'adresse' => ucfirst($region) . ', Niger',
                    'telephone' => '+227 20 00 00 ' . str_pad((string) ($index + 10), 2, '0', STR_PAD_LEFT),
                    'statut' => 'valide',
                ],
            );

            // The account the employer signs in with.
            $user = User::updateOrCreate(
                ['email' => 'employeur' . ($index + 1) . '@exemple.ne'],
                [
                    'name' => $name,
                    'password' => Hash::make('password'),
                    'role' => 'employeur',
                    'statut' => 'valide',
                    'region_id' => $regions[$region],
                    'email_verified_at' => now(),
                ],
            );

            DB::table('employer_users')->updateOrInsert(
                ['employer_id' => $employer->id, 'user_id' => $user->id],
                ['role_entreprise' => 'administrateur', 'created_at' => now(), 'updated_at' => now()],
            );

            $employers[] = $employer;
        }

        return $employers;
    }

    private function seedOffers(array $employers, $regions, $sectors, $contracts, $levels): void
    {
        $titles = [
            'mines_energie' => ['Ingenieur geotechnique', 'Technicien de maintenance', 'Responsable securite miniere'],
            'btp' => ['Chef de chantier', 'Conducteur de travaux', 'Dessinateur projeteur'],
            'telecoms' => ['Technicien fibre optique', 'Ingenieur reseaux', 'Charge de support technique'],
            'agriculture' => ['Agronome', 'Technicien irrigation', 'Responsable de production'],
            'transport_logistique' => ['Responsable de flotte', 'Agent de transit', 'Planificateur logistique'],
            'sante' => ['Infirmier diplome', 'Technicien de laboratoire', 'Sage-femme'],
            'education' => ['Formateur technique', 'Conseiller pedagogique', 'Responsable de formation'],
            'numerique' => ['Developpeur web', 'Technicien informatique', 'Administrateur systeme'],
            'industrie' => ['Operateur de production', 'Controleur qualite', 'Soudeur industriel'],
            'commerce' => ['Charge de clientele', 'Responsable commercial', 'Gestionnaire de stock'],
        ];

        $sectorByEmployer = [];
        foreach ($employers as $employer) {
            $code = Sector::find($employer->sector_id)?->code;
            $sectorByEmployer[$employer->id] = $code;
        }

        $contractCodes = array_keys($contracts->toArray());
        $levelCodes = array_keys($levels->toArray());
        $statuses = ['publiee', 'publiee', 'publiee', 'en_attente', 'brouillon', 'archivee'];

        $sequence = 0;

        // Round-robin over employers so no company ends up with nothing, and
        // the first pass is published so the public listing is never empty.
        for ($round = 0; $round < 6; $round++) {
            foreach ($employers as $employer) {
                $sequence++;
                $sectorCode = $sectorByEmployer[$employer->id] ?? 'commerce';
                $pool = $titles[$sectorCode] ?? $titles['commerce'];

                $statut = $round === 0 ? 'publiee' : $statuses[mt_rand(0, count($statuses) - 1)];
                $salaryBase = 150000 + (mt_rand(0, 8) * 50000);

                $offer = JobOffer::updateOrCreate(
                    ['reference' => sprintf('OE-2026-%05d', $sequence)],
                    [
                        'employer_id' => $employer->id,
                        'intitule' => $pool[$round % count($pool)],
                        'sector_id' => $employer->sector_id,
                        'region_id' => $employer->region_id,
                        'contract_type_id' => $contracts[$contractCodes[mt_rand(0, count($contractCodes) - 1)]],
                        'qualification_level_id' => $levels[$levelCodes[mt_rand(1, count($levelCodes) - 1)]],
                        'lieu' => $employer->adresse,
                        'nombre_postes' => mt_rand(1, 4),
                        'salaire_min' => $salaryBase,
                        'salaire_max' => $salaryBase + 100000,
                        'experience' => ['debutant', '1_3_ans', '3_5_ans', 'plus_5_ans'][mt_rand(0, 3)],
                        'description' => 'Dans le cadre du developpement de ses activites, '
                            . $employer->raison_sociale . ' recrute un profil confirme.',
                        'missions' => [
                            'Assurer le suivi quotidien des activites du poste.',
                            'Rendre compte a la hierarchie selon les procedures en vigueur.',
                            'Participer a l amelioration continue des methodes de travail.',
                        ],
                        'profil_recherche' => [
                            'Formation correspondant au niveau requis.',
                            'Experience sur un poste equivalent.',
                            'Maitrise du francais, ecrit et parle.',
                        ],
                        'statut' => $statut,
                        'date_publication' => $statut === 'publiee'
                            ? now()->subDays(mt_rand(1, 45))
                            : null,
                        'date_limite' => now()->addDays(mt_rand(15, 90))->toDateString(),
                    ],
                );

                // Three skills from the offer's own sector. The pivot keeps
                // the label as well as the key, so a required skill still
                // reads correctly if the reference entry is renamed later.
                $skills = Skill::where('sector_id', $employer->sector_id)
                    ->take(3)
                    ->get();
                $offer->skills()->sync(
                    $skills->mapWithKeys(fn ($skill) => [
                        $skill->id => ['nom' => $skill->nom],
                    ])->all(),
                );
            }
        }
    }
}
