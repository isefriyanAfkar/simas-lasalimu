<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lesson time patterns (pola jam) and their slots. A slot is one block of
 * the day (a lesson, a break, a ceremony, ...) from mulai to selesai on the
 * school's clock; urutan follows mulai. The lesson number (jam ke-) is not
 * stored: it is counted from the slots of kind pelajaran.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pola_jam', function (Blueprint $table) {
            $table->id();
            $table->string('nama', 50)->unique();
            $table->timestamps();
        });

        Schema::create('slot_pola_jam', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pola_jam_id')->constrained('pola_jam')->restrictOnDelete();
            $table->unsignedTinyInteger('urutan');
            $table->time('mulai');
            $table->time('selesai');
            $table->string('jenis', 20);
            $table->timestamps();

            $table->unique(['pola_jam_id', 'urutan']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('slot_pola_jam');
        Schema::dropIfExists('pola_jam');
    }
};
