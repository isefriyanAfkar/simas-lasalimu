<?php

namespace App\Filament\Support;

use App\Domains\Attendance\Enums\JenisPermohonan;
use App\Domains\Attendance\Enums\StatusPermohonanHari;
use App\Domains\Attendance\Enums\TindakanPembatalan;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Models\PermohonanPresensiHari;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Domains\Attendance\Services\RencanaHariBatal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\HtmlString;

/**
 * Kalimat permohonan izin dan sakit untuk layar wali kelas (/guru) dan
 * operator (/admin): tanggal, rentang, status tiap tanggal, dan hasil
 * pembatalan. Hanya menyusun teks; aturan dan datanya dari
 * PermohonanPresensiService.
 */
final class TampilanPermohonan
{
    public static function tanggal(CarbonInterface|string $tanggal): string
    {
        return CarbonImmutable::parse($tanggal)->translatedFormat('l, j M Y');
    }

    public static function rentang(PermohonanPresensi $permohonan): string
    {
        $mulai = $permohonan->tanggal_mulai->toDateString();
        $selesai = $permohonan->tanggal_selesai->toDateString();

        return $mulai === $selesai ? self::tanggal($mulai) : self::tanggal($mulai).' s.d. '.self::tanggal($selesai);
    }

    /**
     * Status tiap tanggal, dengan sebabnya bila dilewati atau gagal.
     *
     * @return list<string>
     */
    public static function barisHari(PermohonanPresensi $permohonan): array
    {
        return array_values($permohonan->hari->map(function (PermohonanPresensiHari $hari): string {
            $status = match (true) {
                $hari->status === StatusPermohonanHari::Gagal => (string) $hari->alasan_lewat,
                $hari->status === StatusPermohonanHari::Dilewati => "{$hari->status->label()}: {$hari->alasan_lewat}",
                default => $hari->status->label(),
            };

            return self::tanggal($hari->tanggal)." — {$status}";
        })->all());
    }

    /**
     * @param  list<RencanaHariBatal>  $rencana
     * @return list<string>
     */
    public static function barisRencana(array $rencana): array
    {
        return array_map(fn (RencanaHariBatal $satu): string => self::tanggal($satu->tanggal).': '.$satu->keterangan(), $rencana);
    }

    /**
     * Rentang pendek tanpa nama hari: "13 Januari", "13–25 Januari",
     * "28 Januari–3 Februari"; tahun ditulis bila rentangnya lintas tahun.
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
     * Bila ada tanggal yang tidak ikut dibatalkan: tanggal yang dibatalkan,
     * tanggal yang tetap tercatat beserta sebabnya, dan, bila diminta, saran
     * Masuk lebih cepat mulai tanggal pertama yang bisa dibatalkan. Kosong
     * bila semua tanggal ikut dibatalkan. Tanggal dan sebabnya diambil dari
     * hasil PermohonanPresensiService; batasnya tidak dihitung di sini.
     *
     * @param  list<RencanaHariBatal>  $rencana  urut tanggal
     * @return list<string>
     */
    public static function ringkasanPembatalan(JenisPermohonan $jenis, array $rencana, bool $sarankanMasukLebihCepat = false): array
    {
        $dibatalkan = [];
        $tetap = [];

        foreach ($rencana as $satu) {
            if ($satu->tindakan->membatalkanHari()) {
                $dibatalkan[] = $satu->tanggal;
            } else {
                $tetap[$satu->tindakan->value][] = $satu->tanggal;
            }
        }

        if ($tetap === []) {
            return [];
        }

        $bagian = [];

        foreach ($tetap as $tindakan => $tanggal) {
            $sebab = $tindakan === TindakanPembatalan::LewatBatas->value
                ? 'sudah lewat batas '.PermohonanPresensiService::MUNDUR_MAKS_HARI.' hari'
                : 'semesternya sudah berakhir';
            $bagian[] = self::rentangSingkat($tanggal[0], $tanggal[count($tanggal) - 1]).", karena {$sebab}";
        }

        $kalimat = "Tetap tercatat {$jenis->label()}: ".implode('; ', $bagian).'.';

        if ($dibatalkan !== []) {
            $kalimat = 'Dibatalkan: '.self::rentangSingkat($dibatalkan[0], $dibatalkan[count($dibatalkan) - 1]).". {$kalimat}";
        }

        if (isset($tetap[TindakanPembatalan::LewatBatas->value])) {
            $kalimat .= ' Hubungi operator bila perlu diubah.';
        }

        if (! $sarankanMasukLebihCepat || $dibatalkan === []) {
            return [$kalimat];
        }

        $palingAwal = CarbonImmutable::parse($dibatalkan[0])->translatedFormat('j F');

        return [$kalimat, "Bila siswa sudah masuk lebih cepat, pakai Masuk lebih cepat, paling awal {$palingAwal}."];
    }

    /**
     * Baris-baris teks sebagai HTML aman untuk isi notifikasi dan dialog.
     *
     * @param  list<string>  $baris
     */
    public static function gabung(array $baris): HtmlString
    {
        return new HtmlString(implode('<br>', array_map(e(...), $baris)));
    }
}
