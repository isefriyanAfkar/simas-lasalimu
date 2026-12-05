<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Versi roster per semester. Draf disusun dulu tanpa mengganggu roster yang
 * berjalan; saat diterbitkan, draf mendapat berlaku_mulai dan isinya tidak
 * pernah berubah lagi. Revisi adalah draf baru, biasanya salinan versi
 * terbit terakhir (disalin_dari_id).
 *
 * penanda_draf bernilai 1 untuk draf dan NULL untuk versi terbit, jadi indeks
 * unik (semester_id, penanda_draf) menjaga paling banyak satu draf per
 * semester. tanggal_terbit berisi berlaku_mulai untuk versi terbit dan NULL
 * untuk draf, jadi dua versi terbit satu semester tidak pernah mulai pada
 * tanggal yang sama. CHECK menjaga status yang dikenal dan versi terbit
 * selalu bertanggal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('versi_roster', function (Blueprint $table) {
            $table->id();
            $table->foreignId('semester_id')->constrained('semester')->restrictOnDelete();
            $table->string('status', 10);
            $table->date('berlaku_mulai')->nullable();
            $table->foreignId('disalin_dari_id')->nullable()->constrained('versi_roster')->nullOnDelete();
            $table->boolean('penanda_draf')->nullable()->virtualAs("if(status = 'draf', 1, null)");
            $table->date('tanggal_terbit')->nullable()->virtualAs("if(status = 'terbit', berlaku_mulai, null)");
            $table->timestamps();

            $table->unique(['semester_id', 'penanda_draf'], 'versi_roster_satu_draf');
            $table->unique(['semester_id', 'tanggal_terbit'], 'versi_roster_satu_tanggal_terbit');
            $table->index(['semester_id', 'status', 'berlaku_mulai'], 'versi_roster_berlaku');
        });

        DB::statement("alter table `versi_roster` add constraint `versi_roster_status_sah` check (`status` = 'draf' or (`status` = 'terbit' and `berlaku_mulai` is not null))");
    }

    public function down(): void
    {
        Schema::dropIfExists('versi_roster');
    }
};
