<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Attendance\Enums\AksiPresensi;
use App\Domains\Attendance\Enums\AlasanNonaktifKartu;
use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Enums\JenisKonfirmasiUid;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KeunikanDatabase;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Support\CauserResolver;

/**
 * Satu-satunya penulis kartu presensi.
 *
 * Aturan:
 * - sebuah kartu milik satu siswa aktif atau satu PTK aktif (kelompok siswa
 *   atau ptk, dan pemegang_id); satu orang paling banyak memegang satu kartu
 *   RFID aktif dan satu kartu QR aktif. Kartu kedua sejenis ditolak sebagai
 *   galat pada pemegang dengan saran memakai "Ganti"; dua indeks unik
 *   (siswa_id atau ptk_id, jenis, penanda_aktif) menjaganya di basis data
 *   kalau ada penulisan yang menyalip;
 * - kode kartu RFID adalah UID sepuluh angka dari pembaca, diperiksa
 *   KodeKartu::periksaUid dan disimpan persis (nol di depan tetap); bacaan
 *   yang tidak sah ditolak sebagai galat pada kode dengan alasannya. Kode
 *   kartu QR dibuat sistem (KodeKartu::qrBaru), apa pun yang dikirim;
 * - kode unik di antara kartu aktif; pesannya menyebut pemegangnya. Kode
 *   kartu yang sudah nonaktif boleh dipakai lagi;
 * - kartu tidak pernah dihapus. nonaktifkan() menyimpannya dengan alasan
 *   manual (hilang, rusak, lainnya; alasan otomatis ditolak) dan keterangan
 *   opsional; ganti() melakukan itu dan memberi pemegang yang sama kartu baru
 *   sejenis, dalam satu transaksi, sehingga penggantian yang gagal membiarkan
 *   kartu lama tetap aktif;
 * - lepasKartuAktif() menonaktifkan semua kartu aktif satu orang yang
 *   statusnya berubah menjadi keluar (dipanggil lewat PelepasanKartuPresensi
 *   dari SiswaService dan PtkService), dengan alasan otomatis, di jam sekolah
 *   (WaktuSekolah) saat status diubah;
 * - daftarkanUid() memasang UID RFID yang ditempelkan ke seorang siswa atau
 *   PTK aktif dalam dua langkah. UID yang sudah aktif atas nama orang aktif
 *   lain ditolak. UID milik orang yang sudah tidak aktif (dipindahkan) dan
 *   UID lama milik orang itu sendiri (diganti) hanya ditutup setelah
 *   petugas mengonfirmasi, dengan alasan otomatis dipindahkan atau diganti.
 *   Langkah kedua membawa id kartu yang dikonfirmasi (KonfirmasiUid); kalau
 *   keadaan di basis data sudah berbeda, semuanya ditolak dan tidak ada
 *   kartu yang ditutup. UID yang sudah aktif atas nama orang yang sama
 *   tidak mengubah apa pun;
 * - kartu yang sudah nonaktif tidak dinonaktifkan, diganti, atau dilepas
 *   lagi.
 *
 * Kunci: hanya baris kartu_presensi (kartu aktif sejenis milik orang itu,
 * kartu aktif berkode itu, kartu yang diubah, atau semua kartu aktif orang
 * yang dilepas). Baris pemegang dibaca tanpa kunci dan kunci identitas tidak
 * pernah diambil (KunciIdentitas), sehingga penulisan kartu tidak menunggu
 * impor atau perubahan data siswa. KeunikanDatabase mengubah pelanggaran
 * indeks unik yang masih lolos menjadi galat isian.
 *
 * Urutan kunci pelepasan: lepasKartuAktif() berjalan di dalam transaksi
 * ubahStatus, yang sudah mengambil kunci identitas dan kunci baris siswa
 * atau PTK. Baris kartu dikunci sesudahnya, dan sesudah itu tidak ada kunci
 * lain yang diambil. Penulisan kartu lain tidak pernah mengunci baris
 * siswa atau PTK, jadi urutannya tidak pernah terbalik.
 *
 * Pembuatan kartu dicatat oleh trait model; penonaktifan, penggantian,
 * pemindahan, dan pelepasan dicatat eksplisit (log "presensi") dalam
 * transaksi yang sama.
 */
class KartuPresensiService
{
    private const int ATTEMPTS = 3;

    private const string PESAN_KONFIRMASI_BASI = 'Keadaan kartu berubah sejak konfirmasi diminta. Tidak ada kartu yang ditutup; tempelkan kartu lagi untuk memeriksa ulang.';

    public function __construct(
        private WaktuSekolah $waktuSekolah,
        private KeteranganPemegang $keteranganPemegang,
        private RombelSiswa $rombelSiswa,
    ) {}

    /**
     * @var array<string, array{string, string}>
     */
    private const array INDEKS_UNIK = [
        'kartu_presensi_kode_aktif_unique' => ['kode', 'Kode ini baru saja dipakai kartu lain. Periksa daftar, lalu simpan lagi.'],
        'kartu_presensi_siswa_jenis_aktif_unique' => ['pemegang_id', self::PESAN_KARTU_BARU_SAJA],
        'kartu_presensi_ptk_jenis_aktif_unique' => ['pemegang_id', self::PESAN_KARTU_BARU_SAJA],
    ];

    private const string PESAN_KARTU_BARU_SAJA = 'Orang ini baru saja mendapat kartu aktif sejenis. Periksa daftar kartu, lalu simpan lagi.';

    /**
     * @param  array<string, mixed>  $data  kelompok, pemegang_id, jenis, and kode for an RFID card
     *
     * @throws ValidationException
     */
    public function tambah(User $pelaku, array $data): KartuPresensi
    {
        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): KartuPresensi => DB::transaction(
            fn (): KartuPresensi => $this->buat($pelaku, $this->validasi($data)),
            self::ATTEMPTS,
        ));
    }

    /**
     * @param  array<string, mixed>  $data  alasan, keterangan
     *
     * @throws ValidationException
     * @throws PelanggaranAturanPresensi
     */
    public function nonaktifkan(User $pelaku, KartuPresensi $kartu, array $data): KartuPresensi
    {
        $alasan = $this->validasiAlasan($data);

        return DB::transaction(function () use ($pelaku, $kartu, $alasan): KartuPresensi {
            $terkunci = $this->kunciAktif($kartu);
            $this->tutup($terkunci, $alasan);

            activity('presensi')
                ->causedBy($pelaku)
                ->performedOn($terkunci)
                ->event(AksiPresensi::KartuDinonaktifkan->value)
                ->withChanges(['attributes' => ['alasan_nonaktif' => $alasan['alasan_nonaktif']->value, 'keterangan_nonaktif' => $alasan['keterangan_nonaktif']]])
                ->withProperties(['label' => $terkunci->labelLog()])
                ->log(AksiPresensi::KartuDinonaktifkan->label());

            return $kartu->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data  alasan, keterangan, and kode for an RFID card
     *
     * @throws ValidationException
     * @throws PelanggaranAturanPresensi
     */
    public function ganti(User $pelaku, KartuPresensi $kartu, array $data): KartuPresensi
    {
        $alasan = $this->validasiAlasan($data);

        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): KartuPresensi => DB::transaction(function () use ($pelaku, $kartu, $data, $alasan): KartuPresensi {
            $terkunci = $this->kunciAktif($kartu);
            $this->tutup($terkunci, $alasan);

            $baru = $this->buat($pelaku, $this->validasi([
                'kelompok' => $terkunci->kelompok()->value,
                'pemegang_id' => $terkunci->siswa_id ?? $terkunci->ptk_id,
                'jenis' => $terkunci->jenis->value,
                'kode' => $data['kode'] ?? null,
            ]));

            activity('presensi')
                ->causedBy($pelaku)
                ->performedOn($terkunci)
                ->event(AksiPresensi::KartuDiganti->value)
                ->withChanges([
                    'attributes' => ['alasan_nonaktif' => $alasan['alasan_nonaktif']->value, 'kode_baru' => $baru->kodeLog()],
                    'old' => ['kode' => $terkunci->kodeLog()],
                ])
                ->withProperties(['label' => $terkunci->labelLog(), 'kartu_baru_id' => $baru->getKey()])
                ->log(AksiPresensi::KartuDiganti->label());

            return $baru;
        }, self::ATTEMPTS));
    }

    /**
     * Memasang UID RFID dari bacaan pembaca ke seorang siswa atau PTK aktif.
     * Langkah pertama (tanpa $konfirmasi) tidak menulis apa pun kalau ada
     * kartu aktif yang harus ditutup: hasilnya butuhKonfirmasi, dengan
     * KonfirmasiUid yang dibawa kembali pada langkah kedua. Langkah kedua
     * menutup kartu yang dikonfirmasi (alasan dipindahkan dan atau diganti)
     * dan membuat kartu baru dalam satu transaksi; kalau kartu yang harus
     * ditutup sekarang berbeda dari yang dikonfirmasi, ditolak dan tidak
     * ada yang ditutup.
     *
     * @throws ValidationException
     */
    public function daftarkanUid(User $pelaku, KelompokPresensi $kelompok, int $pemegangId, string $bacaan, ?KonfirmasiUid $konfirmasi = null): HasilPendaftaranUid
    {
        $orang = $this->muatPemegang($kelompok, $pemegangId);
        $galat = [];
        $masalahPemegang = $this->masalahPemegang($kelompok, $pemegangId);
        $hasilUid = KodeKartu::periksaUid($bacaan);

        if ($masalahPemegang !== null) {
            $galat['pemegang_id'] = $masalahPemegang;
        }

        if (! $hasilUid->sah()) {
            $galat['kode'] = $hasilUid->alasan;
        }

        if ($orang === null || ! $hasilUid->sah() || $galat !== []) {
            throw ValidationException::withMessages($galat);
        }

        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): HasilPendaftaranUid => DB::transaction(
            fn (): HasilPendaftaranUid => $this->pasangUid($pelaku, $kelompok, $pemegangId, $orang, $hasilUid->uid, $konfirmasi),
            self::ATTEMPTS,
        ));
    }

    /**
     * Menonaktifkan semua kartu aktif satu siswa atau PTK (RFID dan QR) dengan
     * alasan otomatis, dan mencatat setiap kartu di log "presensi" (event
     * kartu_dilepas) atas nama $pelaku. Kartu yang sudah nonaktif tidak
     * disentuh. Harus dipanggil dari dalam transaksi ubahStatus orang itu,
     * sesudah baris orangnya terkunci; baris kartunya dikunci di sini.
     *
     * @return int jumlah kartu yang dilepas
     */
    public function lepasKartuAktif(User $pelaku, KelompokPresensi $kelompok, int $pemegangId, AlasanNonaktifKartu $alasan, string $keterangan): int
    {
        return DB::transaction(function () use ($pelaku, $kelompok, $pemegangId, $alasan, $keterangan): int {
            $kartuAktif = KartuPresensi::query()
                ->where($kelompok === KelompokPresensi::Siswa ? 'siswa_id' : 'ptk_id', $pemegangId)
                ->whereNull('dinonaktifkan_pada')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->load(['siswa.user', 'ptk.user']);

            foreach ($kartuAktif as $kartu) {
                $this->tutup($kartu, ['alasan_nonaktif' => $alasan, 'keterangan_nonaktif' => $keterangan]);

                activity('presensi')
                    ->causedBy($pelaku)
                    ->performedOn($kartu)
                    ->event(AksiPresensi::KartuDilepas->value)
                    ->withChanges(['attributes' => ['alasan_nonaktif' => $alasan->value, 'keterangan_nonaktif' => $keterangan]])
                    ->withProperties(['label' => $kartu->labelLog()])
                    ->log(AksiPresensi::KartuDilepas->label());
            }

            return $kartuAktif->count();
        });
    }

    /**
     * Siswa atau PTK aktif yang cocok dengan nama, NIS, atau NIP, untuk
     * kolom pemegang: paling banyak 20, urut nama. Dengan
     * $termasukSiswaTidakAktif (form presensi manual), siswa yang sudah
     * Lulus atau Keluar ikut dicari, dengan statusnya di label, karena
     * presensi manual untuk tanggal sebelum tanggal keluarnya masih boleh
     * (PresensiGerbangService::catatManual). Kartu tetap hanya untuk yang
     * aktif. Dengan $rombelId, pencarian siswa dibatasi pada anggota rombel
     * itu (lewat RombelSiswa); pencarian PTK mengabaikannya.
     *
     * @return array<int, string>
     */
    public function cariPemegang(KelompokPresensi $kelompok, string $cari, bool $termasukSiswaTidakAktif = false, ?int $rombelId = null): array
    {
        $cari = '%'.addcslashes(trim($cari), '%_\\').'%';

        if ($kelompok === KelompokPresensi::Siswa) {
            return Siswa::query()
                ->with('user')
                ->when(! $termasukSiswaTidakAktif, fn (Builder $query): Builder => $query->where('status', StatusSiswa::Aktif->value))
                ->when($rombelId !== null, fn (Builder $query): Builder => $this->rombelSiswa->diRombel($query, (int) $rombelId))
                ->where(fn (Builder $query): Builder => $query->where('nis', 'like', $cari)->orWhereHas('user', fn (Builder $user): Builder => $user->where('name', 'like', $cari)))
                ->orderBy(User::query()->select('name')->whereColumn('users.id', 'siswa.user_id'))
                ->orderBy('siswa.id')
                ->limit(20)
                ->get()
                ->mapWithKeys(fn (Siswa $siswa): array => [(int) $siswa->getKey() => self::labelSiswa($siswa)])
                ->all();
        }

        return Ptk::query()
            ->with('user')
            ->where('status', StatusPtk::Aktif->value)
            ->where(fn (Builder $query): Builder => $query->where('nip', 'like', $cari)->orWhereHas('user', fn (Builder $user): Builder => $user->where('name', 'like', $cari)))
            ->orderBy(User::query()->select('name')->whereColumn('users.id', 'ptk.user_id'))
            ->orderBy('ptk.id')
            ->limit(20)
            ->get()
            ->mapWithKeys(fn (Ptk $ptk): array => [(int) $ptk->getKey() => self::labelPtk($ptk)])
            ->all();
    }

    /**
     * The holder field's label for a chosen id.
     */
    public function labelPemegang(KelompokPresensi $kelompok, int $id): ?string
    {
        if ($kelompok === KelompokPresensi::Siswa) {
            $siswa = Siswa::query()->with('user')->find($id);

            return $siswa === null ? null : self::labelSiswa($siswa);
        }

        $ptk = Ptk::query()->with('user')->find($id);

        return $ptk === null ? null : self::labelPtk($ptk);
    }

    /**
     * Harus berjalan di dalam transaksi: kartu aktif sejenis milik orang itu
     * dan kartu aktif berkode itu dikunci sebelum pemeriksaan keunikan.
     *
     * @param  array{jenis: JenisKartu, kode: string, siswa_id: int|null, ptk_id: int|null}  $data
     *
     * @throws ValidationException
     */
    private function buat(User $pelaku, array $data): KartuPresensi
    {
        $dimiliki = $this->kartuAktifSejenisMilik($data['jenis'], $data['siswa_id'], $data['ptk_id']);

        if ($dimiliki !== null) {
            throw ValidationException::withMessages(['pemegang_id' => "{$dimiliki->labelPemegang()} sudah punya kartu {$data['jenis']->label()} aktif. Kalau ingin mengganti kartunya, pakai aksi \"Ganti\" pada kartu itu."]);
        }

        if ($data['jenis'] === JenisKartu::Qr) {
            do {
                $data['kode'] = KodeKartu::qrBaru();
            } while ($this->kartuAktifBerkode($data['kode']) !== null);
        } else {
            $pemilik = $this->kartuAktifBerkode($data['kode']);

            if ($pemilik !== null) {
                throw ValidationException::withMessages(['kode' => "Kode ini sudah dipakai kartu aktif milik {$pemilik->labelPemegang()}. Nonaktifkan kartu itu dulu kalau memang dipindahkan."]);
            }
        }

        return app(CauserResolver::class)->withCauser($pelaku, fn (): KartuPresensi => KartuPresensi::create($data));
    }

    /**
     * Harus berjalan di dalam transaksi. Satu query berurut id mengunci kartu
     * aktif berkode UID itu dan kartu RFID aktif lain milik orang itu, lalu
     * keputusan diambil dari baris yang terkunci.
     *
     * @throws ValidationException
     */
    private function pasangUid(User $pelaku, KelompokPresensi $kelompok, int $pemegangId, Siswa|Ptk $orang, string $uid, ?KonfirmasiUid $konfirmasi): HasilPendaftaranUid
    {
        $kolom = $kelompok === KelompokPresensi::Siswa ? 'siswa_id' : 'ptk_id';
        $nama = $this->keteranganPemegang->nama($orang);

        $aktif = KartuPresensi::query()
            ->whereNull('dinonaktifkan_pada')
            ->where(fn (Builder $query): Builder => $query
                ->where('kode', $uid)
                ->orWhere(fn (Builder $milikOrang): Builder => $milikOrang->where('jenis', JenisKartu::Rfid->value)->where($kolom, $pemegangId)))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->load(['siswa.user', 'ptk.user']);

        $pemilikUid = $aktif->first(fn (KartuPresensi $kartu): bool => $kartu->kode === $uid);
        $kartuLama = $aktif->first(fn (KartuPresensi $kartu): bool => $kartu->kode !== $uid);

        if ($pemilikUid !== null && $pemilikUid->{$kolom} !== null && (int) $pemilikUid->{$kolom} === $pemegangId) {
            return HasilPendaftaranUid::sudahTerdaftar($pemilikUid, $nama);
        }

        if ($pemilikUid !== null && $this->pemegangAktif($pemilikUid)) {
            throw ValidationException::withMessages(['kode' => "UID ini sudah dipakai {$this->keteranganPemegang->untukKartu($pemilikUid)}. Nonaktifkan kartunya dulu kalau memang dipindahkan."]);
        }

        $diperlukan = new KonfirmasiUid($pemilikUid === null ? null : (int) $pemilikUid->getKey(), $kartuLama === null ? null : (int) $kartuLama->getKey());

        if ($konfirmasi !== null && ! $konfirmasi->sama($diperlukan)) {
            throw ValidationException::withMessages(['kode' => self::PESAN_KONFIRMASI_BASI]);
        }

        if ($konfirmasi === null && ! $diperlukan->kosong()) {
            return HasilPendaftaranUid::butuhKonfirmasi(
                match (true) {
                    $pemilikUid !== null && $kartuLama !== null => JenisKonfirmasiUid::PindahkanDanGanti,
                    $pemilikUid !== null => JenisKonfirmasiUid::Pindahkan,
                    default => JenisKonfirmasiUid::Ganti,
                },
                $diperlukan,
                $nama,
                $uid,
                $kartuLama?->kode,
                $pemilikUid === null ? null : $this->keteranganPemegang->untukKartu($pemilikUid),
                $pemilikUid === null ? null : $this->statusPemegang($pemilikUid),
            );
        }

        if ($pemilikUid !== null) {
            $this->tutup($pemilikUid, ['alasan_nonaktif' => AlasanNonaktifKartu::Dipindahkan, 'keterangan_nonaktif' => "Dipindahkan ke {$nama} lewat pendaftaran UID."]);
        }

        if ($kartuLama !== null) {
            $this->tutup($kartuLama, ['alasan_nonaktif' => AlasanNonaktifKartu::Diganti, 'keterangan_nonaktif' => "Diganti dengan UID {$uid} lewat pendaftaran UID."]);
        }

        $baru = $this->buat($pelaku, [
            'jenis' => JenisKartu::Rfid,
            'kode' => $uid,
            'siswa_id' => $kelompok === KelompokPresensi::Siswa ? $pemegangId : null,
            'ptk_id' => $kelompok === KelompokPresensi::Ptk ? $pemegangId : null,
        ]);

        if ($pemilikUid !== null) {
            activity('presensi')
                ->causedBy($pelaku)
                ->performedOn($pemilikUid)
                ->event(AksiPresensi::KartuDipindahkan->value)
                ->withChanges([
                    'attributes' => ['alasan_nonaktif' => AlasanNonaktifKartu::Dipindahkan->value, 'keterangan_nonaktif' => $pemilikUid->keterangan_nonaktif],
                    'old' => ['kode' => $pemilikUid->kodeLog()],
                ])
                ->withProperties(['label' => $pemilikUid->labelLog(), 'kartu_baru_id' => $baru->getKey(), 'pemegang_baru' => $this->keteranganPemegang->lengkap($orang)])
                ->log(AksiPresensi::KartuDipindahkan->label());
        }

        if ($kartuLama !== null) {
            activity('presensi')
                ->causedBy($pelaku)
                ->performedOn($kartuLama)
                ->event(AksiPresensi::KartuDiganti->value)
                ->withChanges([
                    'attributes' => ['alasan_nonaktif' => AlasanNonaktifKartu::Diganti->value, 'kode_baru' => $baru->kodeLog()],
                    'old' => ['kode' => $kartuLama->kodeLog()],
                ])
                ->withProperties(['label' => $kartuLama->labelLog(), 'kartu_baru_id' => $baru->getKey()])
                ->log(AksiPresensi::KartuDiganti->label());
        }

        return HasilPendaftaranUid::tersimpan($baru, $nama);
    }

    private function muatPemegang(KelompokPresensi $kelompok, int $id): Siswa|Ptk|null
    {
        return $kelompok === KelompokPresensi::Siswa
            ? Siswa::query()->with('user')->find($id)
            : Ptk::query()->with('user')->find($id);
    }

    /**
     * Apakah pemegang kartu itu masih siswa atau PTK aktif. Baris
     * pemegangnya sudah dimuat bersama kartu.
     */
    private function pemegangAktif(KartuPresensi $kartu): bool
    {
        return $kartu->siswa !== null
            ? $kartu->siswa->status === StatusSiswa::Aktif
            : $kartu->ptk?->status === StatusPtk::Aktif;
    }

    private function statusPemegang(KartuPresensi $kartu): string
    {
        return $kartu->siswa !== null
            ? $kartu->siswa->status->label()
            : (string) $kartu->ptk?->status->label();
    }

    private function kartuAktifSejenisMilik(JenisKartu $jenis, ?int $siswaId, ?int $ptkId): ?KartuPresensi
    {
        return KartuPresensi::query()
            ->where('jenis', $jenis->value)
            ->when($siswaId !== null, fn (Builder $query): Builder => $query->where('siswa_id', $siswaId), fn (Builder $query): Builder => $query->where('ptk_id', $ptkId))
            ->whereNull('dinonaktifkan_pada')
            ->lockForUpdate()
            ->first()
            ?->load(['siswa.user', 'ptk.user']);
    }

    private function kartuAktifBerkode(string $kode): ?KartuPresensi
    {
        return KartuPresensi::query()
            ->where('kode', $kode)
            ->whereNull('dinonaktifkan_pada')
            ->lockForUpdate()
            ->first()
            ?->load(['siswa.user', 'ptk.user']);
    }

    /**
     * @throws PelanggaranAturanPresensi
     */
    private function kunciAktif(KartuPresensi $kartu): KartuPresensi
    {
        $terkunci = KartuPresensi::query()->lockForUpdate()->findOrFail($kartu->getKey());

        if (! $terkunci->aktif()) {
            throw PelanggaranAturanPresensi::kartuSudahNonaktif();
        }

        return $terkunci->load(['siswa.user', 'ptk.user']);
    }

    /**
     * @param  array{alasan_nonaktif: AlasanNonaktifKartu, keterangan_nonaktif: string|null}  $alasan
     */
    private function tutup(KartuPresensi $kartu, array $alasan): void
    {
        $kartu->update(['dinonaktifkan_pada' => $this->waktuSekolah->sekarang(), ...$alasan]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{jenis: JenisKartu, kode: string, siswa_id: int|null, ptk_id: int|null}
     *
     * @throws ValidationException
     */
    private function validasi(array $data): array
    {
        $validator = Validator::make($data, [
            'kelompok' => ['bail', 'required', 'string', Rule::enum(KelompokPresensi::class)],
            'jenis' => ['bail', 'required', 'string', Rule::enum(JenisKartu::class)],
            'pemegang_id' => ['bail', 'required', 'integer'],
            'kode' => ['nullable', 'string', 'max:100'],
        ], [], ['kelompok' => 'kelompok', 'jenis' => 'jenis kartu', 'pemegang_id' => 'pemegang', 'kode' => 'kode kartu']);

        $kode = null;

        $validator->after(function ($validator) use ($data, &$kode): void {
            if ($validator->errors()->hasAny(['kelompok', 'jenis', 'pemegang_id'])) {
                return;
            }

            $kelompok = KelompokPresensi::from((string) $data['kelompok']);
            $pesan = $this->masalahPemegang($kelompok, (int) $data['pemegang_id']);

            if ($pesan !== null) {
                $validator->errors()->add('pemegang_id', $pesan);
            }

            if ($data['jenis'] === JenisKartu::Rfid->value && ! $validator->errors()->has('kode')) {
                $hasilUid = KodeKartu::periksaUid(is_string($data['kode'] ?? null) ? $data['kode'] : '');

                if ($hasilUid->sah()) {
                    $kode = $hasilUid->uid;
                } else {
                    $validator->errors()->add('kode', $hasilUid->alasan);
                }
            }
        });

        $validator->validate();
        $kelompok = KelompokPresensi::from((string) $data['kelompok']);

        return [
            'jenis' => JenisKartu::from((string) $data['jenis']),
            'kode' => $kode ?? '',
            'siswa_id' => $kelompok === KelompokPresensi::Siswa ? (int) $data['pemegang_id'] : null,
            'ptk_id' => $kelompok === KelompokPresensi::Ptk ? (int) $data['pemegang_id'] : null,
        ];
    }

    /**
     * Why the person cannot hold a card, or null. A plain read: no lock on
     * the student or staff row.
     */
    private function masalahPemegang(KelompokPresensi $kelompok, int $id): ?string
    {
        $pesanTidakAktif = 'Kartu hanya bisa dibuat untuk siswa atau guru/staf yang aktif. ';

        if ($kelompok === KelompokPresensi::Siswa) {
            $siswa = Siswa::query()->with('user')->find($id);

            return match (true) {
                $siswa === null => 'Siswa tidak ditemukan.',
                $siswa->status !== StatusSiswa::Aktif => $pesanTidakAktif."{$siswa->user->name} berstatus {$siswa->status->label()}.",
                default => null,
            };
        }

        $ptk = Ptk::query()->with('user')->find($id);

        return match (true) {
            $ptk === null => 'Guru/staf tidak ditemukan.',
            $ptk->status !== StatusPtk::Aktif => $pesanTidakAktif."{$ptk->nama_lengkap} berstatus {$ptk->status->label()}.",
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{alasan_nonaktif: AlasanNonaktifKartu, keterangan_nonaktif: string|null}
     *
     * @throws ValidationException
     */
    private function validasiAlasan(array $data): array
    {
        if (is_string($data['keterangan'] ?? null)) {
            $data['keterangan'] = trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $data['keterangan']));
        }

        /** @var array{alasan: string, keterangan?: string|null} $valid */
        $valid = Validator::make($data, [
            'alasan' => ['required', 'string', Rule::enum(AlasanNonaktifKartu::class)->only(AlasanNonaktifKartu::manual())],
            'keterangan' => ['nullable', 'string', 'max:255'],
        ], [], ['alasan' => 'alasan', 'keterangan' => 'keterangan'])->validate();

        return [
            'alasan_nonaktif' => AlasanNonaktifKartu::from($valid['alasan']),
            'keterangan_nonaktif' => filled($valid['keterangan'] ?? null) ? (string) $valid['keterangan'] : null,
        ];
    }

    private static function labelSiswa(Siswa $siswa): string
    {
        return "{$siswa->user->name} (NIS {$siswa->nis})".($siswa->status === StatusSiswa::Aktif ? '' : " — {$siswa->status->label()}");
    }

    private static function labelPtk(Ptk $ptk): string
    {
        return $ptk->nama_lengkap.($ptk->nip === null ? '' : " (NIP {$ptk->nip})");
    }
}
