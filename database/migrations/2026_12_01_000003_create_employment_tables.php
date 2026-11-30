<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Employment module — architecture document §7.1.
 *
 * Public identifiers (ANPE-NE-2026-000123, OE-2026-00315) are separate from
 * the internal keys, per §7.2, so they can be shown and quoted without
 * exposing database ids.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_seekers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('identifiant_anpe', 32)->unique();
            $table->string('nin', 32)->nullable()->unique();
            $table->date('date_naissance')->nullable();
            $table->string('sexe', 16)->nullable();
            $table->foreignId('region_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sector_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('qualification_level_id')->nullable()->constrained()->nullOnDelete();
            $table->string('metier')->nullable();
            $table->string('experience', 32)->nullable();
            $table->text('profil_resume')->nullable();
            $table->string('disponibilite', 64)->nullable();
            $table->unsignedTinyInteger('completude')->default(0);
            $table->timestamps();
            $table->softDeletes();

            $table->index('region_id');
        });

        Schema::create('cv_experiences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_seeker_id')->constrained()->cascadeOnDelete();
            $table->string('poste');
            $table->string('entreprise');
            $table->date('date_debut');
            $table->date('date_fin')->nullable();
            $table->text('description')->nullable();
            $table->timestamps();
        });

        Schema::create('cv_educations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_seeker_id')->constrained()->cascadeOnDelete();
            $table->string('diplome');
            $table->string('etablissement');
            $table->unsignedSmallInteger('annee_debut');
            $table->unsignedSmallInteger('annee_fin')->nullable();
            $table->timestamps();
        });

        Schema::create('cv_skills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_seeker_id')->constrained()->cascadeOnDelete();
            $table->foreignId('skill_id')->nullable()->constrained()->nullOnDelete();
            $table->string('nom');
            $table->string('niveau', 32)->default('intermediaire');
            $table->timestamps();
        });

        Schema::create('cv_languages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_seeker_id')->constrained()->cascadeOnDelete();
            $table->string('nom');
            $table->string('niveau', 32)->default('courant');
            $table->timestamps();
        });

        // Large files live in private storage; only the path is stored here,
        // and it is served after a permission check (§7.2).
        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_seeker_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('type', 64);
            $table->string('fichier');
            $table->string('chemin');
            $table->unsignedInteger('taille_ko')->default(0);
            $table->string('statut', 32)->default('en_attente');
            $table->text('motif')->nullable();
            $table->timestamps();
        });

        Schema::create('employers', function (Blueprint $table) {
            $table->id();
            $table->string('identifiant_employeur', 32)->unique();
            $table->string('raison_sociale');
            $table->string('rccm', 64)->nullable();
            $table->string('nif', 64)->nullable();
            $table->foreignId('sector_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('region_id')->nullable()->constrained()->nullOnDelete();
            $table->string('adresse')->nullable();
            $table->string('telephone', 32)->nullable();
            $table->string('site_web')->nullable();
            $table->string('statut', 32)->default('en_attente');
            $table->timestamps();
            $table->softDeletes();
        });

        // A company can have several user accounts (S13).
        Schema::create('employer_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role_entreprise', 32)->default('recruteur');
            $table->timestamps();

            $table->unique(['employer_id', 'user_id']);
        });

        Schema::create('job_offers', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->foreignId('employer_id')->constrained()->cascadeOnDelete();
            $table->string('intitule');
            $table->foreignId('sector_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('region_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('contract_type_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('qualification_level_id')->nullable()->constrained()->nullOnDelete();
            $table->string('lieu')->nullable();
            $table->unsignedSmallInteger('nombre_postes')->default(1);
            $table->unsignedInteger('salaire_min')->nullable();
            $table->unsignedInteger('salaire_max')->nullable();
            $table->string('experience', 32)->nullable();
            $table->text('description')->nullable();
            $table->json('missions')->nullable();
            $table->json('profil_recherche')->nullable();
            $table->string('statut', 32)->default('brouillon');
            $table->timestamp('date_publication')->nullable();
            $table->date('date_limite')->nullable();
            $table->foreignId('valide_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['statut', 'region_id']);
        });

        Schema::create('job_offer_skills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_offer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('skill_id')->nullable()->constrained()->nullOnDelete();
            $table->string('nom');
            $table->timestamps();
        });

        Schema::create('applications', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->foreignId('job_offer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_seeker_id')->constrained()->cascadeOnDelete();
            $table->string('statut', 32)->default('recue');
            $table->unsignedTinyInteger('score')->nullable();
            $table->json('score_detail')->nullable();
            $table->timestamp('date_candidature');
            $table->timestamp('entretien_at')->nullable();
            $table->string('entretien_lieu')->nullable();
            $table->string('entretien_type', 32)->nullable();
            $table->timestamps();

            // A job seeker applies to an offer once.
            $table->unique(['job_offer_id', 'job_seeker_id']);
            $table->index('statut');
        });

        // Every status change is recorded with its date and author (§9.2).
        Schema::create('application_status_history', function (Blueprint $table) {
            $table->id();
            $table->foreignId('application_id')->constrained()->cascadeOnDelete();
            $table->string('statut', 32);
            $table->foreignId('auteur_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('commentaire')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_status_history');
        Schema::dropIfExists('applications');
        Schema::dropIfExists('job_offer_skills');
        Schema::dropIfExists('job_offers');
        Schema::dropIfExists('employer_users');
        Schema::dropIfExists('employers');
        Schema::dropIfExists('documents');
        Schema::dropIfExists('cv_languages');
        Schema::dropIfExists('cv_skills');
        Schema::dropIfExists('cv_educations');
        Schema::dropIfExists('cv_experiences');
        Schema::dropIfExists('job_seekers');
    }
};
