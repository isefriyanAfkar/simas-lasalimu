<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\Perpustakaan\Enums\AksiPerpustakaan;
use App\Domains\Perpustakaan\Enums\JenisDenda;
use App\Domains\Perpustakaan\Enums\JenisPinjaman;
use App\Domains\Perpustakaan\Enums\KondisiKembali;
use App\Domains\Perpustakaan\Enums\StatusDenda;
use App\Domains\Perpustakaan\Models\DendaPerpustakaan;
use App\Domains\Perpustakaan\Models\Pinjaman;
use Carbon\CarbonImmutable;

/**
 * Satu-satunya pembuat tagihan denda perpustakaan. Tidak punya pintu masuk
 * sendiri: dipanggil PengembalianService di dalam transaksi dan kunci yang
 * sama dengan penutupan pinjaman (urutan kunci buku, kelompok, pinjaman,
 * lalu denda), sehingga tagihan dan penutupan selalu berhasil atau gagal
 * bersama. Pelaku sudah diperiksa sebagai Petugas Perpustakaan di sana.
 *
 * Aturan:
 * - P-40 terlambat hanya untuk pinjaman perorangan siswa, dibuat saat kembali
 *   bila tanggal kembali melewati jatuh tempo. Hari dihitung per hari
 *   kalender dari max(jatuh_tempo + 1, denda_mulai_berlaku) sampai tanggal
 *   kembali inklusif; nominal = hari x tarif, paling besar nominal hilang
 *   yang berlaku saat itu. Tanpa denda_mulai_berlaku tidak ada tagihan
 *   terlambat. Pinjam massal dan pinjaman PTK tidak pernah mendapatnya;
 *   pinjaman hilang juga tidak;
 * - P-41 hilang: tagihan nominal hilang untuk semua jenis pinjaman;
 * - P-42 rusak: tagihan nominal rusak saat kembali berkondisi Rusak, untuk
 *   semua jenis pinjaman; rusak dan terlambat sekaligus menghasilkan dua
 *   tagihan;
 * - P-44 satu tagihan per jenis per pinjaman (indeks unik menjadi penjaga
 *   terakhir);
 * - nominal dan jumlah hari disalin ke baris saat dibuat, jadi perubahan
 *   pengaturan sesudahnya tidak mengubah tagihan lama;
 * - nominal 0 (atau hasil hitung 0) tidak ditagih: tidak ada baris;
 * - setiap tagihan dicatat di log aktivitas "perpustakaan" (denda_dibuat)
 *   dalam transaksi yang sama.
 * Lunas dan Dibebaskan bukan bagian dari Service ini (langkah berikutnya).
 */
class DendaService
{
    /**
     * Tagihan sesudah pinjaman dinyatakan Kembali: rusak (bila kondisinya
     * Rusak) dan terlambat (hanya perorangan siswa).
     */
    public function tagihSaatKembali(User $pelaku, Pinjaman $pinjaman): void
    {
        $pengaturan = app(PengaturanPerpustakaan::class);

        if ($pinjaman->kondisi_kembali === KondisiKembali::Rusak) {
            $this->buat($pelaku, $pinjaman, JenisDenda::Rusak, null, $pengaturan->denda_rusak);
        }

        if ($pinjaman->jenis !== JenisPinjaman::SiswaPerorangan) {
            return;
        }

        $hari = $this->hariTerlambat($pinjaman, $pengaturan->denda_mulai_berlaku);

        if ($hari <= 0) {
            return;
        }

        $nominal = min($hari * $pengaturan->denda_terlambat_per_hari, $pengaturan->denda_hilang);
        $this->buat($pelaku, $pinjaman, JenisDenda::Terlambat, $hari, $nominal);
    }

    /**
     * Tagihan hilang sesudah pinjaman dinyatakan Hilang (semua jenis
     * pinjaman, tanpa tagihan terlambat).
     */
    public function tagihSaatHilang(User $pelaku, Pinjaman $pinjaman): void
    {
        $this->buat($pelaku, $pinjaman, JenisDenda::Hilang, null, app(PengaturanPerpustakaan::class)->denda_hilang);
    }

    /**
     * Jumlah hari kalender terlambat yang ditagih: dari yang lebih akhir di
     * antara sehari sesudah jatuh tempo dan denda_mulai_berlaku, sampai
     * tanggal kembali inklusif. 0 bila belum terlambat atau denda terlambat
     * belum berlaku.
     */
    private function hariTerlambat(Pinjaman $pinjaman, ?string $mulaiBerlaku): int
    {
        if ($mulaiBerlaku === null || $pinjaman->tanggal_kembali === null) {
            return 0;
        }

        $awal = CarbonImmutable::parse($pinjaman->jatuh_tempo->toDateString())->addDay()->startOfDay();
        $berlaku = CarbonImmutable::parse($mulaiBerlaku)->startOfDay();

        if ($berlaku->greaterThan($awal)) {
            $awal = $berlaku;
        }

        $kembali = CarbonImmutable::parse($pinjaman->tanggal_kembali->toDateString())->startOfDay();

        if ($kembali->lessThan($awal)) {
            return 0;
        }

        return (int) $awal->diffInDays($kembali) + 1;
    }

    private function buat(User $pelaku, Pinjaman $pinjaman, JenisDenda $jenis, ?int $jumlahHari, int $nominal): void
    {
        if ($nominal <= 0) {
            return;
        }

        $denda = DendaPerpustakaan::query()->create([
            'pinjaman_id' => $pinjaman->getKey(),
            'jenis' => $jenis,
            'jumlah_hari' => $jumlahHari,
            'nominal' => $nominal,
            'status' => StatusDenda::BelumDibayar,
            'dibuat_oleh' => $pelaku->getKey(),
        ]);

        activity(PengembalianService::LOG_NAME)
            ->causedBy($pelaku)
            ->performedOn($denda)
            ->event(AksiPerpustakaan::DendaDibuat->value)
            ->withChanges(['attributes' => [
                'pinjaman_id' => $pinjaman->getKey(),
                'jenis' => $jenis->value,
                'jumlah_hari' => $jumlahHari,
                'nominal' => $nominal,
            ]])
            ->log(AksiPerpustakaan::DendaDibuat->label());
    }
}
