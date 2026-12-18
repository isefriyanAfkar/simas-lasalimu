<?php

namespace App\Domains\Kesiswaan\Services;

use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Academic\Services\WaliKelasService;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Kesiswaan\Enums\JenisPoin;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Enums\TahapPoin;
use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Models\CatatanPoin;
use App\Domains\Kesiswaan\Models\RingkasanPoin;
use App\Domains\Kesiswaan\Models\SkorsingSiswa;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\People\Models\Siswa;
use Illuminate\Database\Eloquent\Builder;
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
 * Wali kelas hanya untuk tahun ajaran AKTIF: kalau tahun ajaran yang diminta
 * bukan tahun ajaran aktif, bolehMelihat false, ringkasan null, dan catatan
 * serta tindakLanjut kosong. Hak penonton lain tidak bergantung pada tahun
 * ajaran.
 *
 * Tindak lanjut (tindak_lanjut_poin) boleh dilihat siapa pun yang boleh
 * melihat siswa, tetapi kolom teks bebas BK hanya untuk penonton yang boleh
 * melihat rahasia (lihat tindakLanjut).
 */
class PoinSiswa
{
    public function __construct(
        private PetugasKesiswaan $petugasKesiswaan,
        private WaliKelasService $waliKelasService,
        private RombelSiswa $rombelSiswa,
        private PeriodeAkademik $periodeAkademik,
        private WaktuSekolah $waktuSekolah,
    ) {}

    /**
     * Apakah penonton boleh melihat poin siswa itu di tahun ajaran itu
     * (default tahun ajaran aktif). Hanya wali kelas yang terikat tahun
     * ajaran: untuk tahun ajaran yang bukan tahun ajaran aktif, hak wali
     * kelas tidak ada. Hak penonton lain tidak bergantung pada tahun ajaran.
     */
    public function bolehMelihat(User $penonton, Siswa $siswa, ?TahunAjaran $tahunAjaran = null): bool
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

        $aktif = $this->periodeAkademik->tahunAjaranAktif();

        if ($tahunAjaran !== null && ($aktif === null || $tahunAjaran->getKey() !== $aktif->getKey())) {
            return false;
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
        if (! $this->bolehMelihat($penonton, $siswa, $tahunAjaran)) {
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

        if ($tahunAjaranId === null || ! $this->bolehMelihat($penonton, $siswa, $tahunAjaran)) {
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
     * Saldo awal yang masih berlaku (belum dibatalkan) milik siswa di tahun
     * ajaran aktif, atau null kalau tidak ada, tidak ada tahun ajaran aktif,
     * atau penonton tidak boleh melihat siswa itu (mengikuti bolehMelihat).
     */
    public function saldoAwalAktif(User $penonton, Siswa $siswa): ?CatatanPoin
    {
        $tahunAjaranId = $this->tahunAjaranId(null);

        if ($tahunAjaranId === null || ! $this->bolehMelihat($penonton, $siswa)) {
            return null;
        }

        return CatatanPoin::query()
            ->where('siswa_id', $siswa->getKey())
            ->where('tahun_ajaran_id', $tahunAjaranId)
            ->whereNull('dibatalkan_pada')
            ->whereHas('aturan', fn (Builder $aturan): Builder => $aturan->where('kode', AturanPoin::KODE_SALDO_AWAL))
            ->first();
    }

    /**
     * Query catatan tahun ajaran aktif (aktif dan dibatalkan, belum
     * diurutkan) untuk tabel layar, dengan aturan hak yang sama seperti
     * catatan(): BK dan kepala sekolah semua baris; super admin, operator,
     * dan Pembina semua siswa tanpa baris rahasia; wali kelas hanya siswa
     * yang sekarang ada di rombel yang ia walikan, tanpa baris rahasia;
     * penonton lain atau tanpa tahun ajaran aktif tidak mendapat baris
     * (whereRaw 0 = 1). $jenis menyaring pelanggaran atau prestasi.
     *
     * @return Builder<CatatanPoin>
     */
    public function queryCatatan(User $penonton, ?JenisPoin $jenis = null): Builder
    {
        $tahunAjaranId = $this->tahunAjaranId(null);
        $query = CatatanPoin::query()->when($jenis !== null, fn (Builder $query): Builder => $query->where('catatan_poin.jenis', $jenis?->value));

        if ($tahunAjaranId === null) {
            return $query->whereRaw('0 = 1');
        }

        $query->where('catatan_poin.tahun_ajaran_id', $tahunAjaranId);

        if ($this->bolehMelihatRahasia($penonton)) {
            return $query;
        }

        $ptk = $penonton->ptk;

        if ($penonton->hasAnyRole([Peran::SuperAdmin->value, Peran::Operator->value]) || ($ptk !== null && $this->petugasKesiswaan->adalahPembina($ptk))) {
            return $query->where('catatan_poin.rahasia', false);
        }

        $rombelDiwalikan = $ptk === null ? [] : $this->waliKelasService->rombelDiwalikan($ptk);

        if ($rombelDiwalikan === []) {
            return $query->whereRaw('0 = 1');
        }

        return $query
            ->where('catatan_poin.rahasia', false)
            ->where(function (Builder $cakupan) use ($rombelDiwalikan): void {
                foreach ($rombelDiwalikan as $rombel) {
                    $cakupan->orWhereIn('catatan_poin.siswa_id', $this->rombelSiswa->diRombel(Siswa::query()->select('siswa.id'), (int) $rombel->getKey()));
                }
            });
    }

    /**
     * Tindak lanjut tahap siswa di tahun ajaran itu (default aktif), terbaru
     * dulu. Mengikuti bolehMelihat.
     *
     * Kolom teks bebas BK (hasil, catatan, nomor_surat, alasan_gugur) dan
     * kolom penanganan (total_saat_tercapai, ditangani_oleh, gugur_pada)
     * hanya dimuat untuk penonton yang boleh melihat rahasia (BK dan kepala
     * sekolah). Penonton lain (wali kelas, juga super admin, operator, dan
     * Pembina) hanya mendapat id, siswa_id, tahun_ajaran_id, tahap, status,
     * tercapai_pada, dan tanggal_tindakan; kolom lain tidak dimuat sama
     * sekali (select kolom, bukan disembunyikan sesudah dimuat). Permintaan
     * awalnya hanya untuk wali kelas; diperluas ke semua penonton tanpa hak
     * rahasia karena alasannya sama: teks bebas BK bisa memuat rincian
     * pelanggaran rahasia.
     *
     * @return Collection<int, TindakLanjutPoin>
     */
    public function tindakLanjut(User $penonton, Siswa $siswa, ?TahunAjaran $tahunAjaran = null): Collection
    {
        $tahunAjaranId = $this->tahunAjaranId($tahunAjaran);

        if ($tahunAjaranId === null || ! $this->bolehMelihat($penonton, $siswa, $tahunAjaran)) {
            return new Collection;
        }

        return TindakLanjutPoin::query()
            ->when(! $this->bolehMelihatRahasia($penonton), fn ($query) => $query->select(['id', 'siswa_id', 'tahun_ajaran_id', 'tahap', 'status', 'tercapai_pada', 'tanggal_tindakan']))
            ->where('siswa_id', $siswa->getKey())
            ->where('tahun_ajaran_id', $tahunAjaranId)
            ->orderByDesc('tercapai_pada')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Apakah akun ini boleh membuka profil poin siswa: BK, kepala sekolah,
     * Pembina, atau wali kelas (rombel tahun ajaran aktif).
     */
    public function bolehMembukaProfil(User $akun): bool
    {
        if ($this->bolehMelihatRahasia($akun)) {
            return true;
        }

        $ptk = $akun->ptk;

        return $ptk !== null && ($this->petugasKesiswaan->adalahPembina($ptk) || $this->waliKelasService->rombelDiwalikan($ptk) !== []);
    }

    /**
     * Membatasi query siswa ke siswa yang boleh dilihat penonton, dengan
     * aturan hak yang sama seperti bolehMelihat untuk tahun ajaran aktif:
     * BK, kepala sekolah, super admin, operator, dan Pembina semua siswa;
     * wali kelas hanya siswa yang sekarang ada di rombel yang ia walikan;
     * penonton lain tidak mendapat siapa pun (whereRaw 0 = 1). Dipakai
     * pilihan siswa di layar pencatatan; Profil Poin Siswa memakai
     * batasiSiswaProfil.
     *
     * @param  Builder<Siswa>  $query
     * @return Builder<Siswa>
     */
    public function batasiSiswa(User $penonton, Builder $query): Builder
    {
        if ($penonton->hasAnyRole([Peran::SuperAdmin->value, Peran::Operator->value])) {
            return $query;
        }

        return $this->batasiSiswaProfil($penonton, $query);
    }

    /**
     * Cakupan siswa di Profil Poin Siswa (daftar dan profil), hanya menurut
     * peran kesiswaan: BK, kepala sekolah, dan Pembina semua siswa; wali
     * kelas hanya siswa yang sekarang ada di rombel yang ia walikan; yang
     * lain tidak mendapat siapa pun (whereRaw 0 = 1). Peran super admin dan
     * operator tidak menambah cakupan: akun yang juga wali kelas tetap hanya
     * melihat rombelnya.
     *
     * @param  Builder<Siswa>  $query
     * @return Builder<Siswa>
     */
    public function batasiSiswaProfil(User $penonton, Builder $query): Builder
    {
        $ptk = $penonton->ptk;

        if ($this->bolehMelihatRahasia($penonton) || ($ptk !== null && $this->petugasKesiswaan->adalahPembina($ptk))) {
            return $query;
        }

        $rombelDiwalikan = $ptk === null ? [] : $this->waliKelasService->rombelDiwalikan($ptk);

        if ($rombelDiwalikan === []) {
            return $query->whereRaw('0 = 1');
        }

        return $query->where(function (Builder $cakupan) use ($rombelDiwalikan): void {
            foreach ($rombelDiwalikan as $rombel) {
                $cakupan->orWhereIn('siswa.id', $this->rombelSiswa->diRombel(Siswa::query()->select('siswa.id'), (int) $rombel->getKey()));
            }
        });
    }

    /**
     * Apakah penonton boleh membuka profil siswa itu di Profil Poin Siswa:
     * BK, kepala sekolah, dan Pembina semua siswa, wali kelas hanya siswa di
     * rombelnya tahun ajaran aktif (lihat batasiSiswaProfil). Peran super
     * admin dan operator tidak menambah hak.
     */
    public function bolehMembukaProfilSiswa(User $penonton, Siswa $siswa): bool
    {
        return $this->batasiSiswaProfil($penonton, Siswa::query())->whereKey($siswa->getKey())->exists();
    }

    /**
     * Query daftar siswa tahun ajaran aktif untuk tabel layar (belum
     * diurutkan): siswa yang boleh dilihat penonton (batasiSiswa) dan
     * punya penempatan rombel di tahun ajaran aktif, apa pun statusnya
     * (yang keluar atau lulus tetap muncul). Tiap baris membawa
     * total_pelanggaran, total_prestasi (0 kalau belum ada ringkasan), dan
     * tahap_poin (null kalau belum ada tahap) dari ringkasan tahun ajaran
     * aktif: total penuh termasuk butir rahasia, tanpa membaca catatan.
     * Satu siswa satu baris (ringkasan unik per siswa dan tahun ajaran).
     * Tanpa tahun ajaran aktif tidak ada baris (whereRaw 0 = 1).
     *
     * @return Builder<Siswa>
     */
    public function queryDaftarSiswa(User $penonton): Builder
    {
        $tahunAjaranId = $this->tahunAjaranId(null);
        $query = $this->batasiSiswaProfil($penonton, Siswa::query());

        if ($tahunAjaranId === null) {
            return $query->whereRaw('0 = 1');
        }

        return $this->rombelSiswa->punyaPenempatanTahunAjaranAktif($query)
            ->select('siswa.*')
            ->selectRaw('COALESCE(ringkasan_poin.total_pelanggaran, 0) as total_pelanggaran')
            ->selectRaw('COALESCE(ringkasan_poin.total_prestasi, 0) as total_prestasi')
            ->selectRaw('ringkasan_poin.tahap as tahap_poin')
            ->leftJoin('ringkasan_poin', function ($join) use ($tahunAjaranId): void {
                $join->on('ringkasan_poin.siswa_id', '=', 'siswa.id')
                    ->where('ringkasan_poin.tahun_ajaran_id', '=', $tahunAjaranId);
            });
    }

    /**
     * Urutan bawaan hasil queryDaftarSiswa: total pelanggaran terbanyak
     * dulu, lalu NIS sebagai angka naik.
     *
     * @param  Builder<Siswa>  $query
     * @return Builder<Siswa>
     */
    public function urutkanDaftarSiswa(Builder $query): Builder
    {
        return $query->orderByDesc('total_pelanggaran')->urutanNis();
    }

    /**
     * Menyaring hasil queryDaftarSiswa menurut tahap: nilai tahap (25, 50,
     * dan seterusnya), "belum" untuk siswa yang belum punya tahap, atau
     * kosong untuk tidak menyaring.
     *
     * @param  Builder<Siswa>  $query
     * @return Builder<Siswa>
     */
    public function saringTahapDaftarSiswa(Builder $query, int|string|null $tahap): Builder
    {
        if ($tahap === null || $tahap === '') {
            return $query;
        }

        if ($tahap === 'belum') {
            return $query->whereNull('ringkasan_poin.tahap');
        }

        return $query->where('ringkasan_poin.tahap', (int) $tahap);
    }

    /**
     * Apakah cakupan penonton di Profil Poin Siswa hanya wali kelas: bukan BK,
     * kepala sekolah, maupun Pembina (aturan batasiSiswaProfil; peran super
     * admin dan operator tidak dihitung), tetapi mewalikan rombel di tahun
     * ajaran aktif.
     */
    public function adalahHanyaWaliKelas(User $penonton): bool
    {
        $ptk = $penonton->ptk;

        if ($ptk === null || $this->bolehMelihatRahasia($penonton) || $this->petugasKesiswaan->adalahPembina($ptk)) {
            return false;
        }

        return $this->waliKelasService->rombelDiwalikan($ptk) !== [];
    }

    /**
     * Query tindak lanjut tahun ajaran aktif lintas siswa (belum diurutkan)
     * untuk daftar kerja BK, semua kolom dimuat. Hanya penonton yang boleh
     * melihat rahasia (BK dan kepala sekolah) mendapat baris; penonton lain,
     * atau tanpa tahun ajaran aktif, tidak mendapat baris (whereRaw 0 = 1)
     * karena kolom teks bebas BK tidak boleh sampai ke mereka. $status
     * menyaring satu status.
     *
     * @return Builder<TindakLanjutPoin>
     */
    public function queryTindakLanjut(User $penonton, ?StatusTindakLanjut $status = null): Builder
    {
        $tahunAjaranId = $this->tahunAjaranId(null);
        $query = TindakLanjutPoin::query()->when($status !== null, fn (Builder $query): Builder => $query->where('tindak_lanjut_poin.status', $status?->value));

        if ($tahunAjaranId === null || ! $this->bolehMelihatRahasia($penonton)) {
            return $query->whereRaw('0 = 1');
        }

        return $query->where('tindak_lanjut_poin.tahun_ajaran_id', $tahunAjaranId);
    }

    /**
     * Skorsing siswa di tahun ajaran itu (default aktif), yang berlaku dan
     * yang dibatalkan (tandai lewat dibatalkan()), terbaru dulu, dengan
     * rombel saat dijatuhkan dimuat.
     *
     * Fakta skorsing (tanggal, rombel, status batal) bukan rahasia dan
     * mengikuti peran kesiswaan: BK, kepala sekolah, Pembina, dan wali kelas
     * (hanya rombelnya dan tahun ajaran aktif). Super admin dan operator
     * tidak melihat apa pun tentang skorsing karena perannya (kecuali PTK-nya
     * BK, kepala sekolah, Pembina, atau wali kelas). Dasar tindak lanjut,
     * catatan, dan alasan batal adalah teks bebas BK: hanya dimuat untuk
     * penonton yang boleh melihat rahasia (select kolom, bukan
     * disembunyikan sesudah dimuat). Kosong kalau penonton tidak berhak.
     *
     * @return Collection<int, SkorsingSiswa>
     */
    public function skorsing(Siswa $siswa, User $penonton, ?int $tahunAjaranId = null): Collection
    {
        $tahunAjaran = $tahunAjaranId === null ? null : TahunAjaran::query()->find($tahunAjaranId);
        $idTahunAjaran = $tahunAjaranId ?? $this->tahunAjaranId(null);
        $melihatRahasia = $this->bolehMelihatRahasia($penonton);

        if ($idTahunAjaran === null || ($tahunAjaranId !== null && $tahunAjaran === null)) {
            return new Collection;
        }

        if (! $melihatRahasia && ! $this->bolehMelihatFaktaSkorsing($penonton, $siswa, $tahunAjaran)) {
            return new Collection;
        }

        return SkorsingSiswa::query()
            ->with($melihatRahasia ? ['rombel', 'tindakLanjut'] : ['rombel'])
            ->when(! $melihatRahasia, fn (Builder $query): Builder => $query->select(['id', 'siswa_id', 'tahun_ajaran_id', 'rombel_id', 'tanggal_mulai', 'tanggal_selesai', 'dibatalkan_pada']))
            ->where('siswa_id', $siswa->getKey())
            ->where('tahun_ajaran_id', $idTahunAjaran)
            ->orderByDesc('tanggal_mulai')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Apakah penonton yang tidak boleh melihat rahasia boleh melihat fakta
     * skorsing siswa itu: hanya menurut peran kesiswaan (Pembina, dan wali
     * kelas untuk siswa rombelnya di tahun ajaran aktif). Peran super admin
     * dan operator tidak menambah hak, tetapi juga tidak menghapus hak wali
     * kelas atau Pembina pada akun yang sama.
     */
    private function bolehMelihatFaktaSkorsing(User $penonton, Siswa $siswa, ?TahunAjaran $tahunAjaran): bool
    {
        if (! $this->bolehMembukaProfilSiswa($penonton, $siswa)) {
            return false;
        }

        if ($tahunAjaran === null || ! $this->adalahHanyaWaliKelas($penonton)) {
            return true;
        }

        $aktif = $this->periodeAkademik->tahunAjaranAktif();

        return $aktif !== null && $tahunAjaran->getKey() === $aktif->getKey();
    }

    /**
     * Query skorsing tahun ajaran aktif lintas siswa (yang berlaku dan yang
     * dibatalkan, belum diurutkan) untuk daftar kerja BK, semua kolom
     * dimuat. Hanya penonton yang boleh melihat rahasia (BK dan kepala
     * sekolah) mendapat baris; penonton lain, atau tanpa tahun ajaran
     * aktif, tidak mendapat baris (whereRaw 0 = 1) karena catatan dan alasan
     * batal adalah teks bebas BK.
     *
     * @return Builder<SkorsingSiswa>
     */
    public function querySkorsing(User $penonton): Builder
    {
        $tahunAjaranId = $this->tahunAjaranId(null);
        $query = SkorsingSiswa::query();

        if ($tahunAjaranId === null || ! $this->bolehMelihatRahasia($penonton)) {
            return $query->whereRaw('0 = 1');
        }

        return $query->where('skorsing_siswa.tahun_ajaran_id', $tahunAjaranId);
    }

    /**
     * Pilihan dasar skorsing untuk form catat BK: tindak lanjut tahap 80
     * siswa itu di tahun ajaran aktif yang belum gugur, terbaru dulu, sebagai
     * id => label. Hanya untuk penonton yang boleh melihat rahasia; yang lain
     * mendapat daftar kosong.
     *
     * @return array<int, string>
     */
    public function pilihanDasarSkorsing(int $siswaId, User $penonton): array
    {
        $tahunAjaranId = $this->tahunAjaranId(null);

        if ($tahunAjaranId === null || ! $this->bolehMelihatRahasia($penonton)) {
            return [];
        }

        return TindakLanjutPoin::query()
            ->where('siswa_id', $siswaId)
            ->where('tahun_ajaran_id', $tahunAjaranId)
            ->where('tahap', TahapPoin::Tahap80->value)
            ->where('status', '!=', StatusTindakLanjut::Gugur->value)
            ->orderByDesc('tercapai_pada')
            ->orderByDesc('id')
            ->get()
            ->mapWithKeys(fn (TindakLanjutPoin $tugas): array => [(int) $tugas->getKey() => "{$tugas->tahap->label()}, tercapai {$tugas->tercapai_pada->translatedFormat('d M Y')} ({$tugas->status->label()})"])
            ->all();
    }

    /**
     * Angka dasbor tahun ajaran aktif: jumlah tindak lanjut yang menunggu,
     * jumlah siswa per tahap (kunci nilai tahap, semua tahap ada, bawaan 0),
     * dan jumlah skorsing yang berlaku hari ini (tidak dibatalkan, rentang
     * inklusif, tanggal dari WaktuSekolah). Hanya angka agregat. Penonton
     * yang tidak boleh melihat rahasia (hanya BK dan kepala sekolah boleh),
     * atau tanpa tahun ajaran aktif, mendapat nol semua.
     *
     * @return array{menunggu: int, per_tahap: array<int, int>, skorsing_hari_ini: int}
     */
    public function ringkasanDasbor(User $penonton): array
    {
        $perTahap = [];
        foreach (TahapPoin::cases() as $tahap) {
            $perTahap[$tahap->value] = 0;
        }

        $tahunAjaranId = $this->tahunAjaranId(null);

        if ($tahunAjaranId === null || ! $this->bolehMelihatRahasia($penonton)) {
            return ['menunggu' => 0, 'per_tahap' => $perTahap, 'skorsing_hari_ini' => 0];
        }

        $hariIni = $this->waktuSekolah->hariIni();
        $menunggu = $this->queryTindakLanjut($penonton, StatusTindakLanjut::Menunggu)->count();
        $skorsing = $this->querySkorsing($penonton)
            ->whereNull('skorsing_siswa.dibatalkan_pada')
            ->whereDate('skorsing_siswa.tanggal_mulai', '<=', $hariIni)
            ->whereDate('skorsing_siswa.tanggal_selesai', '>=', $hariIni)
            ->count();

        $jumlahPerTahap = RingkasanPoin::query()
            ->where('tahun_ajaran_id', $tahunAjaranId)
            ->whereNotNull('tahap')
            ->selectRaw('tahap, COUNT(*) as jumlah')
            ->groupBy('tahap')
            ->pluck('jumlah', 'tahap');

        foreach ($jumlahPerTahap as $tahap => $jumlah) {
            if (array_key_exists((int) $tahap, $perTahap)) {
                $perTahap[(int) $tahap] = (int) $jumlah;
            }
        }

        return ['menunggu' => $menunggu, 'per_tahap' => $perTahap, 'skorsing_hari_ini' => $skorsing];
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
