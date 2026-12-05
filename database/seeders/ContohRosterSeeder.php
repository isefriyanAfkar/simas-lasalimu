<?php

namespace Database\Seeders;

use App\Domains\Academic\Enums\JenisMapel;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Services\AktivitasAkademik;
use App\Domains\Academic\Services\JamPelajaran;
use App\Domains\Academic\Services\KelompokMapelPilihanService;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PenugasanGuru;
use App\Domains\Academic\Services\PenugasanMengajarService;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Academic\Services\RosterService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\JenisPtk;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Data uji (bukan data sekolah) untuk roster pelajaran semester aktif.
 * Tidak pernah di production dan tidak dipanggil DatabaseSeeder; jalankan
 * sendiri:
 *
 *     php artisan db:seed --class=ContohRosterSeeder
 *
 * Bertindak sebagai super admin pertama, semuanya lewat Service dalam satu
 * transaksi:
 * - memilih 2 guru aktif pertama, 2 mapel aktif bukan pilihan pertama, dan
 *   2 rombel pertama setingkat yang punya siswa aktif;
 * - memakai penugasan yang sudah berjalan untuk setiap rombel dan mapel itu
 *   (dari salah satu dari 2 guru), selain itu menambahnya (2 JP, guru
 *   bersilang antarrombel);
 * - kalau ada mapel pilihan aktif, membuat kelompok "Contoh 1" tanpa batas
 *   dengan satu siswa aktif dari setiap rombel, jadi lintas rombel;
 * - membuat draf, mengisi 2 jam untuk setiap penugasan dan kelompok, satu
 *   isi per jam berurutan mulai Senin jam ke-1 menurut jadwal mingguan,
 *   sehingga tidak ada bentrok, lalu menerbitkannya mulai tanggal paling
 *   awal yang boleh (peringatan JP dikonfirmasi).
 *
 * Kalau semester aktif sudah punya roster terbit, tidak ada yang dibuat;
 * kalau sudah punya draf, seeder berhenti. Prasyarat yang tidak ada
 * menghentikan seeder dengan pesan yang jelas.
 */
class ContohRosterSeeder extends Seeder
{
    private const int JAM_PER_ISI = 2;

    private const string NAMA_KELOMPOK = 'Contoh 1';

    public function run(
        PeriodeAkademik $periode,
        RosterService $rosterService,
        PenugasanGuru $penugasanGuru,
        PenugasanMengajarService $penugasanService,
        KelompokMapelPilihanService $kelompokService,
        RombelSiswa $rombelSiswa,
        JamPelajaran $jamPelajaran,
    ): void {
        if (app()->isProduction()) {
            throw new RuntimeException('Seeder contoh roster tidak boleh dijalankan di production.');
        }

        $pelaku = User::role(Peran::SuperAdmin->value)->orderBy('id')->first()
            ?? throw new RuntimeException('Buat akun super admin dulu (php artisan simas:buat-super-admin).');
        $semester = $periode->semesterAktif()
            ?? throw new RuntimeException('Belum ada semester aktif. Aktifkan tahun ajaran dulu.');
        $label = AktivitasAkademik::label($semester);

        if ($rosterService->bisaSalin($semester)) {
            $this->command?->info("Semester {$label} sudah punya roster terbit; tidak ada yang dibuat.");

            return;
        }

        if (! $rosterService->bisaBuatDraf($semester)) {
            throw new RuntimeException("Semester {$label} sudah punya draf roster. Hapus drafnya di halaman Roster Pelajaran, lalu jalankan lagi.");
        }

        $guru = Ptk::query()->where('jenis_ptk', JenisPtk::Guru->value)->where('status', StatusPtk::Aktif->value)->orderBy('id')->limit(2)->get()->all();

        if (count($guru) < 2) {
            throw new RuntimeException('Seeder contoh roster butuh paling sedikit 2 guru aktif.');
        }

        $mapel = MataPelajaran::query()->where('status_aktif', true)->where('jenis', '!=', JenisMapel::Pilihan->value)->urutanTampilan()->limit(2)->get()->all();

        if (count($mapel) < 2) {
            throw new RuntimeException('Seeder contoh roster butuh paling sedikit 2 mata pelajaran aktif yang bukan pilihan.');
        }

        $rombel = $this->duaRombel($semester, $rombelSiswa);
        $berlakuMulai = $rosterService->tanggalTerbitTerawal($semester);

        if ($berlakuMulai > $semester->tanggal_selesai->toDateString()) {
            throw new RuntimeException("Semester {$label} sudah tidak bisa mendapat roster baru.");
        }

        $pilihan = MataPelajaran::query()->where('status_aktif', true)->where('jenis', JenisMapel::Pilihan->value)->urutanTampilan()->first();
        $slot = $this->slot($jamPelajaran, $berlakuMulai, (4 + ($pilihan === null ? 0 : 1)) * self::JAM_PER_ISI);

        DB::transaction(function () use ($pelaku, $semester, $guru, $mapel, $rombel, $pilihan, $slot, $berlakuMulai, $rosterService, $penugasanGuru, $penugasanService, $kelompokService, $rombelSiswa): void {
            $isi = [];

            foreach ($rombel as $nomorRombel => $satuRombel) {
                foreach ($mapel as $nomorMapel => $satuMapel) {
                    $isi[] = $this->penugasan($pelaku, $semester, $satuRombel, $satuMapel, $guru[($nomorRombel + $nomorMapel) % 2], $guru, $penugasanGuru, $penugasanService);
                }
            }

            if ($pilihan !== null) {
                $isi[] = $this->kelompok($pelaku, $semester, $rombel, $pilihan, $guru[0], $kelompokService, $rombelSiswa);
            }

            $draf = $rosterService->buatDraf($pelaku, $semester);
            $nomor = 0;

            foreach ($isi as $sumber) {
                for ($jam = 0; $jam < self::JAM_PER_ISI; $jam++) {
                    [$hari, $jamKe] = $slot[$nomor++];
                    $rosterService->aturEntri($pelaku, $draf, $hari, $jamKe, $sumber);
                }
            }

            $rosterService->terbitkan($pelaku, $draf, ['berlaku_mulai' => $berlakuMulai, 'konfirmasi' => true]);
        });

        $this->command?->info("Roster contoh {$label} terbit mulai {$berlakuMulai}.");
    }

    /**
     * Dua rombel pertama (urutan tampilan) dari tingkat pertama yang punya
     * paling sedikit dua rombel bersiswa aktif di tahun ajaran semester itu.
     *
     * @return list<Rombel>
     */
    private function duaRombel(Semester $semester, RombelSiswa $rombelSiswa): array
    {
        $semua = Rombel::query()->where('tahun_ajaran_id', $semester->tahun_ajaran_id)->urutanTampilan()->get();
        $bersiswa = $rombelSiswa->siswaAktifPerRombel($semua->map(fn (Rombel $rombel): int => (int) $rombel->getKey())->all());

        foreach ($semua->filter(fn (Rombel $rombel): bool => isset($bersiswa[(int) $rombel->getKey()]))->groupBy(fn (Rombel $rombel): int => $rombel->tingkat->value) as $setingkat) {
            if ($setingkat->count() >= 2) {
                return [$setingkat[0], $setingkat[1]];
            }
        }

        throw new RuntimeException('Seeder contoh roster butuh 2 rombel setingkat yang punya siswa aktif.');
    }

    /**
     * Slot jam pelajaran satu minggu mulai $berlakuMulai menurut jadwal
     * mingguan, urut hari lalu jam ke-, sebanyak $jumlah.
     *
     * @return list<array{Hari, int}>
     */
    private function slot(JamPelajaran $jamPelajaran, string $berlakuMulai, int $jumlah): array
    {
        $perHari = [];

        foreach ($jamPelajaran->jumlahPelajaranMingguan($berlakuMulai, CarbonImmutable::parse($berlakuMulai)->addDays(6)->toDateString()) as $tanggal => $banyak) {
            $perHari[Hari::dari($tanggal)->value] = $banyak;
        }

        ksort($perHari);
        $slot = [];

        foreach ($perHari as $hari => $banyak) {
            for ($jamKe = 1; $jamKe <= $banyak; $jamKe++) {
                $slot[] = [Hari::from($hari), $jamKe];
            }
        }

        if (count($slot) < $jumlah) {
            throw new RuntimeException('Jadwal jam pelajaran mingguan masih kosong atau kurang. Jalankan dulu: php artisan db:seed --class=ContohPolaJamSeeder');
        }

        return array_slice($slot, 0, $jumlah);
    }

    /**
     * Penugasan berjalan untuk rombel dan mapel itu dari salah satu guru
     * contoh, atau penugasan baru untuk $guru.
     *
     * @param  list<Ptk>  $semuaGuru
     */
    private function penugasan(User $pelaku, Semester $semester, Rombel $rombel, MataPelajaran $mapel, Ptk $guru, array $semuaGuru, PenugasanGuru $penugasanGuru, PenugasanMengajarService $penugasanService): PenugasanMengajar
    {
        foreach ($semuaGuru as $satuGuru) {
            $ada = $penugasanGuru->penugasanSemesterAktif($satuGuru)
                ->first(fn (PenugasanMengajar $penugasan): bool => $penugasan->rombel_id === (int) $rombel->getKey() && $penugasan->mata_pelajaran_id === (int) $mapel->getKey());

            if ($ada !== null) {
                return $ada;
            }
        }

        return $penugasanService->tambah($pelaku, [
            'semester_id' => (int) $semester->getKey(),
            'rombel_id' => (int) $rombel->getKey(),
            'mata_pelajaran_id' => (int) $mapel->getKey(),
            'ptk_id' => (int) $guru->getKey(),
            'jp' => self::JAM_PER_ISI,
            'konfirmasi' => true,
        ]);
    }

    /**
     * Kelompok "Contoh 1" milik $guru, atau kelompok baru tanpa batas, dengan
     * satu siswa aktif dari setiap rombel. Siswa yang tidak bisa masuk
     * (misalnya sudah di kelompok lain mapel itu) dilewati.
     *
     * @param  list<Rombel>  $rombel
     */
    private function kelompok(User $pelaku, Semester $semester, array $rombel, MataPelajaran $mapel, Ptk $guru, KelompokMapelPilihanService $kelompokService, RombelSiswa $rombelSiswa): KelompokMapelPilihan
    {
        $kelompok = app(PenugasanGuru::class)->kelompokSemesterAktif($guru)
            ->first(fn (KelompokMapelPilihan $satu): bool => $satu->nama === self::NAMA_KELOMPOK && $satu->mata_pelajaran_id === (int) $mapel->getKey());

        $kelompok ??= $kelompokService->buat($pelaku, [
            'semester_id' => (int) $semester->getKey(),
            'tingkat' => $rombel[0]->tingkat->value,
            'mata_pelajaran_id' => (int) $mapel->getKey(),
            'nama' => self::NAMA_KELOMPOK,
            'ptk_id' => (int) $guru->getKey(),
            'jp' => self::JAM_PER_ISI,
            'kapasitas' => null,
        ]);

        $anggota = app(PenugasanGuru::class)->anggotaKelompok($kelompok)->map(fn (Siswa $siswa): int => (int) $siswa->getKey())->all();

        foreach ($rombel as $satuRombel) {
            foreach ($rombelSiswa->anggota($satuRombel)->filter(fn (Siswa $siswa): bool => $siswa->status === StatusSiswa::Aktif) as $siswa) {
                if (in_array((int) $siswa->getKey(), $anggota, true)) {
                    break;
                }

                try {
                    $kelompokService->tambahAnggota($pelaku, $kelompok, $siswa, true);

                    break;
                } catch (PelanggaranAturanAkademik|ValidationException) {
                    continue;
                }
            }
        }

        return $kelompok;
    }
}
