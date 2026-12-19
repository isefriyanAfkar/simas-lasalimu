<?php

namespace Database\Seeders;

use App\Domains\Persuratan\Models\KodeSurat;
use Illuminate\Database\Seeder;

/**
 * Kode surat awal: 421.3 dengan nama sementara yang meminta operator
 * mengisinya lewat Daftar Kode Surat. Aman dijalankan berulang: kode yang
 * sudah ada tidak ditimpa, jadi nama yang sudah diubah operator (dan status
 * nonaktifnya) tidak hilang.
 */
class KodeSuratSeeder extends Seeder
{
    public const string KODE_AWAL = '421.3';

    public const string NAMA_SEMENTARA = 'Nama klasifikasi belum diisi (ubah lewat Daftar Kode Surat)';

    public function run(): void
    {
        KodeSurat::firstOrCreate(
            ['kode' => self::KODE_AWAL],
            ['nama' => self::NAMA_SEMENTARA, 'aktif' => true],
        );
    }
}
