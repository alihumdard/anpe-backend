<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The reason a filed piece was refused.
 *
 * §9.5 requires every decision in the circuit to be motivated, and the
 * step 2 control over the pieces is a decision like any other: an employer
 * told only that their passport scan was refused files the same scan
 * again. The seeker's own documents already carry this column; the visa
 * pieces did not.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visa_documents', function (Blueprint $table) {
            $table->text('motif')->nullable()->after('statut');
        });
    }

    public function down(): void
    {
        Schema::table('visa_documents', function (Blueprint $table) {
            $table->dropColumn('motif');
        });
    }
};
