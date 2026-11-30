<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Supervision and audit — architecture document §10 and §12.
 *
 * The audit log is append-only: it records who did what, when and from where,
 * and is never updated or deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Agent activity, counted into the supervision dashboard.
        Schema::create('user_activity', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 64);
            $table->string('libelle');
            $table->text('detail')->nullable();
            $table->timestamp('effectue_at');
            $table->timestamps();

            $table->index(['user_id', 'effectue_at']);
        });

        // Generated every evening by the scheduler and emailed to the director.
        Schema::create('daily_agent_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('date_rapport');
            $table->unsignedSmallInteger('comptes_valides')->default(0);
            $table->unsignedSmallInteger('offres_validees')->default(0);
            $table->unsignedSmallInteger('dossiers_traites')->default(0);
            $table->unsignedSmallInteger('autres_actions')->default(0);
            $table->string('delai_moyen', 32)->nullable();
            $table->text('observations')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'date_rapport']);
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('utilisateur')->nullable();
            $table->string('role', 48)->nullable();
            $table->string('action');
            $table->string('module', 64);
            $table->string('entite')->nullable();
            // Before and after values for a sensitive change.
            $table->json('valeurs_avant')->nullable();
            $table->json('valeurs_apres')->nullable();
            $table->string('adresse_ip', 45)->nullable();
            $table->string('resultat', 16)->default('succes');
            $table->string('criticite', 16)->default('faible');
            $table->timestamp('effectue_at');
            // No updated_at: entries are written once and never changed.
            $table->timestamp('created_at')->nullable();

            $table->index(['module', 'criticite']);
            $table->index('effectue_at');
        });

        // The matrix the administrator edits on S21.
        Schema::create('role_permissions', function (Blueprint $table) {
            $table->id();
            $table->string('role', 48);
            $table->string('permission', 64);
            $table->boolean('autorise')->default(false);
            $table->timestamps();

            $table->unique(['role', 'permission']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('role_permissions');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('daily_agent_reports');
        Schema::dropIfExists('user_activity');
    }
};
