<?php

namespace Database\Seeders;

use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Services\AktivitasAkademik;
use App\Domains\Academic\Services\JamPelajaran;
use App\Domains\Academic\Services\PenugasanGuru;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Academic\Services\RosterService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\JenisPtk;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Data uji untuk mencoba galat Terbitkan di halaman Roster Pelajaran: draf
 * salinan roster terbit terakhir semester aktif, ditambah satu guru yang
 * mengajar dua rombel pada jam yang sama. Tidak pernah di production dan
 * tidak dipanggil DatabaseSeeder; jalankan sesudah ContohRosterSeeder:
 *
 *     php artisan db:seed --class=ContohRosterBentrokSeeder
 *
 * Lewat RosterService dalam satu transaksi, sebagai super admin pertama:
 * guru aktif pertama yang punya penugasan berjalan di dua rombel berbeda
 * diberi kedua penugasan itu pada jam ke-1 hari pertama yang punya jam
 * pelajaran (penugasan yang sudah ada di jam itu dibiarkan). Kalau semester
 * aktif sudah punya draf, tidak ada yang dibuat.
 */
class ContohRosterBentrokSeeder extends Seeder
{
    public function run(PeriodeAkademik $periode, RosterService $rosterService, PenugasanGuru $penugasanGuru, JamPelajaran $jamPelajaran): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Seeder contoh roster bentrok tidak boleh dijalankan di production.');
        }

        $pelaku = User::role(Peran::SuperAdmin->value)->orderBy('id')->first()
            ?? throw new RuntimeException('Buat akun super admin dulu (php artisan simas:buat-super-admin).');
        $semester = $periode->semesterAktif()
            ?? throw new RuntimeException('Belum ada semester aktif. Aktifkan tahun ajaran dulu.');
        $label = AktivitasAkademik::label($semester);

        if (! $rosterService->bisaSalin($semester)) {
            throw new RuntimeException('Belum ada roster terbit di semester aktif. Jalankan dulu: php artisan db:seed --class=ContohRosterSeeder');
        }

        if (! $rosterService->bisaBuatDraf($semester)) {
            $this->command?->info("Semester {$label} sudah punya draf roster; tidak ada yang dibuat. Hapus drafnya di halaman Roster Pelajaran untuk membuat ulang.");

            return;
        }

        $bentrok = $this->duaPenugasanSatuGuru($penugasanGuru)
            ?? throw new RuntimeException('Tidak ada guru aktif yang mengajar di dua rombel. Jalankan dulu: php artisan db:seed --class=ContohRosterSeeder');
        $hari = $this->hariPertama($jamPelajaran, $rosterService->tanggalTerbitTerawal($semester));

        DB::transaction(function () use ($pelaku, $semester, $bentrok, $hari, $rosterService): void {
            $draf = $rosterService->buatDraf($pelaku, $semester, salin: true);

            foreach ($bentrok as $penugasan) {
                try {
                    $rosterService->aturEntri($pelaku, $draf, $hari, 1, $penugasan);
                } catch (ValidationException) {
                    continue;
                }
            }
        });

        $this->command?->info("Draf roster {$label} dengan guru bentrok di {$hari->label()} jam ke-1 dibuat. Coba Terbitkan di halaman Roster Pelajaran.");
    }

    /**
     * Dua penugasan berjalan guru aktif pertama yang mengajar di dua rombel
     * berbeda, atau null.
     *
     * @return array{PenugasanMengajar, PenugasanMengajar}|null
     */
    private function duaPenugasanSatuGuru(PenugasanGuru $penugasanGuru): ?array
    {
        foreach (Ptk::query()->where('jenis_ptk', JenisPtk::Guru->value)->where('status', StatusPtk::Aktif->value)->orderBy('id')->get() as $guru) {
            $penugasan = $penugasanGuru->penugasanSemesterAktif($guru);
            $pertama = $penugasan->first();
            $lain = $pertama === null ? null : $penugasan->first(fn (PenugasanMengajar $satu): bool => $satu->rombel_id !== $pertama->rombel_id);

            if ($pertama !== null && $lain !== null) {
                return [$pertama, $lain];
            }
        }

        return null;
    }

    /**
     * Hari pertama (Senin dulu) yang punya jam pelajaran dalam seminggu
     * mulai $mulai menurut jadwal mingguan.
     */
    private function hariPertama(JamPelajaran $jamPelajaran, string $mulai): Hari
    {
        $hari = [];

        foreach ($jamPelajaran->jumlahPelajaranMingguan($mulai, CarbonImmutable::parse($mulai)->addDays(6)->toDateString()) as $tanggal => $banyak) {
            if ($banyak > 0) {
                $hari[] = Hari::dari($tanggal)->value;
            }
        }

        if ($hari === []) {
            throw new RuntimeException('Jadwal jam pelajaran mingguan masih kosong. Jalankan dulu: php artisan db:seed --class=ContohPolaJamSeeder');
        }

        return Hari::from(min($hari));
    }
}
