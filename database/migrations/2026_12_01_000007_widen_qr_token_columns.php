<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Laravel's encrypted payload is around 340 characters, so a signed
 * verification token does not fit in varchar(255). The uniqueness constraint
 * is kept, since a duplicate token would break verification.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('generated_documents', function (Blueprint $table) {
            $table->text('qr_token')->change();
        });

        Schema::table('anpe_cards', function (Blueprint $table) {
            $table->text('qr_token')->change();
        });
    }

    public function down(): void
    {
        Schema::table('generated_documents', function (Blueprint $table) {
            $table->string('qr_token')->change();
        });

        Schema::table('anpe_cards', function (Blueprint $table) {
            $table->string('qr_token')->change();
        });
    }
};
