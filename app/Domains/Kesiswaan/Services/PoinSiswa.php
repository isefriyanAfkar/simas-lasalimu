<?php

namespace App\Domains\Kesiswaan\Services;

use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Academic\Services\WaliKelasService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\RingkasanPoin;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\People\Models\Siswa;
use Illuminate\Support\Collection;

/**
 * Satu-satunya pembaca catatan_poin, ringkasan_poin, dan tindak_lanjut_poin
 * untuk tampilan (daftar, profil, rekap, dasbor, PDF, ekspor). Menulis tetap
 * hanya lewat PoinService dan TahapanPoin. Hanya membaca; tidak melempar
 * exception untuk penonton yang tidak berhak: bolehMelihat mengembalikan
 * false, ringkasan null, dan catatan serta tindakLanjut koleksi kosong.
 *
 * Penonton adalah User. Peran Kesiswaan dibaca dari PTK-nya lewat
 * PetugasKesiswaan; akun tanpa PTK (siswa, wali murid, super admin tanpa
 * PTK) tidak pernah BK, kepala sekolah, Pembina, maupun wali kelas.
 *
 * Aturan hak (rahasia = catatan_poin.rahasia true):
 * - BK dan kepala sekolah: semua siswa, semua baris termasuk rahasia, total
 *   penuh, dan tahap. Hak ini berlaku juga untuk akun super admin atau
 *   operator yang PTK-nya BK atau kepala sekolah.
 * - Wali kelas: hanya siswa yang rombelnya di tahun ajaran aktif termasuk
 *   rombel yang ia walikan. Baris rahasia tidak dikembalikan, tetapi total
 *   penuh (termasuk poin rahasia) dan tahap tetap, karena dibaca dari
 *   ringkasan_poin. Keputusan: wali kelas melihat baris untuk siswa yang
 *   SEKARANG ada di rombelnya, termasuk baris yang dicatat saat siswa masih
 *   di rombel lain; hak dinilai dari rombel siswa sekarang, bukan dari
 *   catatan_poin.rombel_id.
 * - Super admin dan operator (peran Spatie): semua siswa, tanpa baris
 *   rahasia, total penuh dan tahap. Hak ini sengaja tidak lewat Gate::before
 *   maupun izin; rahasia tidak pernah dibuka karena peran.
 * - Pembina Kesiswaan: sama dengan operator (semua siswa, tanpa baris
 *   rahasia). Keputusan SEMENTARA koordinator; mudah diubah di satu tempat
 *   (bolehMelihat).
 * - Guru biasa dan semua akun lain: tidak boleh melihat siswa itu.
 *
 * Tindak lanjut (tindak_lanjut_poin) tidak memuat rincian pelanggaran
 * (hanya tahap, total, status, dan penanganan), jadi siapa pun yang boleh
 * melihat siswa, termasuk wali kelas, boleh melihatnya.
 */
class PoinSiswa
{
    public function __construct(
        private PetugasKesiswaan $petugasKesiswaan,
        private WaliKelasService $waliKelasService,
        private RombelSiswa $rombelSiswa,
        private PeriodeAkademik $periodeAkademik,
    ) {}

    /**
     * Apakah penonton boleh melihat poin siswa itu.
     */
    public function bolehMelihat(User $penonton, Siswa $siswa): bool
    {
        if ($this->bolehMelihatRahasia($penonton)) {
            return true;
        }

        if ($penonton->hasAnyRole([Peran::SuperAdmin->value, Peran::Operator->value])) {
            return true;
        }

        $ptk = $penonton->ptk;

        if ($ptk === null) {
            return false;
        }

        if ($this->petugasKesiswaan->adalahPembina($ptk)) {
            return true;
        }

        return $this->mewalikanRombelSiswa($penonton, $siswa);
    }

    /**
     * Apakah penonton boleh melihat baris rahasia: hanya BK dan kepala
     * sekolah, lewat PTK-nya. Peran super admin atau operator tidak
     * membukanya.
     */
    public function bolehMelihatRahasia(User $penonton): bool
    {
        $ptk = $penonton->ptk;

        return $ptk !== null && $this->petugasKesiswaan->bolehMelihatRahasia($ptk);
    }

    /**
     * Total dan tahap siswa di tahun ajaran itu (default tahun ajaran
     * aktif), atau null kalau penonton tidak boleh melihat siswa itu. Nol
     * dan tahap null kalau belum ada baris ringkasan.
     *
     * @return array{total_pelanggaran: int, total_prestasi: int, tahap: TahapPoin|null}|null
     */
    public function ringkasan(User $penonton, Siswa $siswa, ?TahunAjaran $tahunAjaran = null): ?array
    {
        if (! $this->bolehMelihat($penonton, $siswa)) {
            return null;
        }

        $tahunAjaranId = $this->tahunAjaranId($tahunAjaran);
        $ringkasan = $tahunAjaranId === null ? null : RingkasanPoin::query()
            ->where('siswa_id', $siswa->getKey())
            ->where('tahun_ajaran_id', $tahunAjaranId)
            ->first();

        return [
            'total_pelanggaran' => $ringkasan->total_pelanggaran ?? 0,
            'total_prestasi' => $ringkasan->total_prestasi ?? 0,
            'tahap' => $ringkasan?->tahap,
        ];
    }

    /**
     * Catatan siswa di tahun ajaran itu (default aktif), yang aktif dan yang
     * dibatalkan (tandai lewat CatatanPoin::dibatalkan()), terbaru dulu.
     * Baris rahasia hanya untuk yang boleh melihat rahasia. Relasi aturan
     * dan kategorinya dimuat. Kosong kalau penonton tidak berhak.
     *
     * @return Collection<int, CatatanPoin>
     */
    public function catatan(User $penonton, Siswa $siswa, ?TahunAjaran $tahunAjaran = null): Collection
    {
        $tahunAjaranId = $this->tahunAjaranId($tahunAjaran);

        if ($tahunAjaranId === null || ! $this->bolehMelihat($penonton, $siswa)) {
            return new Collection;
        }

        return CatatanPoin::query()
            ->with('aturan.kategori')
            ->where('siswa_id', $siswa->getKey())
            ->where('tahun_ajaran_id', $tahunAjaranId)
            ->when(! $this->bolehMelihatRahasia($penonton), fn ($query) => $query->where('rahasia', false))
            ->orderByDesc('tanggal')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Tindak lanjut tahap siswa di tahun ajaran itu (default aktif), terbaru
     * dulu. Mengikuti bolehMelihat.
     *
     * @return Collection<int, TindakLanjutPoin>
     */
    public function tindakLanjut(User $penonton, Siswa $siswa, ?TahunAjaran $tahunAjaran = null): Collection
    {
        $tahunAjaranId = $this->tahunAjaranId($tahunAjaran);

        if ($tahunAjaranId === null || ! $this->bolehMelihat($penonton, $siswa)) {
            return new Collection;
        }

        return TindakLanjutPoin::query()
            ->where('siswa_id', $siswa->getKey())
            ->where('tahun_ajaran_id', $tahunAjaranId)
            ->orderByDesc('tercapai_pada')
            ->orderByDesc('id')
            ->get();
    }

    private function tahunAjaranId(?TahunAjaran $tahunAjaran): ?int
    {
        $tahunAjaran ??= $this->periodeAkademik->tahunAjaranAktif();

        return $tahunAjaran === null ? null : (int) $tahunAjaran->getKey();
    }

    /**
     * Apakah rombel siswa di tahun ajaran aktif termasuk rombel yang
     * diwalikan penonton.
     */
    private function mewalikanRombelSiswa(User $penonton, Siswa $siswa): bool
    {
        $ptk = $penonton->ptk;
        $rombelSiswa = $ptk === null ? null : $this->rombelSiswa->rombelTahunAjaranAktif($siswa);

        if ($ptk === null || $rombelSiswa === null) {
            return false;
        }

        foreach ($this->waliKelasService->rombelDiwalikan($ptk) as $rombel) {
            if ($rombel->getKey() === $rombelSiswa->getKey()) {
                return true;
            }
        }

        return false;
    }
}
