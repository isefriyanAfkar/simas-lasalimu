<?php

namespace App\Domains\Attendance\Services;

use RuntimeException;

/**
 * A broken attendance rule that does not come from a form field; the screen
 * shows the message as a notification.
 */
class PelanggaranAturanPresensi extends RuntimeException
{
    public static function kartuSudahNonaktif(): self
    {
        return new self('Kartu ini sudah nonaktif.');
    }

    public static function kartuTidakDikenali(): self
    {
        return new self('Kartu tidak dikenali.');
    }

    public static function bukanKartuSiswa(): self
    {
        return new self('Ini kartu guru atau staf, bukan kartu siswa.');
    }

    public static function bukanPesertaPertemuan(string $namaSiswa): self
    {
        return new self("Kartu {$namaSiswa} bukan untuk peserta pertemuan ini.");
    }

    public static function versiSudahBerlaku(): self
    {
        return new self('Versi ini sudah berlaku, jadi tidak bisa dibatalkan. Jadwalkan waktu baru kalau perlu diubah.');
    }

    public static function jadwalSudahDibatalkan(): self
    {
        return new self('Jadwal ini sudah dibatalkan.');
    }

    public static function bukanGuruAktif(): self
    {
        return new self('Hanya guru aktif yang bisa mengisi jurnal.');
    }

    public static function bukanJamMengajar(): self
    {
        return new self('Jam ini bukan jam mengajar Anda hari ini.');
    }

    public static function batasJurnalLewat(): self
    {
        return new self('Batas mengisi jurnal ini sudah lewat pukul 23.59. Minta operator membuka kuncinya.');
    }

    public static function jurnalBelumBolehDiisi(): self
    {
        return new self('Jurnal hanya bisa diisi pada hari pelajarannya.');
    }

    /**
     * @param  string  $pukul  pukul paling awal, mis. "08.15"
     */
    public static function terlaksanaBelumBolehDisimpan(string $pukul): self
    {
        return new self("Jurnal terlaksana bisa disimpan mulai pukul {$pukul}, 15 menit sebelum jam pelajaran dimulai, sampai pukul 23.59. Kalau pertemuan ini tidak terlaksana, pilih Tidak terlaksana.");
    }

    public static function diserahkanKePengganti(string $namaPengganti): self
    {
        return new self("Jam ini sudah diserahkan kepada guru pengganti {$namaPengganti}.");
    }

    /**
     * @param  string  $tanggal  mis. "Senin, 7 Desember 2026"
     */
    public static function sudahDitukar(string $tanggal, int $jamKe): self
    {
        return new self("Jam ini sudah ditukar ke {$tanggal} jam ke-{$jamKe}.");
    }

    public static function penggantiSudahMengisi(): self
    {
        return new self('Guru pengganti sudah mengisi jurnal jam ini, jadi penunjukannya tidak bisa dibatalkan.');
    }

    public static function penugasanBerubah(): self
    {
        return new self('Penugasan jam ini baru saja berubah. Muat ulang halaman, lalu simpan lagi.');
    }

    public static function jurnalBelumTerkunci(): self
    {
        return new self('Jurnal hari ini belum terkunci. Guru masih bisa mengubahnya sampai pukul 23.59.');
    }

    public static function bukanTidakTerisi(): self
    {
        return new self('Alasan hanya bisa diisi untuk jam yang tidak terisi.');
    }
}
