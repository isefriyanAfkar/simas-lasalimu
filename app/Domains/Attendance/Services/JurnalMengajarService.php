<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Semester;
use App\Domains\Attendance\Enums\AksiPresensi;
use App\Domains\Attendance\Enums\AlasanTidakTerlaksana;
use App\Domains\Attendance\Enums\AsalStatusKehadiran;
use App\Domains\Attendance\Enums\JenisPertemuan;
use App\Domains\Attendance\Enums\PenandaKehadiran;
use App\Domains\Attendance\Enums\StatusKehadiranKelas;
use App\Domains\Attendance\Enums\StatusPermohonanHari;
use App\Domains\Attendance\Enums\StatusPertemuan;
use App\Domains\Attendance\Events\KehadiranKelasBerubah;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PenggantianGuru;
use App\Domains\Attendance\Models\PermohonanPresensiHari;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\FotoTidakSah;
use App\Domains\Foundation\Services\KeunikanDatabase;
use App\Domains\Foundation\Services\PemrosesFoto;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use finfo;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Satu-satunya penulis jurnal mengajar dan presensi kelas.
 *
 * isi() menyimpan jurnal satu blok (membuat atau mengubah):
 * - pengisinya akun aktif dengan PTK guru aktif, dan blok itu harus salah
 *   satu blok gurunya pada tanggal itu menurut PertemuanGuru (pemegang
 *   salah satu penugasan team teaching, atau guru kelompok). Guru tidak
 *   memilih jam: blok dikenali dari kuncinya (BlokPertemuan::kunci);
 * - hanya pada hari pelajarannya menurut WaktuSekolah. Sesudah 23.59 jurnal
 *   terkunci, kecuali kuncinya dibuka operator (bukaKunci) dan
 *   dibuka_sampai belum lewat; diperiksa lagi pada baris yang dikunci.
 *   Tanggal yang belum tiba ditolak. Pada tanggal yang sudah ditutup
 *   (PenutupanJurnalService), "tidak hadir" langsung ditetapkan menjadi
 *   alpa, bolos, sakit, atau izin (tetapkanAlpaBolos). Terlaksana baru bisa
 *   disimpan mulai 15 menit sebelum blok dimulai (terlaksanaMulai); tidak
 *   terlaksana boleh kapan saja di hari itu;
 * - form mengirim versi jurnal yang dibukanya (versi()). Kalau jurnal sudah
 *   disimpan sesudah itu, simpan ditolak dengan nama akun yang terakhir
 *   menyimpannya (pesanVersiBasi; tanpa nama kalau itu pengirim sendiri
 *   dari tab lain); setiap simpan memperbarui versinya, juga kalau hanya
 *   kehadiran yang berubah;
 * - penugasan blok yang sudah hilang saat dikunci membuat simpan ditolak;
 * - terlaksana: materi wajib, foto bukti wajib (foto baru, atau foto yang
 *   sudah tersimpan), dan kehadiran semua peserta tersimpan
 *   (PertemuanGuru::peserta): status yang dikirim guru, kalau tidak ada,
 *   status yang tersimpan atau status awal. Status yang boleh dikirim hanya
 *   pilihan guru (hadir, sakit, izin, dispensasi, tidak hadir), dan hanya
 *   untuk peserta. Siswa yang sudah tercatat tetap tercatat dengan rombel
 *   lamanya; anggota baru ditambahkan. Status yang berubah atau baru
 *   tercatat berasal dari guru (asal_status guru); status yang tidak
 *   berubah tetap dengan asalnya (misalnya sakit dari penutupan). Alpa pada
 *   baris bertanda pembatalan izin tampil di form sebagai tidak hadir;
 *   dikirim balik apa adanya, statusnya tetap alpa dan tetap bertanda,
 *   sehingga tidak bisa menjadi bolos;
 * - tidak terlaksana: alasan wajib dari daftar (lainnya dengan
 *   keterangan); materi, foto, dan kehadiran dibuang;
 * - jam, mapel, dan sasaran disalin dari blok saat jurnal dibuat. ptk_id
 *   dan penugasan_mengajar_id adalah pengisi terakhir; diisi_oleh tetap
 *   akun yang pertama mengisi, diubah_oleh akun terakhir;
 * - blok yang diserahkan kepada guru pengganti (tunjukPengganti) tidak bisa
 *   diisi guru asalnya; penggantinya mengisi tanpa penugasan, dengan
 *   penggantian_guru_id. Rekan team teaching guru asal tetap bisa mengisi;
 * - tukar jam (tukar) menyimpan jurnal di luar jadwal hari ini (jenis
 *   tukar, selalu terlaksana) dan jam aslinya berstatus ditukar, yang tidak
 *   bisa diisi lagi. Jam asli yang sudah ditutup tidak terisi juga bisa
 *   ditukar.
 *
 * bukaKunci() (operator) dan isiAlasan() (piket dan operator, untuk jam
 * tidak terisi) masing-masing mengunci baris pertemuan_kelas itu saja dan
 * dicatat di log aktivitas.
 *
 * Foto diproses PemrosesFoto (tegak, dikecilkan, tanpa metadata) sebelum
 * transaksi. Foto HEIC atau HEIF (bawaan kamera iPhone) ditolak lebih dulu
 * dengan PESAN_HEIC, yang menunjukkan cara mengganti format kamera, bukan
 * pesan format umum PemrosesFoto. Foto disimpan di FOTO_FOLDER pada disk
 * privat FOTO_DISK, dan
 * dihapus lagi kalau penyimpanan gagal. Foto yang diganti atau dibuang
 * dihapus sesudah transaksi selesai, dan hanya di dalam FOTO_FOLDER.
 *
 * Urutan kunci: semester (bersama), penugasan blok atau kelompoknya
 * (bersama), penunjukan pengganti blok itu (bersama, hanya kalau pengisinya
 * pengganti), baris pertemuan_kelas blok itu (eksklusif, ditambah indeks
 * unik yang menjadi galat field lewat KeunikanDatabase), baris
 * kehadiran_kelas-nya (eksklusif), lalu pada tukar jam baris
 * pertemuan_kelas jam aslinya (eksklusif). Siswa, rombel, anggota, dan
 * presensi_harian hanya dibaca tanpa kunci. Modul ini tidak mengambil
 * kunci identitas dan tidak pernah menulis presensi_harian.
 */
class JurnalMengajarService
{
    public const string FOTO_DISK = 'local';

    public const string FOTO_FOLDER = 'jurnal-mengajar';

    public const string PESAN_BERSAMAAN = 'Jurnal pertemuan ini baru saja disimpan guru lain. Muat ulang halaman, lalu simpan lagi.';

    public const string PESAN_HEIC = 'Format foto belum didukung. Di iPhone, buka Pengaturan > Kamera > Format, lalu pilih Paling Kompatibel.';

    /**
     * Jenis isi berkas (finfo) foto HEIC dan HEIF.
     */
    private const array JENIS_HEIC = ['image/heic', 'image/heif', 'image/heic-sequence', 'image/heif-sequence'];

    /**
     * Dua simpan pertama untuk blok yang sama bisa saling mengunci di celah
     * indeks; percobaan ulang lalu melihat baris yang lain.
     */
    private const int ATTEMPTS = 3;

    private const int MENIT_SEBELUM_MULAI = 15;

    /**
     * Lama jurnal yang dibuka operator bisa diubah lagi.
     */
    public const int BUKA_KUNCI_JAM = 24;

    /**
     * @var array<string, array{string, string}>
     */
    private const array INDEKS_UNIK = [
        'pertemuan_kelas_unik_rombel' => ['blok', self::PESAN_BERSAMAAN],
        'pertemuan_kelas_unik_kelompok' => ['blok', self::PESAN_BERSAMAAN],
    ];

    private const string PESAN_SUDAH_ADA_PENGGANTI = 'Jam ini sudah punya guru pengganti.';

    /**
     * @var array<string, array{string, string}>
     */
    private const array INDEKS_UNIK_PENGGANTIAN = [
        'penggantian_guru_unik_rombel' => ['blok', self::PESAN_SUDAH_ADA_PENGGANTI],
        'penggantian_guru_unik_kelompok' => ['blok', self::PESAN_SUDAH_ADA_PENGGANTI],
    ];

    public function __construct(
        private PertemuanGuru $pertemuanGuru,
        private WaktuSekolah $waktuSekolah,
        private PemrosesFoto $pemrosesFoto,
        private PenutupanJurnalService $penutupanJurnal,
    ) {}

    /**
     * @param  array{tanggal?: mixed, blok?: mixed, versi?: mixed, status?: mixed, materi?: mixed, alasan?: mixed, keterangan_alasan?: mixed, kehadiran?: mixed, berizin?: mixed}  $data  berizin: id peserta yang bertanda izin atau sakit saat form dibuka
     *
     * @throws PelanggaranAturanPresensi
     * @throws ValidationException
     */
    public function isi(User $pelaku, array $data, ?UploadedFile $foto): PertemuanKelas
    {
        $guru = $pelaku->ptk;

        if (! $pelaku->status_aktif || $guru === null || ! $guru->adalahGuruAktif()) {
            throw PelanggaranAturanPresensi::bukanGuruAktif();
        }

        $blok = $this->blokGuru($guru, $data);

        if ($blok->digantikanBagi($guru)) {
            throw PelanggaranAturanPresensi::diserahkanKePengganti($blok->penggantian?->ptkPengganti->nama_lengkap ?? '');
        }

        $valid = $this->validasi($data);
        $status = StatusPertemuan::from($valid['status']);

        if ($blok->diLuarJadwal() && $status !== StatusPertemuan::Terlaksana) {
            throw ValidationException::withMessages(['status' => 'Pertemuan di luar jadwal hanya bisa disimpan terlaksana.']);
        }

        return $this->simpan($pelaku, $guru, $blok, $status, $valid, is_string($data['versi'] ?? null) ? $data['versi'] : null, $foto, null);
    }

    /**
     * Mengajar di luar jadwal hari ini sebagai ganti satu jam asli
     * (tukar jam). Sasaran dipilih dari kelas guru sendiri
     * (PertemuanGuru::pilihanSasaranTukar), jam ke- dari jam pelajaran hari
     * ini dan tidak boleh bertabrakan dengan blok guru itu yang lain. Jam
     * asli adalah blok terjadwal guru itu untuk sasaran yang sama, paling
     * jauh PertemuanGuru::BATAS_HARI_TUKAR hari dari hari ini, yang belum
     * terlaksana atau ditukar (PertemuanGuru::bolehJadiJamAsli).
     *
     * Satu transaksi menyimpan jurnal hari ini (jenis tukar, selalu
     * terlaksana, dengan aturan isi() yang sama: materi, foto, kehadiran,
     * dan batas 15 menit) dan jam asli berstatus ditukar dengan
     * ditukar_ke_id ke jurnal itu. Jurnal tidak terlaksana di jam asli
     * berubah menjadi ditukar; alasannya dibuang. Dicatat di log aktivitas.
     *
     * $data['tanggal'] adalah tanggal saat halaman dibuka dan harus sama
     * dengan hari ini menurut WaktuSekolah; kiriman dari halaman yang
     * dibuka kemarin ditolak, supaya jam yang dipilih tidak diam-diam
     * berlaku untuk hari berikutnya.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws PelanggaranAturanPresensi
     * @throws ValidationException
     */
    public function tukar(User $pelaku, array $data, ?UploadedFile $foto): PertemuanKelas
    {
        $guru = $pelaku->ptk;

        if (! $pelaku->status_aktif || $guru === null || ! $guru->adalahGuruAktif()) {
            throw PelanggaranAturanPresensi::bukanGuruAktif();
        }

        if (($data['tanggal'] ?? null) !== $this->waktuSekolah->hariIni()) {
            throw ValidationException::withMessages(['tanggal' => 'Hari sudah berganti sejak halaman ini dibuka. Muat ulang halaman, lalu pilih jamnya lagi.']);
        }

        $sasaran = is_string($data['sasaran'] ?? null) ? $data['sasaran'] : '';

        if (! array_key_exists($sasaran, $this->pertemuanGuru->pilihanSasaranTukar($guru))) {
            throw ValidationException::withMessages(['sasaran' => 'Pilih kelas yang Anda ajar.']);
        }

        $blok = $this->pertemuanGuru->blokTukar($guru, $sasaran, (int) ($data['jam_mulai_ke'] ?? 0), (int) ($data['jam_selesai_ke'] ?? 0));

        if ($blok === null) {
            throw ValidationException::withMessages(['jam_mulai_ke' => 'Pilih jam pelajaran hari ini.']);
        }

        foreach ($this->pertemuanGuru->pada($guru, $blok->tanggal)->blok as $lain) {
            if (! $lain->digantikanBagi($guru) && $lain->jamMulaiKe <= $blok->jamSelesaiKe && $lain->jamSelesaiKe >= $blok->jamMulaiKe) {
                throw ValidationException::withMessages(['jam_mulai_ke' => 'Jam itu bertabrakan dengan jam mengajar Anda yang lain.']);
            }
        }

        $asli = $this->jamAsli($guru, $sasaran, $data);
        $valid = $this->validasi(['status' => StatusPertemuan::Terlaksana->value, ...array_intersect_key($data, ['materi' => true, 'kehadiran' => true, 'berizin' => true])]);

        return $this->simpan($pelaku, $guru, $blok, StatusPertemuan::Terlaksana, $valid, null, $foto, $asli);
    }

    /**
     * Menunjuk guru pengganti untuk satu blok terjadwal guru yang
     * berhalangan, hari ini atau sesudahnya. Hanya akun aktif dengan
     * Create:PenggantianGuru (piket, operator); yang lain ditolak di sini,
     * tidak bergantung pada layar. Blok dikenali dari guru asal,
     * tanggal, dan kuncinya (PertemuanGuru::pada); blok yang sudah punya
     * pengganti atau jurnal ditolak. Pengganti harus guru aktif selain guru
     * asal yang tidak sedang mengajar di jam itu (guru blok itu sendiri,
     * PertemuanGuru::guruSibuk). Alasan dari daftar AlasanTidakTerlaksana
     * (lainnya dengan keterangan). Dicatat di log aktivitas.
     *
     * Urutan kunci: semester dan penugasan atau kelompok blok (bersama),
     * lalu baris pertemuan_kelas blok itu (eksklusif), lalu baris baru
     * penggantian_guru (indeks unik per blok menjadi galat field blok).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function tunjukPengganti(User $pelaku, array $data): PenggantianGuru
    {
        if (! $pelaku->status_aktif || ! $pelaku->can('Create:PenggantianGuru')) {
            throw new AuthorizationException('Anda tidak boleh menunjuk guru pengganti.');
        }

        /** @var array{tanggal: string, alasan: string, keterangan_alasan?: string|null} $valid */
        $valid = Validator::make($data, [
            'tanggal' => ['required', 'date_format:Y-m-d'],
            'alasan' => ['required', Rule::enum(AlasanTidakTerlaksana::class)->except(AlasanTidakTerlaksana::PulangLebihAwal)],
            'keterangan_alasan' => ['nullable', 'required_if:alasan,'.AlasanTidakTerlaksana::Lainnya->value, 'string', 'max:500'],
        ], [
            'tanggal.required' => 'Pilih tanggal.',
            'tanggal.date_format' => 'Pilih tanggal.',
            'alasan.required' => 'Pilih alasan guru berhalangan.',
            'alasan.enum' => 'Pilih alasan guru berhalangan.',
            'keterangan_alasan.required_if' => 'Tulis keterangan alasannya.',
            'keterangan_alasan.max' => 'Keterangan paling banyak 500 karakter.',
        ])->validate();

        if ($valid['tanggal'] < $this->waktuSekolah->hariIni()) {
            throw ValidationException::withMessages(['tanggal' => 'Guru pengganti hanya bisa ditunjuk untuk hari ini atau sesudahnya.']);
        }

        $asal = Ptk::query()->find($data['ptk_asal_id'] ?? null);
        $blok = null;

        foreach ($asal === null ? [] : $this->pertemuanGuru->pada($asal, $valid['tanggal'])->blok as $satu) {
            if ($satu->kunci() === ($data['blok'] ?? null) && ! $satu->diLuarJadwal() && ! $satu->menggantikanBagi($asal)) {
                $blok = $satu;
            }
        }

        if ($asal === null || $blok === null) {
            throw ValidationException::withMessages(['blok' => 'Pilih jam mengajar guru yang berhalangan.']);
        }

        if ($blok->penggantian !== null) {
            throw ValidationException::withMessages(['blok' => self::PESAN_SUDAH_ADA_PENGGANTI]);
        }

        if ($blok->jurnal !== null) {
            throw ValidationException::withMessages(['blok' => 'Jurnal jam ini sudah diisi, jadi gurunya tidak bisa diganti.']);
        }

        $pengganti = Ptk::query()->with('user')->find($data['ptk_pengganti_id'] ?? null);

        if ($pengganti === null || ! $pengganti->adalahGuruAktif() || (int) $pengganti->getKey() === (int) $asal->getKey()) {
            throw ValidationException::withMessages(['ptk_pengganti_id' => 'Pilih guru aktif sebagai pengganti.']);
        }

        $sibuk = [
            ...array_map(fn (Ptk $guru): int => (int) $guru->getKey(), $blok->guru),
            ...$this->pertemuanGuru->guruSibuk($blok->tanggal, $blok->jamMulaiKe, $blok->jamSelesaiKe),
        ];

        if (in_array((int) $pengganti->getKey(), $sibuk, true)) {
            throw ValidationException::withMessages(['ptk_pengganti_id' => "{$pengganti->nama_lengkap} sedang mengajar di jam itu."]);
        }

        return KeunikanDatabase::jaga(self::INDEKS_UNIK_PENGGANTIAN, fn (): PenggantianGuru => DB::transaction(function () use ($pelaku, $blok, $asal, $pengganti, $valid): PenggantianGuru {
            $this->kunciSasaran($blok);

            if ($this->jurnalTerkunci($blok) !== null) {
                throw ValidationException::withMessages(['blok' => 'Jurnal jam ini sudah diisi, jadi gurunya tidak bisa diganti.']);
            }

            $penggantian = PenggantianGuru::query()->create([
                'semester_id' => $this->semesterId($blok),
                'tanggal' => $blok->tanggal,
                'jam_mulai_ke' => $blok->jamMulaiKe,
                'jam_selesai_ke' => $blok->jamSelesaiKe,
                'rombel_id' => $blok->kelompok === null ? $blok->rombel?->getKey() : null,
                'kelompok_mapel_pilihan_id' => $blok->kelompok?->getKey(),
                'mata_pelajaran_id' => $blok->mataPelajaran->getKey(),
                'ptk_asal_id' => $asal->getKey(),
                'ptk_pengganti_id' => $pengganti->getKey(),
                'alasan' => $valid['alasan'],
                'keterangan_alasan' => ($valid['keterangan_alasan'] ?? null) ?: null,
                'ditunjuk_oleh' => $pelaku->getKey(),
            ]);

            activity('presensi')
                ->causedBy($pelaku)
                ->performedOn($penggantian)
                ->event(AksiPresensi::GuruPenggantiDitunjuk->value)
                ->withChanges(['attributes' => ['tanggal' => $blok->tanggal, 'jam' => $blok->jam(), 'kelas' => $blok->label(), 'guru_asal' => $asal->nama_lengkap, 'guru_pengganti' => $pengganti->nama_lengkap, 'alasan' => $valid['alasan']]])
                ->log(AksiPresensi::GuruPenggantiDitunjuk->label());

            return $penggantian;
        }, self::ATTEMPTS));
    }

    /**
     * Membatalkan penunjukan guru pengganti selama penggantinya belum
     * mengisi jurnal blok itu. Hanya akun aktif dengan
     * Delete:PenggantianGuru; yang lain ditolak di sini. Dicatat di log
     * aktivitas.
     *
     * @throws AuthorizationException
     * @throws PelanggaranAturanPresensi
     */
    public function batalkanPengganti(User $pelaku, PenggantianGuru $penggantian): void
    {
        if (! $pelaku->status_aktif || ! $pelaku->can('Delete:PenggantianGuru')) {
            throw new AuthorizationException('Anda tidak boleh membatalkan penunjukan guru pengganti.');
        }

        DB::transaction(function () use ($pelaku, $penggantian): void {
            $terkunci = PenggantianGuru::query()->with(['ptkAsal.user', 'ptkPengganti.user', 'rombel', 'kelompokMapelPilihan', 'mataPelajaran'])->lockForUpdate()->find($penggantian->getKey());

            if ($terkunci === null) {
                return;
            }

            if (PertemuanKelas::query()->where('penggantian_guru_id', $terkunci->getKey())->sharedLock()->exists()) {
                throw PelanggaranAturanPresensi::penggantiSudahMengisi();
            }

            activity('presensi')
                ->causedBy($pelaku)
                ->event(AksiPresensi::GuruPenggantiDibatalkan->value)
                ->withChanges(['attributes' => ['tanggal' => $terkunci->tanggal->toDateString(), 'jam' => $terkunci->jam(), 'kelas' => $terkunci->label(), 'guru_asal' => $terkunci->ptkAsal->nama_lengkap, 'guru_pengganti' => $terkunci->ptkPengganti->nama_lengkap]])
                ->log(AksiPresensi::GuruPenggantiDibatalkan->label());

            $terkunci->delete();
        }, self::ATTEMPTS);
    }

    /**
     * Membuka kunci jurnal tanggal yang sudah lewat (status apa pun) supaya
     * guru bloknya bisa mengubahnya lagi sampai BUKA_KUNCI_JAM jam dari
     * sekarang (dibuka_sampai). Hanya akun aktif dengan
     * BukaKunci:PertemuanKelas (operator; super_admin lewat Gate::before).
     * Alasan wajib. Jurnal hari ini belum terkunci, jadi ditolak. Dicatat di
     * log aktivitas beserta alasannya.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     * @throws PelanggaranAturanPresensi
     * @throws ValidationException
     */
    public function bukaKunci(User $pelaku, PertemuanKelas $jurnal, array $data): PertemuanKelas
    {
        if (! $pelaku->status_aktif || ! $pelaku->can('BukaKunci:PertemuanKelas')) {
            throw new AuthorizationException('Anda tidak boleh membuka kunci jurnal.');
        }

        /** @var array{alasan: string} $valid */
        $valid = Validator::make(['alasan' => is_string($data['alasan'] ?? null) ? trim($data['alasan']) : null], [
            'alasan' => ['required', 'string', 'max:500'],
        ], [
            'alasan.required' => 'Tulis alasan membuka kunci.',
            'alasan.max' => 'Alasan paling banyak 500 karakter.',
        ])->validate();

        return DB::transaction(function () use ($pelaku, $jurnal, $valid): PertemuanKelas {
            $terkunci = PertemuanKelas::query()->with(['rombel', 'kelompokMapelPilihan', 'mataPelajaran'])->lockForUpdate()->findOrFail($jurnal->getKey());

            if ($terkunci->tanggal->toDateString() >= $this->waktuSekolah->hariIni()) {
                throw PelanggaranAturanPresensi::jurnalBelumTerkunci();
            }

            $sampai = $this->waktuSekolah->sekarang()->addHours(self::BUKA_KUNCI_JAM);
            $terkunci->dibuka_sampai = $sampai;
            $terkunci->save();

            activity('presensi')
                ->causedBy($pelaku)
                ->performedOn($terkunci)
                ->event(AksiPresensi::KunciJurnalDibuka->value)
                ->withChanges(['attributes' => ['tanggal' => $terkunci->tanggal->toDateString(), 'jam' => $terkunci->jam(), 'kelas' => $terkunci->label(), 'alasan' => $valid['alasan'], 'dibuka_sampai' => $sampai->format('Y-m-d H:i')]])
                ->log(AksiPresensi::KunciJurnalDibuka->label());

            return $terkunci;
        }, self::ATTEMPTS);
    }

    /**
     * Mengisi atau mengganti alasan jam yang ditutup tidak terisi, dari
     * daftar AlasanTidakTerlaksana (lainnya dengan keterangan). Statusnya
     * tetap tidak terisi. Hanya akun aktif dengan IsiAlasan:PertemuanKelas
     * (piket dan operator). Dicatat di log aktivitas.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     * @throws PelanggaranAturanPresensi
     * @throws ValidationException
     */
    public function isiAlasan(User $pelaku, PertemuanKelas $jurnal, array $data): PertemuanKelas
    {
        if (! $pelaku->status_aktif || ! $pelaku->can('IsiAlasan:PertemuanKelas')) {
            throw new AuthorizationException('Anda tidak boleh mengisi alasan jam tidak terisi.');
        }

        /** @var array{alasan: string, keterangan_alasan?: string|null} $valid */
        $valid = Validator::make($data, [
            'alasan' => ['required', Rule::enum(AlasanTidakTerlaksana::class)->except(AlasanTidakTerlaksana::PulangLebihAwal)],
            'keterangan_alasan' => ['nullable', 'required_if:alasan,'.AlasanTidakTerlaksana::Lainnya->value, 'string', 'max:500'],
        ], [
            'alasan.required' => 'Pilih alasan jam tidak terisi.',
            'alasan.enum' => 'Pilih alasan jam tidak terisi.',
            'keterangan_alasan.required_if' => 'Tulis keterangan alasannya.',
            'keterangan_alasan.max' => 'Keterangan paling banyak 500 karakter.',
        ])->validate();

        return DB::transaction(function () use ($pelaku, $jurnal, $valid): PertemuanKelas {
            $terkunci = PertemuanKelas::query()->with(['rombel', 'kelompokMapelPilihan', 'mataPelajaran'])->lockForUpdate()->findOrFail($jurnal->getKey());

            if ($terkunci->status !== StatusPertemuan::TidakTerisi) {
                throw PelanggaranAturanPresensi::bukanTidakTerisi();
            }

            $keterangan = ($valid['keterangan_alasan'] ?? null) ?: null;
            $terkunci->fill([
                'alasan' => $valid['alasan'],
                'keterangan_alasan' => $keterangan,
                'asal_alasan' => null,
                'diubah_oleh' => $pelaku->getKey(),
            ])->save();

            activity('presensi')
                ->causedBy($pelaku)
                ->performedOn($terkunci)
                ->event(AksiPresensi::AlasanTidakTerisiDiisi->value)
                ->withChanges(['attributes' => ['tanggal' => $terkunci->tanggal->toDateString(), 'jam' => $terkunci->jam(), 'kelas' => $terkunci->label(), 'alasan' => $valid['alasan'], 'keterangan_alasan' => $keterangan]])
                ->log(AksiPresensi::AlasanTidakTerisiDiisi->label());

            return $terkunci;
        }, self::ATTEMPTS);
    }

    /**
     * Jurnal tanggal yang sudah lewat masih bisa diubah: kuncinya dibuka
     * operator dan batasnya belum lewat.
     */
    private function masihDibuka(?PertemuanKelas $jurnal): bool
    {
        return $jurnal !== null && $jurnal->masihDibukaPada($this->waktuSekolah->sekarang());
    }

    /**
     * Pemeriksaan sebelum transaksi, foto, lalu transaksi tulis() untuk
     * isi() dan tukar(). Foto baru dihapus lagi kalau transaksi gagal;
     * foto lama yang diganti dihapus sesudahnya.
     *
     * @param  array{status: string, materi?: string, alasan?: string, keterangan_alasan?: string|null, kehadiran?: array<int|string, string>, berizin?: array<int|string, int|string>}  $valid
     *
     * @throws PelanggaranAturanPresensi
     * @throws ValidationException
     */
    private function simpan(User $pelaku, Ptk $guru, BlokPertemuan $blok, StatusPertemuan $status, array $valid, ?string $versi, ?UploadedFile $foto, ?BlokPertemuan $asli): PertemuanKelas
    {
        if ($status === StatusPertemuan::Terlaksana && $this->waktuSekolah->sekarang()->lt(self::terlaksanaMulai($blok))) {
            throw PelanggaranAturanPresensi::terlaksanaBelumBolehDisimpan(self::terlaksanaMulai($blok)->format('H.i'));
        }

        $fotoBaru = $status === StatusPertemuan::Terlaksana && $foto !== null ? $this->simpanFoto($foto, $blok->tanggal) : null;

        try {
            [$jurnal, $fotoLama] = KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): array => DB::transaction(
                fn (): array => $this->tulis($pelaku, $guru, $blok, $status, $valid, $versi, $fotoBaru, $asli),
                self::ATTEMPTS,
            ));
        } catch (Throwable $exception) {
            if ($fotoBaru !== null) {
                Storage::disk(self::FOTO_DISK)->delete($fotoBaru);
            }

            throw $exception;
        }

        if ($fotoLama !== null && $fotoLama !== $jurnal->foto_bukti) {
            $this->hapusFoto($fotoLama);
        }

        return $jurnal;
    }

    /**
     * Jam asli yang dikirim untuk tukar(): blok guru itu pada asli_tanggal
     * dengan kunci asli_blok.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    private function jamAsli(Ptk $guru, string $sasaran, array $data): BlokPertemuan
    {
        $tanggal = is_string($data['asli_tanggal'] ?? null) ? $data['asli_tanggal'] : '';

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) !== 1) {
            throw ValidationException::withMessages(['asli_blok' => 'Pilih jam asli yang ditukar.']);
        }

        if (abs(CarbonImmutable::parse($this->waktuSekolah->hariIni())->diffInDays(CarbonImmutable::parse($tanggal))) > PertemuanGuru::BATAS_HARI_TUKAR) {
            throw ValidationException::withMessages(['asli_tanggal' => 'Jam asli paling jauh 6 hari sebelum atau sesudah hari ini.']);
        }

        foreach ($this->pertemuanGuru->pada($guru, $tanggal)->blok as $blok) {
            if ($blok->kunci() !== ($data['asli_blok'] ?? null) || PertemuanGuru::sasaranBlok($blok) !== $sasaran || $blok->diLuarJadwal() || $blok->digantikanBagi($guru) || $blok->menggantikanBagi($guru)) {
                continue;
            }

            self::periksaJamAsli($blok->jurnal);

            return $blok;
        }

        throw ValidationException::withMessages(['asli_blok' => 'Pilih jam asli dari kelas dan mapel yang sama.']);
    }

    /**
     * @throws ValidationException
     */
    private static function periksaJamAsli(?PertemuanKelas $jurnal): void
    {
        if ($jurnal?->status === StatusPertemuan::Terlaksana) {
            throw ValidationException::withMessages(['asli_blok' => 'Jam asli itu sudah terlaksana.']);
        }

        if ($jurnal?->status === StatusPertemuan::Ditukar) {
            throw ValidationException::withMessages(['asli_blok' => 'Jam asli itu sudah ditukar.']);
        }
    }

    /**
     * Siswa di $siswaId yang izin atau sakitnya pada $tanggal dibatalkan
     * (permohonan). Halaman Isi jurnal memakainya supaya draf di HP dari
     * sebelum pembatalan tidak dipulihkan.
     *
     * @param  list<int>  $siswaId
     * @return list<int> urut naik
     */
    public function izinDibatalkan(string $tanggal, array $siswaId): array
    {
        return PermohonanPresensiHari::query()
            ->where('tanggal', $tanggal)
            ->whereIn('siswa_id', $siswaId)
            ->where('status', StatusPermohonanHari::Dibatalkan->value)
            ->distinct()
            ->orderBy('siswa_id')
            ->pluck('siswa_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Menolak simpan dari halaman yang dibuka sebelum izin atau sakit seorang
     * peserta dibatalkan: siswa di $berizin (bertanda izin atau sakit saat
     * halaman dibuka) yang kini tidak lagi bertanda itu, dan tanggalnya
     * dibatalkan di permohonan. Tanpa ini isian lama menimpa hasil
     * pembatalan, atau "tidak hadir" dari halaman lama menjadi bolos. Versi
     * jurnal tidak menangkapnya karena pembatalan tidak mengubah jurnal.
     *
     * @param  array<int|string, int|string>  $berizin
     * @param  list<PesertaPertemuan>  $peserta
     *
     * @throws ValidationException
     */
    private function pastikanIzinBelumDibatalkan(string $tanggal, array $berizin, array $peserta): void
    {
        $idBerizin = array_map(intval(...), $berizin);
        $berubah = [];

        foreach ($peserta as $satu) {
            $id = (int) $satu->siswa->getKey();

            if (in_array($id, $idBerizin, true) && ! in_array($satu->penanda, [PenandaKehadiran::Izin, PenandaKehadiran::Sakit], true)) {
                $berubah[$id] = $satu->siswa->user->name;
            }
        }

        if ($berubah === []) {
            return;
        }

        $nama = array_intersect_key($berubah, array_flip($this->izinDibatalkan($tanggal, array_keys($berubah))));

        if ($nama !== []) {
            throw ValidationException::withMessages(['kehadiran' => 'Izin atau sakit '.implode(', ', $nama).' dibatalkan sejak halaman ini dibuka. Muat ulang halaman, lalu simpan lagi.']);
        }
    }

    /**
     * Pesan untuk form yang versinya sudah lewat. Menyebut akun yang
     * terakhir menyimpan (diubah_oleh: nama lengkap PTK-nya, atau nama
     * akunnya untuk piket dan operator tanpa PTK), bukan guru jurnal itu.
     * Kalau yang terakhir menyimpan adalah $pelaku sendiri (tab lain),
     * pesannya tanpa nama.
     */
    private function pesanVersiBasi(User $pelaku, PertemuanKelas $jurnal): string
    {
        if ((int) $jurnal->diubah_oleh === (int) $pelaku->getKey()) {
            return 'Jurnal sudah tersimpan. Muat ulang untuk melihat isinya.';
        }

        $pengubah = $jurnal->diubah_oleh === null ? null : User::query()->with('ptk')->find($jurnal->diubah_oleh);
        $nama = $pengubah === null ? $jurnal->ptk->nama_lengkap : ($pengubah->ptk->nama_lengkap ?? $pengubah->name);

        return "Jurnal ini baru saja disimpan oleh {$nama}. Muat ulang untuk melihat isinya.";
    }

    /**
     * Versi jurnal yang dikirim form bersama isiannya: waktu simpan
     * terakhir sampai detik. Dua simpan di detik yang sama tidak terbedakan.
     */
    public static function versi(?PertemuanKelas $jurnal): ?string
    {
        return $jurnal?->updated_at?->format('Y-m-d H:i:s');
    }

    /**
     * Saat paling awal jurnal blok ini boleh disimpan terlaksana:
     * MENIT_SEBELUM_MULAI menit sebelum jam pelajarannya dimulai.
     */
    public static function terlaksanaMulai(BlokPertemuan $blok): CarbonImmutable
    {
        return $blok->mulaiPada->subMinutes(self::MENIT_SEBELUM_MULAI);
    }

    /**
     * Path foto bukti sebuah jurnal kalau berada di FOTO_FOLDER dan ada di
     * disk, untuk disajikan lewat tautan bertanda tangan; selain itu null.
     */
    public function pathFotoUntukDisajikan(PertemuanKelas $jurnal): ?string
    {
        $path = $jurnal->foto_bukti;

        if ($path === null || ! $this->diFolderFoto($path) || ! Storage::disk(self::FOTO_DISK)->exists($path)) {
            return null;
        }

        return $path;
    }

    /**
     * @param  array{status: string, materi?: string, alasan?: string, keterangan_alasan?: string|null, kehadiran?: array<int|string, string>, berizin?: array<int|string, int|string>}  $valid
     * @return array{PertemuanKelas, string|null} jurnal dan foto lamanya
     */
    private function tulis(User $pelaku, Ptk $guru, BlokPertemuan $blok, StatusPertemuan $status, array $valid, ?string $versi, ?string $fotoBaru, ?BlokPertemuan $asli): array
    {
        $this->kunciSasaran($blok);
        $menggantikan = $blok->menggantikanBagi($guru);

        if ($menggantikan && ! PenggantianGuru::query()->whereKey($blok->penggantian?->getKey())->sharedLock()->exists()) {
            throw PelanggaranAturanPresensi::penugasanBerubah();
        }

        $terkunci = $this->jurnalTerkunci($blok);
        $tanggalLewat = $blok->tanggal < $this->waktuSekolah->hariIni();

        if ($tanggalLewat && ! $this->masihDibuka($terkunci)) {
            throw PelanggaranAturanPresensi::batasJurnalLewat();
        }

        if ($asli !== null && $terkunci !== null) {
            throw ValidationException::withMessages(['jam_mulai_ke' => 'Jam itu bertabrakan dengan jam mengajar Anda yang lain.']);
        }

        if ($terkunci?->status === StatusPertemuan::Ditukar) {
            $ke = $terkunci->ditukarKe;

            throw PelanggaranAturanPresensi::sudahDitukar($ke === null ? '' : $ke->tanggal->locale('id')->translatedFormat('l, j F Y'), (int) $ke?->jam_mulai_ke);
        }

        if ($terkunci !== null && $versi !== self::versi($terkunci)) {
            throw ValidationException::withMessages(['blok' => $this->pesanVersiBasi($pelaku, $terkunci)]);
        }

        $kehadiran = $terkunci === null
            ? new EloquentCollection
            : KehadiranKelas::query()->where('pertemuan_kelas_id', $terkunci->getKey())->orderBy('id')->lockForUpdate()->get();
        $fotoLama = $terkunci?->foto_bukti;
        $terlaksana = $status === StatusPertemuan::Terlaksana;
        $foto = $terlaksana ? ($fotoBaru ?? $fotoLama) : null;

        if ($terlaksana && $foto === null) {
            throw ValidationException::withMessages(['foto' => 'Lampirkan foto bukti mengajar.']);
        }

        $peserta = [];

        if ($terlaksana) {
            $peserta = $this->pertemuanGuru->peserta($blok->denganJurnal($terkunci?->setRelation('kehadiran', $kehadiran)));
            $idPeserta = array_map(fn (PesertaPertemuan $satu): int => (int) $satu->siswa->getKey(), $peserta);
            $this->pastikanIzinBelumDibatalkan($blok->tanggal, $valid['berizin'] ?? [], $peserta);

            if (array_diff(array_map(intval(...), array_keys($valid['kehadiran'] ?? [])), $idPeserta) !== []) {
                throw ValidationException::withMessages(['kehadiran' => 'Ada siswa yang bukan peserta pertemuan ini. Muat ulang halaman, lalu simpan lagi.']);
            }

            // Kiriman skorsing untuk siswa yang tidak (lagi) diskors, misalnya
            // karena BK membatalkan skorsing saat form terbuka, diabaikan:
            // status siswa itu dari peserta, siswa lain tersimpan apa adanya.
            foreach ($peserta as $satu) {
                $id = (int) $satu->siswa->getKey();

                if (($valid['kehadiran'][$id] ?? null) === StatusKehadiranKelas::Skorsing->value && $satu->penanda !== PenandaKehadiran::Skorsing) {
                    unset($valid['kehadiran'][$id]);
                }
            }
        }

        $jurnal = $terkunci ?? new PertemuanKelas([
            'semester_id' => $this->semesterId($blok),
            'tanggal' => $blok->tanggal,
            'jam_mulai_ke' => $blok->jamMulaiKe,
            'jam_selesai_ke' => $blok->jamSelesaiKe,
            'mulai' => $blok->mulai,
            'selesai' => $blok->selesai,
            'rombel_id' => $blok->kelompok === null ? $blok->rombel?->getKey() : null,
            'kelompok_mapel_pilihan_id' => $blok->kelompok?->getKey(),
            'mata_pelajaran_id' => $blok->mataPelajaran->getKey(),
            'jenis' => $asli !== null ? JenisPertemuan::Tukar : JenisPertemuan::Terjadwal,
            'diisi_oleh' => $pelaku->getKey(),
        ]);

        $jurnal->updated_at = $jurnal->freshTimestamp();
        $jurnal->penggantian_guru_id = $menggantikan ? $blok->penggantian?->getKey() : null;
        $jurnal->fill([
            'status' => $status,
            'alasan' => $terlaksana ? null : $valid['alasan'],
            'keterangan_alasan' => $terlaksana ? null : (($valid['keterangan_alasan'] ?? null) ?: null),
            'materi' => $terlaksana ? trim((string) ($valid['materi'] ?? '')) : null,
            'foto_bukti' => $foto,
            'ptk_id' => $guru->getKey(),
            'penugasan_mengajar_id' => $this->penugasanPengisi($blok, $guru)?->getKey(),
            'diubah_oleh' => $pelaku->getKey(),
        ])->save();

        if (! $terlaksana) {
            KehadiranKelas::query()->whereKey($kehadiran->modelKeys())->delete();
            $this->umumkanKehadiranBerubah($blok->tanggal, $kehadiran->pluck('siswa_id')->all());

            return [$jurnal, $fotoLama];
        }

        $tersimpan = $kehadiran->keyBy('siswa_id');
        $siswaBerubah = [];

        foreach ($peserta as $satu) {
            $id = (int) $satu->siswa->getKey();
            $diskors = $satu->penanda === PenandaKehadiran::Skorsing;
            $statusSiswa = match (true) {
                $diskors => StatusKehadiranKelas::Skorsing,
                isset($valid['kehadiran'][$id]) => StatusKehadiranKelas::from($valid['kehadiran'][$id]),
                default => $satu->status,
            };
            $baris = $tersimpan->get($id) ?? new KehadiranKelas(['pertemuan_kelas_id' => $jurnal->getKey(), 'siswa_id' => $id, 'rombel_id' => $satu->rombel->getKey()]);

            // Alpa sesudah izin atau skorsing dibatalkan yang dikirim balik form sebagai tidak hadir bukan perubahan guru.
            if (! $diskors && $baris->asal_status?->tidakPernahBolos() && $statusSiswa === $baris->status->untukGuru()) {
                $statusSiswa = $baris->status;
            }

            $asal = match (true) {
                $diskors && $baris->asal_status === AsalStatusKehadiran::SkorsingTidakHadir => $baris->asal_status,
                $diskors => AsalStatusKehadiran::Skorsing,
                $baris->exists && $baris->status === $statusSiswa => $baris->asal_status,
                default => AsalStatusKehadiran::Guru,
            };
            $baru = ! $baris->exists;
            $baris->fill(['status' => $statusSiswa, 'asal_status' => $asal, 'penanda' => $satu->penanda])->save();

            if ($baru || $baris->wasChanged('status')) {
                $siswaBerubah[] = $id;
            }
        }

        $this->umumkanKehadiranBerubah($blok->tanggal, $siswaBerubah);

        if ($tanggalLewat && $this->penutupanJurnal->sudahDitutup($blok->tanggal)) {
            $this->penutupanJurnal->tetapkanAlpaBolos($blok->tanggal, [(int) $jurnal->getKey()]);
        }

        if ($asli !== null) {
            $this->tandaiDitukar($pelaku, $guru, $asli, $jurnal);
        }

        return [$jurnal, $fotoLama];
    }

    /**
     * Memancarkan KehadiranKelasBerubah (sesudah commit) untuk siswa yang
     * baris kehadirannya dibuat, diubah statusnya, atau dihapus; tidak
     * memancarkan apa pun kalau tidak ada. Penetapan alpa dan bolos
     * (tetapkanAlpaBolos) memancarkan eventnya sendiri.
     *
     * @param  list<int|string>  $siswaId
     */
    private function umumkanKehadiranBerubah(string $tanggal, array $siswaId): void
    {
        if ($siswaId === []) {
            return;
        }

        $unik = array_values(array_unique(array_map(intval(...), $siswaId)));
        sort($unik);

        KehadiranKelasBerubah::dispatch($tanggal, $unik);
    }

    /**
     * Jam asli tukar(): dibuat atau diubah menjadi berstatus ditukar,
     * menunjuk jurnal tukar $tukar, sesudah diperiksa lagi dengan kunci.
     *
     * @throws ValidationException
     */
    private function tandaiDitukar(User $pelaku, Ptk $guru, BlokPertemuan $asli, PertemuanKelas $tukar): void
    {
        $terkunci = $this->jurnalTerkunci($asli);
        self::periksaJamAsli($terkunci);

        $baris = $terkunci ?? new PertemuanKelas([
            'semester_id' => $this->semesterId($asli),
            'tanggal' => $asli->tanggal,
            'jam_mulai_ke' => $asli->jamMulaiKe,
            'jam_selesai_ke' => $asli->jamSelesaiKe,
            'mulai' => $asli->mulai,
            'selesai' => $asli->selesai,
            'rombel_id' => $asli->kelompok === null ? $asli->rombel?->getKey() : null,
            'kelompok_mapel_pilihan_id' => $asli->kelompok?->getKey(),
            'mata_pelajaran_id' => $asli->mataPelajaran->getKey(),
            'jenis' => JenisPertemuan::Terjadwal,
            'diisi_oleh' => $pelaku->getKey(),
        ]);

        $baris->fill([
            'status' => StatusPertemuan::Ditukar,
            'alasan' => null,
            'keterangan_alasan' => null,
            'materi' => null,
            'foto_bukti' => null,
            'ptk_id' => $guru->getKey(),
            'penugasan_mengajar_id' => $this->penugasanPengisi($asli, $guru)?->getKey(),
            'diubah_oleh' => $pelaku->getKey(),
            'ditukar_ke_id' => $tukar->getKey(),
        ])->save();

        activity('presensi')
            ->causedBy($pelaku)
            ->performedOn($tukar)
            ->event(AksiPresensi::JamDitukar->value)
            ->withChanges(['attributes' => ['kelas' => $asli->label(), 'jam_asli' => $asli->tanggal.' '.$asli->jam(), 'diajar' => $tukar->tanggal->toDateString().' '.$this->labelJam($tukar)]])
            ->log(AksiPresensi::JamDitukar->label());
    }

    private function labelJam(PertemuanKelas $jurnal): string
    {
        return 'Jam ke-'.$jurnal->jam_mulai_ke.($jurnal->jam_selesai_ke > $jurnal->jam_mulai_ke ? '–'.$jurnal->jam_selesai_ke : '');
    }

    /**
     * Blok guru ini yang kuncinya dikirim, pada hari ini, atau pada tanggal
     * yang sudah lewat kalau jurnalnya sedang dibuka (masihDibuka).
     *
     * @param  array<string, mixed>  $data
     *
     * @throws PelanggaranAturanPresensi
     */
    private function blokGuru(Ptk $guru, array $data): BlokPertemuan
    {
        $tanggal = is_string($data['tanggal'] ?? null) ? $data['tanggal'] : '';
        $hariIni = $this->waktuSekolah->hariIni();

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) !== 1) {
            throw PelanggaranAturanPresensi::bukanJamMengajar();
        }

        if ($tanggal > $hariIni) {
            throw PelanggaranAturanPresensi::jurnalBelumBolehDiisi();
        }

        foreach ($this->pertemuanGuru->pada($guru, $tanggal)->blok as $blok) {
            if ($blok->kunci() !== ($data['blok'] ?? null)) {
                continue;
            }

            if ($tanggal < $hariIni && ! $this->masihDibuka($blok->jurnal)) {
                throw PelanggaranAturanPresensi::batasJurnalLewat();
            }

            return $blok;
        }

        throw $tanggal < $hariIni ? PelanggaranAturanPresensi::batasJurnalLewat() : PelanggaranAturanPresensi::bukanJamMengajar();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{status: string, materi?: string, alasan?: string, keterangan_alasan?: string|null, kehadiran?: array<int|string, string>, berizin?: array<int|string, int|string>}
     *
     * @throws ValidationException
     */
    private function validasi(array $data): array
    {
        /** @var array{status: string, materi?: string, alasan?: string, keterangan_alasan?: string|null, kehadiran?: array<int|string, string>, berizin?: array<int|string, int|string>} */
        return Validator::make($data, [
            'status' => ['required', Rule::in([StatusPertemuan::Terlaksana->value, StatusPertemuan::TidakTerlaksana->value])],
            'materi' => ['exclude_unless:status,'.StatusPertemuan::Terlaksana->value, 'required', 'string', 'max:2000'],
            'kehadiran' => ['exclude_unless:status,'.StatusPertemuan::Terlaksana->value, 'array'],
            'kehadiran.*' => ['exclude_unless:status,'.StatusPertemuan::Terlaksana->value, Rule::in([...array_keys(StatusKehadiranKelas::pilihanGuru()), StatusKehadiranKelas::Skorsing->value])],
            'berizin' => ['exclude_unless:status,'.StatusPertemuan::Terlaksana->value, 'array'],
            'berizin.*' => ['exclude_unless:status,'.StatusPertemuan::Terlaksana->value, 'integer'],
            'alasan' => ['exclude_unless:status,'.StatusPertemuan::TidakTerlaksana->value, 'required', Rule::enum(AlasanTidakTerlaksana::class)->except(AlasanTidakTerlaksana::PulangLebihAwal)],
            'keterangan_alasan' => ['exclude_unless:status,'.StatusPertemuan::TidakTerlaksana->value, 'nullable', 'required_if:alasan,'.AlasanTidakTerlaksana::Lainnya->value, 'string', 'max:500'],
        ], [
            'status.required' => 'Pilih apakah pertemuan terlaksana.',
            'status.in' => 'Pilih apakah pertemuan terlaksana.',
            'materi.required' => 'Tulis materi yang diajarkan.',
            'materi.max' => 'Materi paling banyak 2000 karakter.',
            'kehadiran.array' => 'Kehadiran tidak terbaca. Muat ulang halaman, lalu simpan lagi.',
            'kehadiran.*.in' => 'Pilih status kehadiran yang tersedia.',
            'alasan.required' => 'Pilih alasan pertemuan tidak terlaksana.',
            'alasan.enum' => 'Pilih alasan pertemuan tidak terlaksana.',
            'keterangan_alasan.required_if' => 'Tulis keterangan alasannya.',
            'keterangan_alasan.max' => 'Keterangan paling banyak 500 karakter.',
        ])->validate();
    }

    /**
     * Mengunci (bersama) semester blok, lalu penugasan atau kelompoknya,
     * sehingga keduanya tidak terhapus sebelum jurnal tersimpan. Penugasan
     * yang sudah hilang saat dikunci membuat simpan ditolak.
     *
     * @throws PelanggaranAturanPresensi
     */
    private function kunciSasaran(BlokPertemuan $blok): void
    {
        Semester::query()->whereKey($this->semesterId($blok))->sharedLock()->firstOrFail(['id']);

        if ($blok->kelompok !== null) {
            KelompokMapelPilihan::query()->whereKey($blok->kelompok->getKey())->sharedLock()->firstOrFail(['id']);

            return;
        }

        $terkunci = PenugasanMengajar::query()
            ->whereKey(array_map(fn (PenugasanMengajar $penugasan): mixed => $penugasan->getKey(), $blok->penugasan))
            ->orderBy('id')
            ->sharedLock()
            ->get(['id']);

        if ($terkunci->count() !== count($blok->penugasan)) {
            throw PelanggaranAturanPresensi::penugasanBerubah();
        }
    }

    private function jurnalTerkunci(BlokPertemuan $blok): ?PertemuanKelas
    {
        $query = PertemuanKelas::query()->where('tanggal', $blok->tanggal)->where('jam_mulai_ke', $blok->jamMulaiKe);

        if ($blok->kelompok !== null) {
            $query->where('kelompok_mapel_pilihan_id', $blok->kelompok->getKey());
        } else {
            $query->where('rombel_id', $blok->rombel?->getKey())->where('mata_pelajaran_id', $blok->mataPelajaran->getKey());
        }

        return $query->lockForUpdate()->first();
    }

    private function semesterId(BlokPertemuan $blok): int
    {
        return $blok->kelompok !== null ? (int) $blok->kelompok->semester_id : (int) $blok->penugasan[0]->semester_id;
    }

    private function penugasanPengisi(BlokPertemuan $blok, Ptk $guru): ?PenugasanMengajar
    {
        foreach ($blok->penugasan as $penugasan) {
            if ((int) $penugasan->ptk_id === (int) $guru->getKey()) {
                return $penugasan;
            }
        }

        return null;
    }

    /**
     * @throws ValidationException
     */
    private function simpanFoto(UploadedFile $foto, string $tanggal): string
    {
        $isi = (string) $foto->get();

        if (in_array((new finfo(FILEINFO_MIME_TYPE))->buffer($isi), self::JENIS_HEIC, true)) {
            throw ValidationException::withMessages(['foto' => self::PESAN_HEIC]);
        }

        try {
            $jpeg = $this->pemrosesFoto->proses($isi);
        } catch (FotoTidakSah $exception) {
            throw ValidationException::withMessages(['foto' => $exception->getMessage()]);
        }

        $path = self::FOTO_FOLDER.'/'.substr($tanggal, 0, 7).'/'.Str::uuid().'.jpg';
        Storage::disk(self::FOTO_DISK)->put($path, $jpeg);

        return $path;
    }

    private function hapusFoto(string $path): void
    {
        if ($this->diFolderFoto($path)) {
            Storage::disk(self::FOTO_DISK)->delete($path);
        }
    }

    private function diFolderFoto(string $path): bool
    {
        return str_starts_with($path, self::FOTO_FOLDER.'/')
            && ! str_contains($path, '..')
            && ! str_contains($path, '\\');
    }
}
