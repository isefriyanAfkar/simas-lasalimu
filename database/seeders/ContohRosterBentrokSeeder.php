<?php

namespace Database\Seeders;

use App\Domains\Academic\Enums\JenisMapel;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\AktivitasAkademik;
use App\Domains\Academic\Services\JamPelajaran;
use App\Domains\Academic\Services\KelompokMapelPilihanService;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PenugasanGuru;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Academic\Services\PilihanSel;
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
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Data uji untuk mencoba galat Terbitkan di halaman Roster Pelajaran: draf
 * salinan roster terbit terakhir semester aktif dengan satu siswa bentrok.
 * Tidak pernah di production dan tidak dipanggil DatabaseSeeder; jalankan
 * sesudah ContohRosterSeeder:
 *
 *     php artisan db:seed --class=ContohRosterBentrokSeeder
 *
 * Mengisi jam roster menolak bentrok, jadi bentrok dibuat seperti yang bisa
 * terjadi di sekolah, lewat Service dalam satu transaksi, sebagai super
 * admin pertama:
 * - kelompok "Contoh Bentrok" (mapel pilihan aktif pertama, guru aktif
 *   pertama, 1 JP, tanpa batas) untuk tingkat rombel bersiswa pertama;
 * - kelompok itu dijadwalkan, selagi masih kosong, pada jam pertama (urut
 *   hari lalu jam ke-, jadwal mingguan pada tanggal terbit paling awal) yang
 *   sudah berisi pelajaran salah satu rombel bersiswa tingkat itu dan tempat
 *   kelompok itu tersedia menurut RosterService::pilihanSel;
 * - lalu siswa aktif pertama rombel itu yang bisa masuk ditambahkan ke
 *   kelompok (bentrok roster dikonfirmasi).
 *
 * Kalau semester aktif sudah punya draf, tidak ada yang dibuat. Kalau
 * kelompok "Contoh Bentrok" dari percobaan sebelumnya masih punya anggota,
 * seeder berhenti dengan pesan.
 */
class ContohRosterBentrokSeeder extends Seeder
{
    private const string NAMA_KELOMPOK = 'Contoh Bentrok';

    public function run(
        PeriodeAkademik $periode,
        RosterService $rosterService,
        PenugasanGuru $penugasanGuru,
        KelompokMapelPilihanService $kelompokService,
        RombelSiswa $rombelSiswa,
        JamPelajaran $jamPelajaran,
    ): void {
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

        $mapel = MataPelajaran::query()->where('status_aktif', true)->where('jenis', JenisMapel::Pilihan->value)->urutanTampilan()->first()
            ?? throw new RuntimeException('Seeder contoh roster bentrok butuh paling sedikit 1 mata pelajaran pilihan aktif.');
        $guru = Ptk::query()->where('jenis_ptk', JenisPtk::Guru->value)->where('status', StatusPtk::Aktif->value)->orderBy('id')->first()
            ?? throw new RuntimeException('Seeder contoh roster bentrok butuh paling sedikit 1 guru aktif.');
        $rombel = $this->rombelSetingkat($semester, $rombelSiswa);
        $tanggal = $rosterService->tanggalTerbitTerawal($semester);

        $hasil = DB::transaction(function () use ($pelaku, $semester, $mapel, $guru, $rombel, $tanggal, $rosterService, $penugasanGuru, $kelompokService, $rombelSiswa, $jamPelajaran): array {
            $kelompok = $this->kelompok($pelaku, $semester, $rombel[0], $mapel, $guru, $penugasanGuru, $kelompokService);
            $draf = $rosterService->buatDraf($pelaku, $semester, salin: true);
            [$hari, $jamKe, $rombelBentrok] = $this->jamBentrok($draf, $kelompok, $rombel, $tanggal, $rosterService, $jamPelajaran);

            $rosterService->aturEntri($pelaku, $draf, $hari, $jamKe, $kelompok);
            $this->tambahSiswa($pelaku, $kelompok, $rombelBentrok, $kelompokService, $rombelSiswa);

            return [$hari, $jamKe];
        });

        $this->command?->info("Draf roster {$label} dengan siswa bentrok di {$hasil[0]->label()} jam ke-{$hasil[1]} dibuat. Coba Terbitkan di halaman Roster Pelajaran.");
    }

    /**
     * Rombel bersiswa aktif dari tingkat rombel bersiswa pertama (urutan
     * tampilan) di tahun ajaran semester itu.
     *
     * @return non-empty-list<Rombel>
     */
    private function rombelSetingkat(Semester $semester, RombelSiswa $rombelSiswa): array
    {
        $semua = Rombel::query()->where('tahun_ajaran_id', $semester->tahun_ajaran_id)->urutanTampilan()->get();
        $bersiswa = $rombelSiswa->siswaAktifPerRombel($semua->map(fn (Rombel $rombel): int => (int) $rombel->getKey())->all());
        $rombel = $semua->filter(fn (Rombel $satu): bool => isset($bersiswa[(int) $satu->getKey()]))->values();
        $pertama = $rombel->first() ?? throw new RuntimeException('Seeder contoh roster bentrok butuh rombel yang punya siswa aktif.');

        return $rombel->filter(fn (Rombel $satu): bool => $satu->tingkat === $pertama->tingkat)->values()->all();
    }

    /**
     * Kelompok "Contoh Bentrok" milik $guru, atau kelompok baru. Kelompok
     * lama yang masih punya anggota tidak bisa dijadwalkan pada jam
     * rombelnya, jadi seeder berhenti.
     */
    private function kelompok(User $pelaku, Semester $semester, Rombel $rombel, MataPelajaran $mapel, Ptk $guru, PenugasanGuru $penugasanGuru, KelompokMapelPilihanService $kelompokService): KelompokMapelPilihan
    {
        $kelompok = $penugasanGuru->kelompokSemesterAktif($guru)
            ->first(fn (KelompokMapelPilihan $satu): bool => $satu->nama === self::NAMA_KELOMPOK && $satu->mata_pelajaran_id === (int) $mapel->getKey());

        if ($kelompok !== null && $penugasanGuru->anggotaKelompok($kelompok)->isNotEmpty()) {
            throw new RuntimeException('Kelompok "'.self::NAMA_KELOMPOK.'" dari percobaan sebelumnya masih punya anggota. Keluarkan anggotanya di halaman Kelompok Mapel Pilihan, lalu jalankan lagi.');
        }

        return $kelompok ?? $kelompokService->buat($pelaku, [
            'semester_id' => (int) $semester->getKey(),
            'tingkat' => $rombel->tingkat->value,
            'mata_pelajaran_id' => (int) $mapel->getKey(),
            'nama' => self::NAMA_KELOMPOK,
            'ptk_id' => (int) $guru->getKey(),
            'jp' => 1,
            'kapasitas' => null,
        ]);
    }

    /**
     * Jam pertama yang sudah berisi pelajaran salah satu $rombel dan tempat
     * $kelompok tersedia.
     *
     * @param  non-empty-list<Rombel>  $rombel
     * @return array{Hari, int, Rombel}
     */
    private function jamBentrok(VersiRoster $draf, KelompokMapelPilihan $kelompok, array $rombel, string $tanggal, RosterService $rosterService, JamPelajaran $jamPelajaran): array
    {
        foreach ($jamPelajaran->mingguanPada($tanggal) as $nilaiHari => $hariPelajaran) {
            $hari = Hari::from($nilaiHari);

            for ($jamKe = 1; $jamKe <= $hariPelajaran->jumlahJamPelajaran(); $jamKe++) {
                $kelompokTersedia = collect($rosterService->pilihanSel($draf, $hari, $jamKe, $rombel[0]->tingkat))
                    ->contains(fn (PilihanSel $pilihan): bool => $pilihan->sumber->is($kelompok) && $pilihan->tersedia());

                if (! $kelompokTersedia) {
                    continue;
                }

                foreach ($rombel as $satu) {
                    $berisi = collect($rosterService->pilihanSel($draf, $hari, $jamKe, $satu))
                        ->contains(fn (PilihanSel $pilihan): bool => $pilihan->alasan === [RosterService::SUDAH_ADA]);

                    if ($berisi) {
                        return [$hari, $jamKe, $satu];
                    }
                }
            }
        }

        throw new RuntimeException('Tidak ada jam pelajaran rombel di roster contoh tempat kelompok "'.self::NAMA_KELOMPOK.'" bisa dijadwalkan. Jalankan dulu: php artisan db:seed --class=ContohRosterSeeder');
    }

    /**
     * Menambahkan siswa aktif pertama $rombel yang bisa masuk ke $kelompok.
     * Siswa yang ditolak (misalnya sudah di kelompok lain mapel itu)
     * dilewati.
     */
    private function tambahSiswa(User $pelaku, KelompokMapelPilihan $kelompok, Rombel $rombel, KelompokMapelPilihanService $kelompokService, RombelSiswa $rombelSiswa): void
    {
        foreach ($rombelSiswa->anggota($rombel)->filter(fn (Siswa $siswa): bool => $siswa->status === StatusSiswa::Aktif) as $siswa) {
            try {
                $kelompokService->tambahAnggota($pelaku, $kelompok, $siswa, true);

                return;
            } catch (PelanggaranAturanAkademik|ValidationException) {
                continue;
            }
        }

        throw new RuntimeException("Tidak ada siswa {$rombel->nama} yang bisa masuk kelompok \"".self::NAMA_KELOMPOK.'".');
    }
}
