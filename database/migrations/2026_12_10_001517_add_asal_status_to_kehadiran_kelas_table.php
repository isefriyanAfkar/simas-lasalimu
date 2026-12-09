<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Asal status kehadiran kelas (AsalStatusKehadiran): guru (dipilih guru di
 * jurnal) atau penutupan (ditetapkan PenutupanJurnalService). Kosong untuk
 * baris yang tercatat sebelum kolom ini ada; alpa di baris seperti itu
 * selalu dari penutupan, karena guru tidak bisa memilih alpa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kehadiran_kelas', function (Blueprint $table) {
            $table->string('asal_status', 20)->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('kehadiran_kelas', function (Blueprint $table) {
            $table->dropColumn('asal_status');
        });
    }
};
