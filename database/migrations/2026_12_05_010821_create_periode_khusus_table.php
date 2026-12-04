<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Special periods (Ramadan and the like): from tanggal_mulai to
 * tanggal_selesai (both included) the lesson time pattern of each day of the
 * week comes from hari_periode_khusus instead of the weekly schedule
 * (pola_jam_id null: no lessons that day). Afterwards the weekly schedule
 * holds again by itself. Periods never overlap (checked by
 * PeriodeKhususService).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('periode_khusus', function (Blueprint $table) {
            $table->id();
            $table->string('nama', 100);
            $table->date('tanggal_mulai');
            $table->date('tanggal_selesai');
            $table->timestamps();

            $table->index(['tanggal_mulai', 'tanggal_selesai']);
        });

        Schema::create('hari_periode_khusus', function (Blueprint $table) {
            $table->id();
            $table->foreignId('periode_khusus_id')->constrained('periode_khusus')->restrictOnDelete();
            $table->unsignedTinyInteger('hari');
            $table->foreignId('pola_jam_id')->nullable()->constrained('pola_jam')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['periode_khusus_id', 'hari']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hari_periode_khusus');
        Schema::dropIfExists('periode_khusus');
    }
};
