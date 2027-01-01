<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\TindakanPembatalan;

/**
 * Nasib satu tanggal bila permohonan dibatalkan: dipakai untuk pratinjau
 * sebelum membatalkan dan untuk laporan sesudahnya.
 */
final readonly class RencanaHariBatal
{
    public function __construct(
        public int $hariId,
        public string $tanggal,
        public TindakanPembatalan $tindakan,
        public ?string $jamTap = null,
        public ?int $menitTerlambat = null,
    ) {}

    /**
     * Kalimat untuk wali kelas dan operator.
     */
    public function keterangan(): string
    {
        $pukul = str_replace(':', '.', substr((string) $this->jamTap, 0, 5));

        return match ($this->tindakan) {
            TindakanPembatalan::BelumBerlaku => 'Dibatalkan sebelum berlaku.',
            TindakanPembatalan::Ditarik => 'Catatan izin dihapus; belum ada presensi.',
            TindakanPembatalan::Alpa => 'Menjadi Alpa.',
            TindakanPembatalan::Hadir => $this->menitTerlambat > 0
                ? "Menjadi Terlambat {$this->menitTerlambat} menit (tap pukul {$pukul})."
                : "Menjadi Hadir (tap pukul {$pukul}).",
            TindakanPembatalan::HadirTanpaMasuk => "Menjadi Hadir, tanpa jam masuk (tap pukul {$pukul}, jam pulang).",
            TindakanPembatalan::SudahDiubah => 'Presensinya sudah diubah petugas, tidak disentuh.',
            TindakanPembatalan::TidakWajib => 'Hari itu libur, siswa diskors, atau belum masuk sekolah, dan ada tap kartu, tidak disentuh.',
            TindakanPembatalan::CatatanHilang => 'Catatan presensinya sudah tidak ada.',
            TindakanPembatalan::LewatBatas => 'Lebih dari 7 hari yang lalu, tetap berlaku. Hubungi operator.',
            TindakanPembatalan::SemesterBerakhir => 'Semester sudah berakhir, tetap berlaku.',
        };
    }
}
