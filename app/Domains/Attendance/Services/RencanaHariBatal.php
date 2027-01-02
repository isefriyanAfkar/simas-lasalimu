<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\TindakanPembatalan;
use Carbon\CarbonImmutable;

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
     * Tanggal yang tetap berlaku, per sebab, urut kemunculan. Kuncinya nilai
     * TindakanPembatalan; hanya kelompok LewatBatas yang masih bisa
     * dibatalkan operator.
     *
     * @param  list<self>  $rencana  urut tanggal
     * @return array<string, array{rentang: string, sebab: string}>
     */
    public static function tertahan(array $rencana): array
    {
        $tanggal = [];

        foreach ($rencana as $satu) {
            if (! $satu->tindakan->membatalkanHari()) {
                $tanggal[$satu->tindakan->value][] = $satu->tanggal;
            }
        }

        $hasil = [];

        foreach ($tanggal as $tindakan => $daftar) {
            $hasil[$tindakan] = [
                'rentang' => self::rentangSingkat($daftar[0], $daftar[count($daftar) - 1]),
                'sebab' => $tindakan === TindakanPembatalan::LewatBatas->value
                    ? 'sudah lewat batas '.PermohonanPresensiService::MUNDUR_MAKS_HARI.' hari'
                    : 'semesternya sudah berakhir',
            ];
        }

        return $hasil;
    }

    /**
     * "13–25 Januari": bulan dan tahun hanya ditulis ulang bila berbeda.
     */
    public static function rentangSingkat(string $mulai, string $selesai): string
    {
        $awal = CarbonImmutable::parse($mulai);
        $akhir = CarbonImmutable::parse($selesai);

        return match (true) {
            $mulai === $selesai => $awal->translatedFormat('j F'),
            $awal->format('Y-m') === $akhir->format('Y-m') => $awal->format('j').'–'.$akhir->translatedFormat('j F'),
            $awal->year === $akhir->year => $awal->translatedFormat('j F').'–'.$akhir->translatedFormat('j F'),
            default => $awal->translatedFormat('j F Y').'–'.$akhir->translatedFormat('j F Y'),
        };
    }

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
