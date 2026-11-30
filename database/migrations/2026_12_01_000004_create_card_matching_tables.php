<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Matching and ANPE card modules — architecture document §9.3 and §9.4.
 *
 * Version 1 cards carry a signed QR token only; NFC is a Version 3 option.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Administrator-configurable weights; the total must equal 100.
        Schema::create('matching_weights', function (Blueprint $table) {
            $table->id();
            $table->string('critere', 32)->unique();
            $table->unsignedTinyInteger('poids');
            $table->foreignId('modifie_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Recalculated when a profile or an offer changes.
        Schema::create('match_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_seeker_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_offer_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('score');
            $table->json('detail');
            $table->timestamp('calcule_at');
            $table->timestamps();

            $table->unique(['job_seeker_id', 'job_offer_id']);
            $table->index('score');
        });

        Schema::create('anpe_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_seeker_id')->constrained()->cascadeOnDelete();
            $table->string('numero', 32)->unique();
            // Signed by the platform; the public verification page checks it
            // without exposing personal data (§9.4).
            $table->string('qr_token')->unique();
            $table->string('statut', 32)->default('active');
            $table->date('date_emission');
            $table->date('date_expiration');
            $table->text('motif')->nullable();
            $table->string('pdf_chemin')->nullable();
            $table->timestamps();

            $table->index('statut');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('anpe_cards');
        Schema::dropIfExists('match_scores');
        Schema::dropIfExists('matching_weights');
    }
};
