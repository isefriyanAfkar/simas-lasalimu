<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every scan as it came in, refused ones included: never changed and never
 * deleted (the model refuses both). jenis is the kind of attendance
 * (gerbang now; other kinds later share this table). siswa_id or ptk_id is
 * the person when the card was recognised.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scan_presensi', function (Blueprint $table) {
            $table->id();
            $table->string('jenis', 15);
            $table->dateTime('dipindai_pada');
            $table->date('tanggal');
            $table->string('kode_dibaca', 100);
            $table->string('kode_normal', 64)->nullable();
            $table->foreignId('kartu_presensi_id')->nullable()->constrained('kartu_presensi')->restrictOnDelete();
            $table->foreignId('siswa_id')->nullable()->constrained('siswa')->restrictOnDelete();
            $table->foreignId('ptk_id')->nullable()->constrained('ptk')->restrictOnDelete();
            $table->string('metode', 15);
            $table->string('hasil', 10);
            $table->string('pesan', 255);
            $table->foreignId('presensi_harian_id')->nullable()->constrained('presensi_harian')->restrictOnDelete();
            $table->foreignId('perangkat_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->index('tanggal');
            $table->index(['siswa_id', 'tanggal']);
            $table->index(['ptk_id', 'tanggal']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scan_presensi');
    }
};
