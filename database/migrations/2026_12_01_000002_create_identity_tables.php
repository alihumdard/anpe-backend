<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Identity module — architecture document §6 and §7.1.
 *
 * Staff never self-register: an administrator creates the account and the
 * platform issues a single-use activation code valid for seven days. Codes are
 * stored hashed, like passwords.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Laravel's users table is extended rather than replaced, so Sanctum
        // and the framework's auth keep working unchanged.
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 48)->default('demandeur')->after('email');
            $table->foreignId('region_id')->nullable()->after('role')->constrained()->nullOnDelete();
            $table->foreignId('office_id')->nullable()->after('region_id')->constrained()->nullOnDelete();
            $table->string('telephone', 32)->nullable()->after('office_id');
            $table->string('statut', 32)->default('en_attente')->after('telephone');
            $table->string('matricule', 64)->nullable()->unique()->after('statut');
            $table->timestamp('derniere_activite_at')->nullable();
            $table->timestamp('heure_connexion')->nullable();
            $table->timestamp('heure_deconnexion')->nullable();
            // Records are archived, never physically deleted, to keep history.
            $table->softDeletes();

            $table->index(['role', 'statut']);
        });

        Schema::create('activation_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Hashed, never stored in clear.
            $table->string('code_hash');
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['user_id', 'used_at']);
        });

        Schema::create('login_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('adresse_ip', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamp('connecte_at');
            $table->timestamp('deconnecte_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('login_sessions');
        Schema::dropIfExists('activation_codes');

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('region_id');
            $table->dropConstrainedForeignId('office_id');
            $table->dropColumn([
                'role', 'telephone', 'statut', 'matricule',
                'derniere_activite_at', 'heure_connexion', 'heure_deconnexion',
                'deleted_at',
            ]);
        });
    }
};
