<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The kind of a subject (App\Domains\Academic\Enums\JenisMapel). Existing
 * subjects become umum. Added only when missing, so a run that stopped
 * halfway can simply be run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('mata_pelajaran', 'jenis')) {
            Schema::table('mata_pelajaran', function (Blueprint $table): void {
                $table->string('jenis', 20)->default('umum')->after('nama')->index();
            });
        }
    }

    public function down(): void
    {
        Schema::table('mata_pelajaran', function (Blueprint $table): void {
            $table->dropIndex(['jenis']);
            $table->dropColumn('jenis');
        });
    }
};
