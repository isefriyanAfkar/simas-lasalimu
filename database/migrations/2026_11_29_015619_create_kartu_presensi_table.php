<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Attendance cards. Each belongs to exactly one student or one staff member
 * (CHECK); a person may hold several (an RFID card and a QR card, or a
 * replacement). A card is never deleted: it is deactivated (lost, broken,
 * replaced) and keeps its history.
 *
 * kode is unique across the school while the card is active: penanda_aktif
 * is 1 for an active card and NULL for a deactivated one, and the unique
 * index on (kode, penanda_aktif) lets any number of deactivated cards share
 * a code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kartu_presensi', function (Blueprint $table) {
            $table->id();
            $table->string('jenis', 10);
            $table->string('kode', 64);
            $table->foreignId('siswa_id')->nullable()->constrained('siswa')->restrictOnDelete();
            $table->foreignId('ptk_id')->nullable()->constrained('ptk')->restrictOnDelete();
            $table->dateTime('dinonaktifkan_pada')->nullable();
            $table->string('alasan_nonaktif', 20)->nullable();
            $table->string('keterangan_nonaktif', 255)->nullable();
            $table->boolean('penanda_aktif')->nullable()->virtualAs('if(dinonaktifkan_pada is null, 1, null)');
            $table->timestamps();

            $table->unique(['kode', 'penanda_aktif'], 'kartu_presensi_kode_aktif_unique');
        });

        DB::statement('alter table `kartu_presensi` add constraint `kartu_presensi_satu_pemegang` check ((`siswa_id` is null) <> (`ptk_id` is null))');
    }

    public function down(): void
    {
        Schema::dropIfExists('kartu_presensi');
    }
};
