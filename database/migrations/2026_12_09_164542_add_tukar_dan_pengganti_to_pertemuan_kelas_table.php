<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tukar jam dan guru pengganti pada jurnal:
 * - jenis: terjadwal (blok roster) atau tukar (mengajar di luar jadwal);
 * - ditukar_ke_id: pada jam asli yang ditukar (status ditukar), jurnal
 *   tukar yang menggantikannya;
 * - penggantian_guru_id: penunjukan pengganti kalau jurnal diisi guru
 *   pengganti.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pertemuan_kelas', function (Blueprint $table) {
            $table->string('jenis', 20)->default('terjadwal')->after('mata_pelajaran_id');
            $table->foreignId('ditukar_ke_id')->nullable()->after('diubah_oleh')->constrained('pertemuan_kelas')->restrictOnDelete();
            $table->foreignId('penggantian_guru_id')->nullable()->after('ditukar_ke_id')->constrained('penggantian_guru')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pertemuan_kelas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('penggantian_guru_id');
            $table->dropConstrainedForeignId('ditukar_ke_id');
            $table->dropColumn('jenis');
        });
    }
};
