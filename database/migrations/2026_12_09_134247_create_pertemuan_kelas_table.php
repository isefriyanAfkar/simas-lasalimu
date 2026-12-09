<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Jurnal mengajar: satu baris per blok pertemuan (jam ke- berurutan untuk
 * sasaran yang sama pada satu tanggal, seperti dibaca PertemuanGuru).
 * Sasarannya tepat satu (CHECK pertemuan_kelas_tepat_satu_sasaran):
 * rombel dan mapel untuk pelajaran rombel, sehingga team teaching menjadi
 * satu jurnal, atau kelompok mapel pilihan (moving class). mata_pelajaran_id
 * selalu terisi.
 *
 * Satu blok hanya punya satu jurnal: indeks unik per tanggal, sasaran, dan
 * jam ke- pertama. NULL tidak saling bentrok di indeks unik, jadi masing-
 * masing indeks hanya berlaku untuk sasaran yang terisi.
 *
 * ptk_id adalah guru pengisi terakhir dan penugasan_mengajar_id
 * penugasannya di blok itu (kosong untuk kelompok). Jam, mapel, dan sasaran
 * disalin saat jurnal dibuat, sehingga jurnal lama tidak berubah kalau
 * roster atau pola jam berubah. Jurnal tidak pernah dihapus, dan data yang
 * dirujuknya tidak bisa dihapus (restrictOnDelete).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pertemuan_kelas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('semester_id')->constrained('semester')->restrictOnDelete();
            $table->date('tanggal');
            $table->unsignedTinyInteger('jam_mulai_ke');
            $table->unsignedTinyInteger('jam_selesai_ke');
            $table->time('mulai');
            $table->time('selesai');
            $table->foreignId('rombel_id')->nullable()->constrained('rombel')->restrictOnDelete();
            $table->foreignId('kelompok_mapel_pilihan_id')->nullable()->constrained('kelompok_mapel_pilihan')->restrictOnDelete();
            $table->foreignId('mata_pelajaran_id')->constrained('mata_pelajaran')->restrictOnDelete();
            $table->string('status', 20);
            $table->string('alasan', 20)->nullable();
            $table->string('keterangan_alasan', 500)->nullable();
            $table->text('materi')->nullable();
            $table->string('foto_bukti')->nullable();
            $table->foreignId('ptk_id')->constrained('ptk')->restrictOnDelete();
            $table->foreignId('penugasan_mengajar_id')->nullable()->constrained('penugasan_mengajar')->restrictOnDelete();
            $table->foreignId('diisi_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('diubah_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tanggal', 'rombel_id', 'mata_pelajaran_id', 'jam_mulai_ke'], 'pertemuan_kelas_unik_rombel');
            $table->unique(['tanggal', 'kelompok_mapel_pilihan_id', 'jam_mulai_ke'], 'pertemuan_kelas_unik_kelompok');
            $table->index(['ptk_id', 'tanggal']);
            $table->index(['semester_id', 'tanggal']);
        });

        DB::statement('alter table `pertemuan_kelas` add constraint `pertemuan_kelas_tepat_satu_sasaran` check ((`rombel_id` is null) <> (`kelompok_mapel_pilihan_id` is null))');
        DB::statement('alter table `pertemuan_kelas` add constraint `pertemuan_kelas_jam_sah` check (`jam_mulai_ke` between 1 and 20 and `jam_selesai_ke` between `jam_mulai_ke` and 20)');
    }

    public function down(): void
    {
        Schema::dropIfExists('pertemuan_kelas');
    }
};
