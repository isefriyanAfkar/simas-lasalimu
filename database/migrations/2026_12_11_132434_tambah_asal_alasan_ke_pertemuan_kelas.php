<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pertemuan_kelas', function (Blueprint $table): void {
            $table->string('asal_alasan')->nullable()->after('keterangan_alasan');
        });
    }

    public function down(): void
    {
        Schema::table('pertemuan_kelas', function (Blueprint $table): void {
            $table->dropColumn('asal_alasan');
        });
    }
};
