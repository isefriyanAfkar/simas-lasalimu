<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a table that copies a semester's school year (penugasan_mengajar)
 * guard the copy with a foreign key on (semester_id, tahun_ajaran_id), like
 * rombel does for penempatan_rombel.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('semester', 'semester_id_tahun_ajaran_id_unique', 'unique')) {
            Schema::table('semester', function (Blueprint $table): void {
                $table->unique(['id', 'tahun_ajaran_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::table('semester', function (Blueprint $table): void {
            $table->dropUnique(['id', 'tahun_ajaran_id']);
        });
    }
};
