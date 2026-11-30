<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reference data shared by every module — architecture document §7.1.
 *
 * These tables are seeded, not user-managed, and every other table points at
 * them rather than repeating codes as free text.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('regions', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('nom');
            $table->timestamps();
        });

        Schema::create('offices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('region_id')->constrained()->cascadeOnDelete();
            $table->string('nom');
            $table->timestamps();
        });

        Schema::create('sectors', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('nom');
            $table->timestamps();
        });

        Schema::create('qualification_levels', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('nom');
            // Ordering matters: matching compares a candidate's level against
            // the level an offer requires.
            $table->unsignedSmallInteger('rang');
            $table->timestamps();
        });

        Schema::create('contract_types', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('nom');
            $table->timestamps();
        });

        Schema::create('skills', function (Blueprint $table) {
            $table->id();
            $table->string('nom')->unique();
            $table->foreignId('sector_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('skills');
        Schema::dropIfExists('contract_types');
        Schema::dropIfExists('qualification_levels');
        Schema::dropIfExists('sectors');
        Schema::dropIfExists('offices');
        Schema::dropIfExists('regions');
    }
};
