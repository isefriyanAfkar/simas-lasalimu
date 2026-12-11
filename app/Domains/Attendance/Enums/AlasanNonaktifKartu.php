<?php

namespace App\Domains\Attendance\Enums;

/**
 * Mengapa sebuah kartu dinonaktifkan. Kartu yang diganti menyimpan alasan
 * penggantiannya; penggantian itu sendiri ada di log aktivitas
 * (kartu_diganti).
 *
 * Tiga alasan pertama (hilang, rusak, lainnya) dipilih petugas di form
 * nonaktifkan dan ganti. Enam alasan sesudahnya otomatis: kartu dilepas
 * saat status siswa atau guru/staf berubah (PelepasanKartuPresensi), dan
 * tidak pernah ditawarkan sebagai pilihan atau diterima dari form.
 */
enum AlasanNonaktifKartu: string
{
    case Hilang = 'hilang';
    case Rusak = 'rusak';
    case Lainnya = 'lainnya';
    case Lulus = 'lulus';
    case MutasiKeluar = 'mutasi_keluar';
    case Keluar = 'keluar';
    case Mutasi = 'mutasi';
    case Pensiun = 'pensiun';
    case Berhenti = 'berhenti';

    public function label(): string
    {
        return match ($this) {
            self::Hilang => 'Hilang',
            self::Rusak => 'Rusak',
            self::Lainnya => 'Lainnya',
            self::Lulus => 'Lulus',
            self::MutasiKeluar => 'Mutasi keluar',
            self::Keluar => 'Keluar',
            self::Mutasi => 'Mutasi',
            self::Pensiun => 'Pensiun',
            self::Berhenti => 'Berhenti',
        };
    }

    /**
     * Apakah alasan ini hanya dipakai pelepasan otomatis saat status orang
     * berubah, bukan pilihan petugas.
     */
    public function otomatis(): bool
    {
        return ! in_array($this, self::manual(), true);
    }

    /**
     * Alasan yang boleh dipilih petugas.
     *
     * @return list<self>
     */
    public static function manual(): array
    {
        return [self::Hilang, self::Rusak, self::Lainnya];
    }

    /**
     * Pilihan untuk form: hanya alasan manual.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::manual() as $alasan) {
            $options[$alasan->value] = $alasan->label();
        }

        return $options;
    }
}
