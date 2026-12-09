<?php

namespace App\Domains\Attendance\Policies;

use App\Domains\Academic\Enums\LayananMapel;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Services\PenugasanGuru;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Academic\Services\WaliKelasService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Models\Ptk;

/**
 * Siapa boleh melihat rekap presensi kelas di panel guru. Hak ini
 * diturunkan dari data, tanpa izin Shield yang diberikan tangan, dan
 * didaftarkan sebagai gate di AppServiceProvider:
 * - wali kelas: rombel yang ia walikan sekarang (WaliKelasService::
 *   rombelDiwalikan), lengkap, ditambah kehadiran gerbang satu semester
 *   rombel itu; wali yang sudah diakhiri tidak melihat apa pun;
 * - kepala sekolah (PengaturanSekolah::kepala_sekolah_ptk_id): semua
 *   rombel, lengkap, ditambah jam tidak terisi per guru;
 * - guru BK (punya penugasan semester aktif dengan mapel berlayanan BK,
 *   lewat PenugasanGuru::penugasanSemesterAktif): semua rombel, tetapi
 *   hanya alpa dan bolos;
 * - selain itu ditolak. Hak yang dirangkap digabung: wali kelas yang juga
 *   guru BK melihat rombelnya lengkap dan rombel lain hanya alpa dan bolos.
 * Akun tanpa PTK tidak punya hak apa pun di sini.
 */
class RekapPresensiKelasPolicy
{
    public function __construct(
        private WaliKelasService $waliKelasService,
        private PenugasanGuru $penugasanGuru,
        private RombelSiswa $rombelSiswa,
        private PengaturanSekolah $pengaturanSekolah,
    ) {}

    /**
     * Boleh membuka halaman Rekap.
     */
    public function lihat(User $user): bool
    {
        return $this->lihatSemuaRombel($user) || $this->idRombelDiwalikan($user) !== [];
    }

    /**
     * Boleh melihat rombel itu, lengkap atau hanya alpa dan bolos.
     */
    public function lihatRombel(User $user, Rombel $rombel): bool
    {
        return $this->lihatSemuaRombel($user) || $this->mewalikan($user, $rombel);
    }

    /**
     * Boleh melihat semua status kehadiran dan daftar pertemuan rombel itu,
     * bukan hanya alpa dan bolos.
     */
    public function lihatLengkap(User $user, Rombel $rombel): bool
    {
        return $this->kepalaSekolah($user) || $this->mewalikan($user, $rombel);
    }

    /**
     * Boleh melihat ringkasan semua rombel sekaligus.
     */
    public function lihatSemuaRombel(User $user): bool
    {
        return $this->kepalaSekolah($user) || $this->guruBk($user);
    }

    /**
     * Boleh melihat jam tidak terisi per guru.
     */
    public function lihatJamTidakTerisi(User $user): bool
    {
        return $this->kepalaSekolah($user);
    }

    /**
     * Boleh melihat kehadiran gerbang satu semester rombel itu.
     */
    public function lihatGerbangSemester(User $user, Rombel $rombel): bool
    {
        return $this->mewalikan($user, $rombel);
    }

    /**
     * Rombel yang boleh dipilih di halaman Rekap, id => nama, urut
     * tampilan.
     *
     * @return array<int, string>
     */
    public function pilihanRombel(User $user): array
    {
        if ($this->lihatSemuaRombel($user)) {
            return $this->rombelSiswa->opsiRombelTahunAjaranAktif();
        }

        $pilihan = [];

        foreach ($this->rombelDiwalikan($user) as $rombel) {
            $pilihan[(int) $rombel->getKey()] = $rombel->nama;
        }

        return $pilihan;
    }

    private function ptk(User $user): ?Ptk
    {
        return $user->ptk;
    }

    private function kepalaSekolah(User $user): bool
    {
        $ptk = $this->ptk($user);

        return $ptk !== null && $this->pengaturanSekolah->kepala_sekolah_ptk_id === (int) $ptk->getKey();
    }

    private function guruBk(User $user): bool
    {
        $ptk = $this->ptk($user);

        return $ptk !== null && $this->penugasanGuru->penugasanSemesterAktif($ptk)->contains(
            fn (PenugasanMengajar $penugasan): bool => $penugasan->mataPelajaran->layanan === LayananMapel::Bk,
        );
    }

    private function mewalikan(User $user, Rombel $rombel): bool
    {
        return in_array((int) $rombel->getKey(), $this->idRombelDiwalikan($user), true);
    }

    /**
     * @return list<Rombel>
     */
    private function rombelDiwalikan(User $user): array
    {
        $ptk = $this->ptk($user);

        return $ptk === null ? [] : $this->waliKelasService->rombelDiwalikan($ptk);
    }

    /**
     * @return list<int>
     */
    private function idRombelDiwalikan(User $user): array
    {
        return array_map(fn (Rombel $rombel): int => (int) $rombel->getKey(), $this->rombelDiwalikan($user));
    }
}
