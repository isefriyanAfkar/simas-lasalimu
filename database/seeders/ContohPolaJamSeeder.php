<?php

namespace Database\Seeders;

use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Services\JamPelajaran;
use App\Domains\Academic\Services\PolaJamMingguanService;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Test data for the lesson schedule, taken from the SMAN 1 Lasalimu roster.
 * It is not the school's data. Never in production, never called from
 * DatabaseSeeder; run by hand:
 *
 *     php artisan db:seed --class=ContohPolaJamSeeder
 *
 * Creates the patterns Senin, Reguler and Jumat through PolaJamService
 * (skipping a name that exists), then schedules them through
 * PolaJamMingguanService, each day from the earliest date allowed for that
 * day and pattern (PolaJamMingguanService::tanggalBerlakuTerawal: today's
 * day of the week waits for tomorrow when its pattern has already started):
 * Monday Senin, Tuesday to Thursday and Saturday Reguler, Friday Jumat,
 * Sunday no lessons (no version). A day whose schedule on that date
 * already has the pattern is left alone, so a second run, also after a run
 * that stopped halfway, only completes what is missing. Acts as the first
 * super admin, who is named in the activity log.
 */
class ContohPolaJamSeeder extends Seeder
{
    /**
     * @var array<string, list<array{string, string, string}>> name => [jenis, mulai, selesai]
     */
    private const array POLA = [
        'Senin' => [
            ['upacara', '07:00', '08:00'],
            ['pelajaran', '08:00', '08:45'],
            ['pelajaran', '08:45', '09:30'],
            ['pelajaran', '09:30', '10:15'],
            ['istirahat', '10:15', '10:30'],
            ['pelajaran', '10:30', '11:15'],
            ['pelajaran', '11:15', '12:00'],
            ['pelajaran', '12:00', '12:45'],
            ['pelajaran', '12:45', '13:30'],
            ['apel', '13:30', '13:45'],
        ],
        'Reguler' => [
            ['apel', '07:00', '07:15'],
            ['pelajaran', '07:15', '08:00'],
            ['pelajaran', '08:00', '08:45'],
            ['pelajaran', '08:45', '09:30'],
            ['pelajaran', '09:30', '10:15'],
            ['istirahat', '10:15', '10:30'],
            ['pelajaran', '10:30', '11:15'],
            ['pelajaran', '11:15', '12:00'],
            ['pelajaran', '12:00', '12:45'],
            ['pelajaran', '12:45', '13:30'],
            ['apel', '13:30', '13:45'],
        ],
        'Jumat' => [
            ['apel', '06:45', '07:00'],
            ['pelajaran', '07:00', '07:45'],
            ['pelajaran', '07:45', '08:30'],
            ['pelajaran', '08:30', '09:15'],
            ['istirahat', '09:15', '09:30'],
            ['pelajaran', '09:30', '10:15'],
            ['pelajaran', '10:15', '11:00'],
            ['pelajaran', '11:00', '11:45'],
            ['apel', '11:45', '12:00'],
        ],
    ];

    /**
     * @var array<int, string> day of the week => pattern name
     */
    private const array JADWAL = [
        1 => 'Senin',
        2 => 'Reguler',
        3 => 'Reguler',
        4 => 'Reguler',
        5 => 'Jumat',
        6 => 'Reguler',
    ];

    public function run(PolaJamService $polaJamService, PolaJamMingguanService $mingguanService, JamPelajaran $jamPelajaran): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Seeder contoh pola jam tidak boleh dijalankan di production.');
        }

        $pelaku = User::role(Peran::SuperAdmin->value)->orderBy('id')->first()
            ?? throw new RuntimeException('Buat akun super admin dulu (php artisan simas:buat-super-admin).');

        $pola = [];

        foreach (self::POLA as $nama => $slot) {
            $pola[$nama] = PolaJam::query()->where('nama', $nama)->first()
                ?? $polaJamService->buat($pelaku, ['nama' => $nama, 'slot' => array_map(
                    fn (array $isi): array => ['jenis' => $isi[0], 'mulai' => $isi[1], 'selesai' => $isi[2]],
                    $slot,
                )]);
        }

        foreach (self::JADWAL as $nomor => $nama) {
            $berlakuMulai = $mingguanService->tanggalBerlakuTerawal(Hari::from($nomor), $pola[$nama]);

            if ($jamPelajaran->versiMingguan(Hari::from($nomor), $berlakuMulai)?->pola_jam_id === $pola[$nama]->getKey()) {
                continue;
            }

            $mingguanService->ubah($pelaku, ['hari' => $nomor, 'berlaku_mulai' => $berlakuMulai, 'pola_jam_id' => $pola[$nama]->getKey()]);
            $this->command?->info(Hari::from($nomor)->label().": {$nama} mulai {$berlakuMulai}.");
        }

        $this->command?->info('Pola jam contoh siap.');
    }
}
