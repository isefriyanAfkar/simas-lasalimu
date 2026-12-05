<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Isi sebuah versi roster: satu baris per hari dan jam ke- (blok 3 jam
 * berarti 3 baris). Setiap baris menunjuk tepat satu sumber, penugasan
 * mengajar (pelajaran per rombel) atau kelompok mapel pilihan (CHECK
 * entri_roster_tepat_satu_sumber). Pesertanya tidak disimpan: dibaca dari
 * rombel penugasan atau anggota kelompok.
 *
 * Satu jam boleh berisi beberapa baris (team teaching, moving class), tetapi
 * sumber yang sama hanya sekali per jam: NULL tidak saling bentrok di indeks
 * unik, jadi kedua indeks hanya berlaku untuk kolom sumber yang terisi.
 * Penugasan dan kelompok yang dipakai tidak bisa dihapus (restrictOnDelete);
 * isi ikut terhapus bersama drafnya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entri_roster', function (Blueprint $table) {
            $table->id();
            $table->foreignId('versi_roster_id')->constrained('versi_roster')->cascadeOnDelete();
            $table->unsignedTinyInteger('hari');
            $table->unsignedTinyInteger('jam_ke');
            $table->foreignId('penugasan_mengajar_id')->nullable()->constrained('penugasan_mengajar')->restrictOnDelete();
            $table->foreignId('kelompok_mapel_pilihan_id')->nullable()->constrained('kelompok_mapel_pilihan')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['versi_roster_id', 'hari', 'jam_ke', 'penugasan_mengajar_id'], 'entri_roster_unik_penugasan');
            $table->unique(['versi_roster_id', 'hari', 'jam_ke', 'kelompok_mapel_pilihan_id'], 'entri_roster_unik_kelompok');
        });

        DB::statement('alter table `entri_roster` add constraint `entri_roster_tepat_satu_sumber` check ((`penugasan_mengajar_id` is null) <> (`kelompok_mapel_pilihan_id` is null))');
        DB::statement('alter table `entri_roster` add constraint `entri_roster_hari_jam_sah` check (`hari` between 1 and 7 and `jam_ke` between 1 and 20)');
    }

    public function down(): void
    {
        Schema::dropIfExists('entri_roster');
    }
};
