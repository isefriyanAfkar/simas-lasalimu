<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The days a staff member must attend, per person. No row means every day
 * (on the days that are school days for staff); a row holds the chosen days.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hari_wajib_presensi_ptk', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ptk_id')->unique()->constrained('ptk')->restrictOnDelete();

            foreach (['senin', 'selasa', 'rabu', 'kamis', 'jumat', 'sabtu', 'minggu'] as $hari) {
                $table->boolean($hari);
            }

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hari_wajib_presensi_ptk');
    }
};
