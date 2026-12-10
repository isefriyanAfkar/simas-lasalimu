<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kata sandi sementara dari kartu akun dan penanda masuk:
 * - harus_ganti_kata_sandi: pemilik wajib membuat kata sandi sendiri
 *   sebelum memakai panel;
 * - kata_sandi_sementara_sampai: batas berlaku kata sandi sementara;
 * - terakhir_masuk_pada: saat terakhir berhasil masuk (kosong berarti
 *   belum pernah masuk sejak kolom ini ada).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('harus_ganti_kata_sandi')->default(false)->after('password');
            $table->dateTime('kata_sandi_sementara_sampai')->nullable()->after('harus_ganti_kata_sandi');
            $table->dateTime('terakhir_masuk_pada')->nullable()->after('kata_sandi_sementara_sampai');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['harus_ganti_kata_sandi', 'kata_sandi_sementara_sampai', 'terakhir_masuk_pada']);
        });
    }
};
