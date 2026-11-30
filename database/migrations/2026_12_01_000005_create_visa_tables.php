<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work visa module — architecture document §9.5.
 *
 * Version 1 covers work visas only; there is no study-visa type. The circuit
 * is configurable, so its steps live in a table rather than in code.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The configurable circuit itself: steps, actors and target times.
        Schema::create('visa_workflow_steps', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('ordre');
            $table->string('code', 64)->unique();
            $table->string('libelle');
            $table->string('acteur', 48);
            $table->unsignedSmallInteger('delai_jours')->nullable();
            $table->boolean('automatique')->default(false);
            $table->boolean('obligatoire')->default(true);
            $table->timestamps();
        });

        Schema::create('visa_required_documents', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('libelle');
            $table->boolean('obligatoire')->default(true);
            $table->timestamps();
        });

        Schema::create('visa_applications', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->foreignId('employer_id')->constrained()->cascadeOnDelete();

            // The foreign worker is not a platform user, so their details are
            // held on the file itself.
            $table->string('travailleur_nom');
            $table->string('travailleur_prenom');
            $table->string('nationalite', 64);
            $table->date('date_naissance');
            $table->string('passeport', 64);

            $table->string('poste');
            $table->string('type_contrat', 32);
            $table->unsignedSmallInteger('duree_mois');
            $table->string('statut', 32)->default('en_cours');
            $table->foreignId('etape_courante_id')->nullable()->constrained('visa_workflow_steps')->nullOnDelete();
            $table->timestamp('date_depot');
            $table->date('date_reponse_attendue')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['statut', 'etape_courante_id']);
        });

        Schema::create('visa_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('visa_application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('visa_required_document_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 64);
            $table->string('fichier')->nullable();
            $table->string('chemin')->nullable();
            $table->string('statut', 32)->default('a_fournir');
            $table->timestamps();
        });

        // Every action is time-stamped and cannot be modified (§9.5).
        Schema::create('visa_step_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('visa_application_id')->constrained()->cascadeOnDelete();
            $table->foreignId('visa_workflow_step_id')->constrained()->cascadeOnDelete();
            $table->string('etat', 32)->default('a_venir');
            $table->string('action', 64)->nullable();
            $table->foreignId('acteur_id')->nullable()->constrained('users')->nullOnDelete();
            // Every decision requires a reason.
            $table->text('commentaire')->nullable();
            $table->timestamp('effectue_at')->nullable();
            $table->timestamps();

            $table->index(['visa_application_id', 'etat']);
        });

        // Acknowledgement, authorisation and rejection notices, each with a
        // verification QR code.
        Schema::create('generated_documents', function (Blueprint $table) {
            $table->id();
            $table->string('reference', 32)->unique();
            $table->foreignId('visa_application_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('type', 64);
            $table->string('chemin');
            $table->string('qr_token')->unique();
            $table->timestamp('genere_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('generated_documents');
        Schema::dropIfExists('visa_step_actions');
        Schema::dropIfExists('visa_documents');
        Schema::dropIfExists('visa_applications');
        Schema::dropIfExists('visa_required_documents');
        Schema::dropIfExists('visa_workflow_steps');
    }
};
