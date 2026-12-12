<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Alasan dan waktu sebuah tindak lanjut poin gugur secara otomatis. Kolom
 * catatan tetap milik BK dan tidak dipakai untuk ini.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tindak_lanjut_poin', function (Blueprint $table) {
            $table->string('alasan_gugur')->nullable()->after('nomor_surat');
            $table->dateTime('gugur_pada')->nullable()->after('alasan_gugur');
        });
    }

    public function down(): void
    {
        Schema::table('tindak_lanjut_poin', function (Blueprint $table) {
            $table->dropColumn(['alasan_gugur', 'gugur_pada']);
        });
    }
};
