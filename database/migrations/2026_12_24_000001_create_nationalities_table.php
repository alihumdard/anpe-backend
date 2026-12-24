<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The nationalities reference table — architecture document §7.1.
 *
 * It is named in §7.1 among the shared reference data, but a visa file
 * carried its worker's nationality as free text. That spells the same
 * country several ways, and §10 asks for visa files broken down *by
 * nationality*: a report cannot group "Malienne", "malienne" and "Mali"
 * together.
 *
 * The existing free-text column stays and keeps its value. This adds the
 * reference beside it and points existing files at it where the text
 * matches, so no file loses its nationality and nothing has to be
 * re-entered.
 */
return new class extends Migration
{
    /** Nationalities of the region and the countries ANPE files cover. */
    private const SEED = [
        ['nigerienne', 'Nigérienne'],
        ['malienne', 'Malienne'],
        ['burkinabe', 'Burkinabè'],
        ['nigeriane', 'Nigériane'],
        ['tchadienne', 'Tchadienne'],
        ['beninoise', 'Béninoise'],
        ['togolaise', 'Togolaise'],
        ['ivoirienne', 'Ivoirienne'],
        ['senegalaise', 'Sénégalaise'],
        ['ghaneenne', 'Ghanéenne'],
        ['guineenne', 'Guinéenne'],
        ['mauritanienne', 'Mauritanienne'],
        ['camerounaise', 'Camerounaise'],
        ['algerienne', 'Algérienne'],
        ['libyenne', 'Libyenne'],
        ['marocaine', 'Marocaine'],
        ['tunisienne', 'Tunisienne'],
        ['francaise', 'Française'],
        ['chinoise', 'Chinoise'],
        ['indienne', 'Indienne'],
        ['libanaise', 'Libanaise'],
        ['turque', 'Turque'],
        ['americaine', 'Américaine'],
        ['canadienne', 'Canadienne'],
        ['britannique', 'Britannique'],
        ['allemande', 'Allemande'],
        ['italienne', 'Italienne'],
        ['espagnole', 'Espagnole'],
        ['portugaise', 'Portugaise'],
        ['belge', 'Belge'],
        ['suisse', 'Suisse'],
        ['egyptienne', 'Égyptienne'],
        ['soudanaise', 'Soudanaise'],
        ['congolaise', 'Congolaise'],
        ['gabonaise', 'Gabonaise'],
        ['centrafricaine', 'Centrafricaine'],
        ['japonaise', 'Japonaise'],
        ['coreenne', 'Coréenne'],
        ['bresilienne', 'Brésilienne'],
        ['russe', 'Russe'],
        ['pakistanaise', 'Pakistanaise'],
        ['autre', 'Autre'],
    ];

    public function up(): void
    {
        Schema::create('nationalities', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('nom');
            $table->timestamps();
        });

        $now = now();

        DB::table('nationalities')->insert(
            array_map(fn (array $row) => [
                'code' => $row[0],
                'nom' => $row[1],
                'created_at' => $now,
                'updated_at' => $now,
            ], self::SEED),
        );

        Schema::table('visa_applications', function (Blueprint $table) {
            $table->foreignId('nationality_id')
                ->nullable()
                ->after('nationalite')
                ->constrained()
                ->nullOnDelete();
        });

        // Point the files already filed at the reference. The stored text was
        // typed by hand, so it may carry the accents the label has or none at
        // all ("Ghaneenne" for "Ghanéenne"): match on the unaccented code as
        // well as the label. A file matching nothing keeps its text and is
        // left unlinked rather than guessed at.
        foreach (DB::table('nationalities')->get() as $nationality) {
            DB::table('visa_applications')
                ->whereNull('nationality_id')
                ->where(function ($q) use ($nationality) {
                    $q->whereRaw('LOWER(nationalite) = ?', [mb_strtolower($nationality->nom)])
                        ->orWhereRaw('LOWER(nationalite) = ?', [$nationality->code]);
                })
                ->update(['nationality_id' => $nationality->id]);
        }
    }

    public function down(): void
    {
        Schema::table('visa_applications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('nationality_id');
        });

        Schema::dropIfExists('nationalities');
    }
};
