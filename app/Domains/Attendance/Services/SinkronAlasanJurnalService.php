<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\AksiPresensi;
use App\Domains\Attendance\Enums\AlasanTidakTerlaksana;
use App\Domains\Attendance\Enums\AsalAlasanJurnal;
use App\Domains\Attendance\Enums\StatusPertemuan;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Sinkron satu arah: presensi harian PTK → alasan blok tidak terisi.
 *
 * Hanya status Sakit (alasan sakit), Izin (alasan lainnya), dan Dinas Luar
 * (alasan dinas) yang memicu alasan otomatis; keterangan presensi izin dan
 * dinas luar ikut menjadi keterangan alasan. Alasan yang
 * diisi manual (asal_alasan = null dengan alasan != null) tidak pernah
 * ditimpa. Sinkron hanya berlaku selama semester tanggal itu belum berakhir.
 *
 * Dipanggil dari:
 * - PenutupanJurnalService setelah baris tidak_terisi dibuat
 * - PresensiGerbangService::catatManual dan koreksi (PTK)
 */
class SinkronAlasanJurnalService
{
    public function __construct(
        private readonly WaktuSekolah $waktuSekolah,
        private readonly PresensiGerbang $presensiGerbang,
    ) {}

    /**
     * Sinkronkan alasan untuk satu PTK pada satu tanggal, berdasarkan status
     * presensinya. Dipanggil di dalam transaksi yang sudah ada.
     *
     * @param  User|null  $pelaku  null saat dipanggil penutupan jurnal (sistem)
     */
    public function sinkronPtk(?User $pelaku, int $ptkId, string $tanggal, StatusPresensi $status, ?string $keterangan): void
    {
        $pemetaan = $this->petakan($status, $keterangan);

        if ($pemetaan !== null) {
            $this->isiAlasanOtomatis($pelaku, $ptkId, $tanggal, $pemetaan['alasan'], $pemetaan['keterangan']);
        } else {
            $this->hapusAlasanOtomatis($pelaku, $ptkId, $tanggal);
        }
    }

    /**
     * Sinkronkan semua PTK yang punya blok tidak terisi pada tanggal ini.
     * Dipanggil oleh PenutupanJurnalService setelah baris tidak_terisi dibuat.
     */
    public function sinkronTanggal(string $tanggal): void
    {
        $ptkIds = PertemuanKelas::query()
            ->where('tanggal', $tanggal)
            ->where('status', StatusPertemuan::TidakTerisi->value)
            ->pluck('ptk_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        foreach ($this->presensiGerbang->statusPtkPada($tanggal, $ptkIds) as $ptkId => $presensi) {
            $pemetaan = $this->petakan($presensi['status'], $presensi['keterangan']);

            if ($pemetaan !== null) {
                $this->isiAlasanOtomatis(null, $ptkId, $tanggal, $pemetaan['alasan'], $pemetaan['keterangan']);
            }
        }
    }

    /**
     * @return array{alasan: AlasanTidakTerlaksana, keterangan: string|null}|null
     *                                                                            null berarti alasan otomatis harus dihapus (status tidak dipetakan)
     */
    private function petakan(StatusPresensi $status, ?string $keterangan): ?array
    {
        return match ($status) {
            StatusPresensi::Sakit => ['alasan' => AlasanTidakTerlaksana::Sakit, 'keterangan' => null],
            StatusPresensi::Izin => ['alasan' => AlasanTidakTerlaksana::Lainnya, 'keterangan' => $keterangan ?: null],
            StatusPresensi::DinasLuar => ['alasan' => AlasanTidakTerlaksana::Dinas, 'keterangan' => $keterangan ?: null],
            default => null,
        };
    }

    private function isiAlasanOtomatis(?User $pelaku, int $ptkId, string $tanggal, AlasanTidakTerlaksana $alasan, ?string $keterangan): void
    {
        $baris = PertemuanKelas::query()
            ->where('ptk_id', $ptkId)
            ->where('tanggal', $tanggal)
            ->where('status', StatusPertemuan::TidakTerisi->value)
            ->where(fn (Builder $q) => $q->whereNull('alasan')->orWhere('asal_alasan', AsalAlasanJurnal::PresensiPtk->value))
            ->whereIn('semester_id', $this->semesterBelumBerakhirIds())
            ->lockForUpdate()
            ->get();

        foreach ($baris as $satu) {
            $lama = ['alasan' => $satu->alasan?->value, 'asal_alasan' => $satu->asal_alasan?->value];
            $satu->update([
                'alasan' => $alasan,
                'keterangan_alasan' => $keterangan,
                'asal_alasan' => AsalAlasanJurnal::PresensiPtk,
            ]);

            activity('presensi')
                ->causedBy($pelaku)
                ->performedOn($satu)
                ->event(AksiPresensi::AlasanJurnalOtomatisDisetel->value)
                ->withChanges(['attributes' => ['alasan' => $alasan->value, 'asal_alasan' => AsalAlasanJurnal::PresensiPtk->value], 'old' => $lama])
                ->withProperties(['tanggal' => $tanggal, 'pertemuan' => $satu->label().' · '.$satu->jam()])
                ->log(AksiPresensi::AlasanJurnalOtomatisDisetel->label());
        }
    }

    private function hapusAlasanOtomatis(?User $pelaku, int $ptkId, string $tanggal): void
    {
        $baris = PertemuanKelas::query()
            ->where('ptk_id', $ptkId)
            ->where('tanggal', $tanggal)
            ->where('status', StatusPertemuan::TidakTerisi->value)
            ->where('asal_alasan', AsalAlasanJurnal::PresensiPtk->value)
            ->whereIn('semester_id', $this->semesterBelumBerakhirIds())
            ->lockForUpdate()
            ->get();

        foreach ($baris as $satu) {
            $satu->update([
                'alasan' => null,
                'keterangan_alasan' => null,
                'asal_alasan' => null,
            ]);

            activity('presensi')
                ->causedBy($pelaku)
                ->performedOn($satu)
                ->event(AksiPresensi::AlasanJurnalOtomatisDihapus->value)
                ->withChanges(['attributes' => ['alasan' => null, 'asal_alasan' => null], 'old' => ['alasan' => AsalAlasanJurnal::PresensiPtk->value]])
                ->withProperties(['tanggal' => $tanggal, 'pertemuan' => $satu->label().' · '.$satu->jam()])
                ->log(AksiPresensi::AlasanJurnalOtomatisDihapus->label());
        }
    }

    /**
     * Id semester yang belum berakhir pada hari ini (tanggal selesainya belum
     * lewat), bukan hanya semester berstatus aktif: pertemuan di semester
     * yang sudah berganti tetapi belum berakhir tetap boleh disinkronkan.
     */
    private function semesterBelumBerakhirIds(): \Illuminate\Database\Query\Builder
    {
        return DB::table('semester')
            ->where('tanggal_selesai', '>=', $this->waktuSekolah->hariIni())
            ->select('id');
    }
}
