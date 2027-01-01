<?php

namespace App\Filament\Support;

use App\Domains\Attendance\Enums\StatusPermohonanHari;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Models\PermohonanPresensiHari;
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
     * Baris-baris teks sebagai HTML aman untuk isi notifikasi dan dialog.
     *
     * @param  list<string>  $baris
     */
    public static function gabung(array $baris): HtmlString
    {
        return new HtmlString(implode('<br>', array_map(e(...), $baris)));
    }
}
