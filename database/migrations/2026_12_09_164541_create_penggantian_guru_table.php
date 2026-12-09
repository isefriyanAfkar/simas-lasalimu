<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Penunjukan guru pengganti harian: satu blok terjadwal pada satu tanggal
 * (jam ke- dan sasaran disalin dari blok, seperti pertemuan_kelas)
 * diserahkan oleh ptk_asal_id kepada ptk_pengganti_id. Satu blok hanya
 * punya satu pengganti: indeks unik per tanggal, sasaran, dan jam ke-
 * pertama. Sasarannya tepat satu (CHECK), dan semua rujukan restrict
 * kecuali akun penunjuk.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('penggantian_guru', function (Blueprint $table) {
            $table->id();
            $table->foreignId('semester_id')->constrained('semester')->restrictOnDelete();
            $table->date('tanggal');
            $table->unsignedTinyInteger('jam_mulai_ke');
            $table->unsignedTinyInteger('jam_selesai_ke');
            $table->foreignId('rombel_id')->nullable()->constrained('rombel')->restrictOnDelete();
            $table->foreignId('kelompok_mapel_pilihan_id')->nullable()->constrained('kelompok_mapel_pilihan')->restrictOnDelete();
            $table->foreignId('mata_pelajaran_id')->constrained('mata_pelajaran')->restrictOnDelete();
            $table->foreignId('ptk_asal_id')->constrained('ptk')->restrictOnDelete();
            $table->foreignId('ptk_pengganti_id')->constrained('ptk')->restrictOnDelete();
            $table->string('alasan', 20);
            $table->string('keterangan_alasan', 500)->nullable();
            $table->foreignId('ditunjuk_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tanggal', 'rombel_id', 'mata_pelajaran_id', 'jam_mulai_ke'], 'penggantian_guru_unik_rombel');
            $table->unique(['tanggal', 'kelompok_mapel_pilihan_id', 'jam_mulai_ke'], 'penggantian_guru_unik_kelompok');
            $table->index(['ptk_pengganti_id', 'tanggal']);
            $table->index(['ptk_asal_id', 'tanggal']);
        });

        DB::statement('alter table `penggantian_guru` add constraint `penggantian_guru_tepat_satu_sasaran` check ((`rombel_id` is null) <> (`kelompok_mapel_pilihan_id` is null))');
        DB::statement('alter table `penggantian_guru` add constraint `penggantian_guru_jam_sah` check (`jam_mulai_ke` between 1 and 20 and `jam_selesai_ke` between `jam_mulai_ke` and 20)');
        DB::statement('alter table `penggantian_guru` add constraint `penggantian_guru_beda_guru` check (`ptk_asal_id` <> `ptk_pengganti_id`)');
    }

    public function down(): void
    {
        Schema::dropIfExists('penggantian_guru');
    }
};
