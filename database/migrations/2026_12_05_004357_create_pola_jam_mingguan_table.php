<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The weekly lesson schedule: which lesson time pattern holds on a day of
 * the week (hari, ISO: Monday 1 to Sunday 7), as dated versions in force
 * from berlaku_mulai. pola_jam_id null means no lessons that day. A day
 * with no version on or before a date has no lessons either.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pola_jam_mingguan', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('hari');
            $table->date('berlaku_mulai');
            $table->foreignId('pola_jam_id')->nullable()->constrained('pola_jam')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['hari', 'berlaku_mulai']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pola_jam_mingguan');
    }
};
