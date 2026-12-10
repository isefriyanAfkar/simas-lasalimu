<?php

namespace App\Domains\Attendance\Models;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Policies\WaktuPresensiPolicy;
use App\Domains\Foundation\Enums\Hari;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

/**
 * Satu versi waktu presensi satu kelompok pada satu hari dalam pekan,
 * berlaku mulai berlaku_mulai (null: sejak awal; 14 versi pertama berasal
 * dari migration-nya). Hanya ditulis lewat WaktuPresensiService. Versi
 * bertanggal sebelum hari ini tidak pernah diubah atau dihapus. Versi
 * bertanggal hari ini masih boleh diubah selama hari ini masih tanggal
 * paling awal yang diterima ubah (JadwalPresensi::tanggalBerlakuTerawalUntuk),
 * dan dibatalkan sebelum presensi kelompok itu dibuka
 * (JadwalPresensi::bolehDibatalkan); versi bertanggal sesudah hari ini
 * (Terjadwal) boleh diubah, atau dihapus dengan batalkan. Versi yang
 * berlaku pada suatu tanggal dibaca lewat JadwalPresensi. Jam berupa teks
 * "HH:MM:SS" menurut jam sekolah; pada hari yang bukan hari sekolah semua
 * jam null.
 *
 * @property KelompokPresensi $kelompok
 * @property Hari $hari
 * @property CarbonInterface|null $berlaku_mulai
 * @property bool $hari_sekolah
 * @property string|null $mulai_masuk
 * @property string|null $batas_masuk
 * @property string|null $mulai_pulang
 * @property string|null $batas_pulang
 */
#[Table('waktu_presensi')]
#[Fillable(['kelompok', 'hari', 'berlaku_mulai', 'hari_sekolah', 'mulai_masuk', 'batas_masuk', 'mulai_pulang', 'batas_pulang'])]
#[UsePolicy(WaktuPresensiPolicy::class)]
class WaktuPresensi extends Model
{
    use LabelPresensiDiLog, LogsActivity;

    /**
     * "Waktu presensi Siswa, Senin, mulai 2026-12-07" (or "sejak awal").
     */
    public function labelLog(): string
    {
        $mulai = $this->berlaku_mulai === null ? 'sejak awal' : "mulai {$this->berlaku_mulai->toDateString()}";

        return "Waktu presensi {$this->kelompok->label()}, {$this->hari->label()}, {$mulai}";
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->useLogName('presensi')
            ->logOnly(['berlaku_mulai', 'hari_sekolah', 'mulai_masuk', 'batas_masuk', 'mulai_pulang', 'batas_pulang'])
            ->logOnlyDirty()
            ->dontLogEmptyChanges()
            ->setDescriptionForEvent(fn (string $eventName): string => match ($eventName) {
                'created' => 'Waktu presensi baru dijadwalkan',
                'updated' => 'Waktu presensi diubah',
                'deleted' => 'Jadwal waktu presensi dibatalkan',
                default => "Waktu presensi {$eventName}",
            });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kelompok' => KelompokPresensi::class,
            'hari' => Hari::class,
            'berlaku_mulai' => 'date:Y-m-d',
            'hari_sekolah' => 'boolean',
        ];
    }
}
