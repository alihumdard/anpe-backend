<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Reference data required by Milestone 1: the eight regions of Niger, business
 * sectors, qualification levels, contract types and skills, plus the
 * configurable matching weights, visa circuit and permission matrix.
 *
 * Values mirror the frontend's config/ so the two cannot disagree.
 */
class ReferenceDataSeeder extends Seeder
{
    public function run(): void
    {
        $now = now();

        $regions = [
            ['code' => 'agadez', 'nom' => 'Agadez'],
            ['code' => 'diffa', 'nom' => 'Diffa'],
            ['code' => 'dosso', 'nom' => 'Dosso'],
            ['code' => 'maradi', 'nom' => 'Maradi'],
            ['code' => 'niamey', 'nom' => 'Niamey'],
            ['code' => 'tahoua', 'nom' => 'Tahoua'],
            ['code' => 'tillaberi', 'nom' => 'Tillabéri'],
            ['code' => 'zinder', 'nom' => 'Zinder'],
        ];
        foreach ($regions as $region) {
            DB::table('regions')->updateOrInsert(
                ['code' => $region['code']],
                $region + ['created_at' => $now, 'updated_at' => $now],
            );
        }

        // One regional office per region, plus the head office in Niamey.
        $regionIds = DB::table('regions')->pluck('id', 'code');
        foreach ($regions as $region) {
            DB::table('offices')->updateOrInsert(
                ['region_id' => $regionIds[$region['code']], 'nom' => "Direction régionale de {$region['nom']}"],
                ['created_at' => $now, 'updated_at' => $now],
            );
        }
        DB::table('offices')->updateOrInsert(
            ['region_id' => $regionIds['niamey'], 'nom' => 'Administration centrale'],
            ['created_at' => $now, 'updated_at' => $now],
        );

        $sectors = [
            ['code' => 'mines_energie', 'nom' => 'Mines & Énergie'],
            ['code' => 'btp', 'nom' => 'BTP & Travaux publics'],
            ['code' => 'telecoms', 'nom' => 'Télécommunications'],
            ['code' => 'agriculture', 'nom' => 'Agriculture & Agroalimentaire'],
            ['code' => 'transport_logistique', 'nom' => 'Transport & Logistique'],
            ['code' => 'sante', 'nom' => 'Santé'],
            ['code' => 'education', 'nom' => 'Éducation'],
            ['code' => 'administration', 'nom' => 'Administration'],
            ['code' => 'numerique', 'nom' => 'Numérique (TIC)'],
            ['code' => 'industrie', 'nom' => 'Industrie'],
            ['code' => 'commerce', 'nom' => 'Commerce'],
            ['code' => 'securite', 'nom' => 'Sécurité'],
        ];
        foreach ($sectors as $sector) {
            DB::table('sectors')->updateOrInsert(
                ['code' => $sector['code']],
                $sector + ['created_at' => $now, 'updated_at' => $now],
            );
        }

        // Ranked, because matching compares a candidate's level against the
        // level an offer requires.
        $levels = [
            ['code' => 'sans_diplome', 'nom' => 'Sans diplôme', 'rang' => 1],
            ['code' => 'cap_bep', 'nom' => 'CAP / BEP', 'rang' => 2],
            ['code' => 'bac', 'nom' => 'Baccalauréat', 'rang' => 3],
            ['code' => 'bts_dut', 'nom' => 'BTS / DUT', 'rang' => 4],
            ['code' => 'licence', 'nom' => 'Licence', 'rang' => 5],
            ['code' => 'master', 'nom' => 'Master', 'rang' => 6],
            ['code' => 'doctorat', 'nom' => 'Doctorat', 'rang' => 7],
        ];
        foreach ($levels as $level) {
            DB::table('qualification_levels')->updateOrInsert(
                ['code' => $level['code']],
                $level + ['created_at' => $now, 'updated_at' => $now],
            );
        }

        $contracts = [
            ['code' => 'cdi', 'nom' => 'CDI'],
            ['code' => 'cdd', 'nom' => 'CDD'],
            ['code' => 'stage', 'nom' => 'Stage'],
            ['code' => 'interim', 'nom' => 'Intérim'],
            ['code' => 'consultance', 'nom' => 'Consultance'],
        ];
        foreach ($contracts as $contract) {
            DB::table('contract_types')->updateOrInsert(
                ['code' => $contract['code']],
                $contract + ['created_at' => $now, 'updated_at' => $now],
            );
        }

        $sectorIds = DB::table('sectors')->pluck('id', 'code');
        $skills = [
            'mines_energie' => ['Sécurité minière', 'Maintenance', 'Géotechnique', 'Topographie'],
            'btp' => ['Lecture de plans', 'AutoCAD', 'Gestion de chantier', 'Génie civil'],
            'telecoms' => ['Réseaux', 'Fibre optique', 'Support technique'],
            'agriculture' => ['Agronomie', 'Irrigation', 'Gestion de cultures'],
            'transport_logistique' => ['Gestion de flotte', 'Planification', 'Permis poids lourd'],
            'sante' => ['Soins infirmiers', 'Urgences', 'Hygiène hospitalière'],
            'education' => ['Pédagogie', 'Animation de formation', 'Évaluation'],
            'administration' => ['Bureautique', 'Excel', 'Rédaction administrative', 'Comptabilité'],
            'numerique' => ['Maintenance informatique', 'Windows', 'Développement web'],
            'industrie' => ['Production', 'Contrôle qualité', 'Soudure'],
            'commerce' => ['Relation client', 'Négociation', 'Gestion de stock'],
            'securite' => ['Surveillance', 'Gestion des accès', 'Premiers secours'],
        ];
        foreach ($skills as $sectorCode => $names) {
            foreach ($names as $name) {
                DB::table('skills')->updateOrInsert(
                    ['nom' => $name],
                    [
                        'sector_id' => $sectorIds[$sectorCode] ?? null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                );
            }
        }

        // Architecture §9.3 — the total must equal 100.
        $weights = [
            'competences' => 40,
            'experience' => 20,
            'localisation' => 15,
            'diplome' => 15,
            'disponibilite' => 10,
        ];
        foreach ($weights as $critere => $poids) {
            DB::table('matching_weights')->updateOrInsert(
                ['critere' => $critere],
                ['poids' => $poids, 'created_at' => $now, 'updated_at' => $now],
            );
        }

        // Architecture §9.5 — the seven-step work-visa circuit.
        $steps = [
            ['ordre' => 1, 'code' => 'depot', 'libelle' => 'Dépôt de la demande', 'acteur' => 'employeur', 'delai_jours' => null, 'automatique' => false],
            ['ordre' => 2, 'code' => 'controle_pieces', 'libelle' => 'Contrôle des pièces', 'acteur' => 'plateforme', 'delai_jours' => null, 'automatique' => true],
            ['ordre' => 3, 'code' => 'instruction_anpe', 'libelle' => 'Instruction ANPE', 'acteur' => 'agent_visas', 'delai_jours' => 3, 'automatique' => false],
            ['ordre' => 4, 'code' => 'avis_travail', 'libelle' => 'Avis Ministère du Travail', 'acteur' => 'representant_ministeriel', 'delai_jours' => 5, 'automatique' => false],
            ['ordre' => 5, 'code' => 'avis_interieur', 'libelle' => "Avis Ministère de l'Intérieur", 'acteur' => 'representant_ministeriel', 'delai_jours' => 5, 'automatique' => false],
            ['ordre' => 6, 'code' => 'decision_finale', 'libelle' => 'Décision finale', 'acteur' => 'directeur', 'delai_jours' => 2, 'automatique' => false],
            ['ordre' => 7, 'code' => 'delivrance', 'libelle' => 'Délivrance du visa', 'acteur' => 'plateforme', 'delai_jours' => null, 'automatique' => true],
        ];
        foreach ($steps as $step) {
            DB::table('visa_workflow_steps')->updateOrInsert(
                ['code' => $step['code']],
                $step + ['obligatoire' => true, 'created_at' => $now, 'updated_at' => $now],
            );
        }

        $visaDocuments = [
            ['code' => 'passeport', 'libelle' => 'Passeport'],
            ['code' => 'diplome', 'libelle' => 'Diplôme'],
            ['code' => 'contrat_travail', 'libelle' => 'Contrat de travail'],
            ['code' => 'casier_judiciaire', 'libelle' => 'Casier judiciaire'],
            ['code' => 'justificatif_entreprise', 'libelle' => "Justificatif de l'entreprise"],
        ];
        foreach ($visaDocuments as $document) {
            DB::table('visa_required_documents')->updateOrInsert(
                ['code' => $document['code']],
                $document + ['obligatoire' => true, 'created_at' => $now, 'updated_at' => $now],
            );
        }

        // Architecture §5.3 — the permission matrix for the seven profiles.
        $matrix = [
            'gerer_comptes_agents' => ['administrateur'],
            'valider_comptes' => ['administrateur', 'directeur', 'conseiller'],
            'valider_offres' => ['administrateur', 'directeur', 'conseiller'],
            'rechercher_candidats' => ['administrateur', 'directeur', 'conseiller', 'employeur'],
            'emettre_carte' => ['administrateur', 'directeur', 'conseiller', 'demandeur'],
            'traiter_visas' => ['administrateur', 'directeur', 'agent_visas', 'representant_ministeriel'],
            'superviser_agents' => ['administrateur', 'directeur'],
            'voir_statistiques' => ['administrateur', 'directeur', 'conseiller', 'agent_visas'],
            // §5.3 "Parametres et circuits": the reference lists, the visa
            // circuit and the matching weights, which the administrator alone
            // may change.
            'parametres_circuits' => ['administrateur'],
        ];
        $roles = [
            'administrateur', 'directeur', 'conseiller', 'agent_visas',
            'representant_ministeriel', 'demandeur', 'employeur',
        ];
        foreach ($matrix as $permission => $allowed) {
            foreach ($roles as $role) {
                DB::table('role_permissions')->updateOrInsert(
                    ['role' => $role, 'permission' => $permission],
                    [
                        'autorise' => in_array($role, $allowed, true),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                );
            }
        }
    }
}
