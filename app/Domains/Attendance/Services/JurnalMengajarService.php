<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Semester;
use App\Domains\Attendance\Enums\AlasanTidakTerlaksana;
use App\Domains\Attendance\Enums\StatusKehadiranKelas;
use App\Domains\Attendance\Enums\StatusPertemuan;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\FotoTidakSah;
use App\Domains\Foundation\Services\KeunikanDatabase;
use App\Domains\Foundation\Services\PemrosesFoto;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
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
 *   terkunci; tanggal yang belum tiba ditolak. Terlaksana baru bisa
 *   disimpan mulai 15 menit sebelum blok dimulai (terlaksanaMulai); tidak
 *   terlaksana boleh kapan saja di hari itu;
 * - form mengirim versi jurnal yang dibukanya (versi()). Kalau jurnal sudah
 *   disimpan orang lain sesudah itu, simpan ditolak dengan nama pengisi
 *   terakhirnya; setiap simpan memperbarui versinya, juga kalau hanya
 *   kehadiran yang berubah;
 * - penugasan blok yang sudah hilang saat dikunci membuat simpan ditolak;
 * - terlaksana: materi wajib, foto bukti wajib (foto baru, atau foto yang
 *   sudah tersimpan), dan kehadiran semua peserta tersimpan
 *   (PertemuanGuru::peserta): status yang dikirim guru, kalau tidak ada,
 *   status yang tersimpan atau status awal. Status yang boleh dikirim hanya
 *   pilihan guru (hadir, sakit, izin, dispensasi, tidak hadir), dan hanya
 *   untuk peserta. Siswa yang sudah tercatat tetap tercatat dengan rombel
 *   lamanya; anggota baru ditambahkan;
 * - tidak terlaksana: alasan wajib dari daftar (lainnya dengan
 *   keterangan); materi, foto, dan kehadiran dibuang;
 * - jam, mapel, dan sasaran disalin dari blok saat jurnal dibuat. ptk_id
 *   dan penugasan_mengajar_id adalah pengisi terakhir; diisi_oleh tetap
 *   akun yang pertama mengisi, diubah_oleh akun terakhir.
 *
 * Foto diproses PemrosesFoto (tegak, dikecilkan, tanpa metadata) sebelum
 * transaksi, disimpan di FOTO_FOLDER pada disk privat FOTO_DISK, dan
 * dihapus lagi kalau penyimpanan gagal. Foto yang diganti atau dibuang
 * dihapus sesudah transaksi selesai, dan hanya di dalam FOTO_FOLDER.
 *
 * Urutan kunci: semester (bersama), penugasan blok atau kelompoknya
 * (bersama), baris pertemuan_kelas blok itu (eksklusif, ditambah indeks
 * unik yang menjadi galat field lewat KeunikanDatabase), lalu baris
 * kehadiran_kelas-nya (eksklusif). Siswa, rombel, anggota, dan
 * presensi_harian hanya dibaca tanpa kunci. Modul ini tidak mengambil
 * kunci identitas dan tidak pernah menulis presensi_harian.
 */
class JurnalMengajarService
{
    public const string FOTO_DISK = 'local';

    public const string FOTO_FOLDER = 'jurnal-mengajar';

    public const string PESAN_BERSAMAAN = 'Jurnal pertemuan ini baru saja disimpan guru lain. Muat ulang halaman, lalu simpan lagi.';

    /**
     * Dua simpan pertama untuk blok yang sama bisa saling mengunci di celah
     * indeks; percobaan ulang lalu melihat baris yang lain.
     */
    private const int ATTEMPTS = 3;

    private const int MENIT_SEBELUM_MULAI = 15;

    /**
     * @var array<string, array{string, string}>
     */
    private const array INDEKS_UNIK = [
        'pertemuan_kelas_unik_rombel' => ['blok', self::PESAN_BERSAMAAN],
        'pertemuan_kelas_unik_kelompok' => ['blok', self::PESAN_BERSAMAAN],
    ];

    public function __construct(
        private PertemuanGuru $pertemuanGuru,
        private WaktuSekolah $waktuSekolah,
        private PemrosesFoto $pemrosesFoto,
    ) {}

    /**
     * @param  array{tanggal?: mixed, blok?: mixed, versi?: mixed, status?: mixed, materi?: mixed, alasan?: mixed, keterangan_alasan?: mixed, kehadiran?: mixed}  $data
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
        $valid = $this->validasi($data);
        $status = StatusPertemuan::from($valid['status']);
        $versi = is_string($data['versi'] ?? null) ? $data['versi'] : null;

        if ($status === StatusPertemuan::Terlaksana && $this->waktuSekolah->sekarang()->lt(self::terlaksanaMulai($blok))) {
            throw PelanggaranAturanPresensi::terlaksanaBelumBolehDisimpan(self::terlaksanaMulai($blok)->format('H.i'));
        }

        $fotoBaru = $status === StatusPertemuan::Terlaksana && $foto !== null ? $this->simpanFoto($foto, $blok->tanggal) : null;

        try {
            [$jurnal, $fotoLama] = KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): array => DB::transaction(
                fn (): array => $this->tulis($pelaku, $guru, $blok, $status, $valid, $versi, $fotoBaru),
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
     * @param  array{status: string, materi?: string, alasan?: string, keterangan_alasan?: string|null, kehadiran?: array<int|string, string>}  $valid
     * @return array{PertemuanKelas, string|null} jurnal dan foto lamanya
     */
    private function tulis(User $pelaku, Ptk $guru, BlokPertemuan $blok, StatusPertemuan $status, array $valid, ?string $versi, ?string $fotoBaru): array
    {
        $this->kunciSasaran($blok);
        $terkunci = $this->jurnalTerkunci($blok);

        if ($terkunci !== null && $versi !== self::versi($terkunci)) {
            throw ValidationException::withMessages(['blok' => "Jurnal ini baru saja disimpan oleh {$terkunci->ptk->nama_lengkap}. Muat ulang untuk melihat isinya."]);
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

            if (array_diff(array_map(intval(...), array_keys($valid['kehadiran'] ?? [])), $idPeserta) !== []) {
                throw ValidationException::withMessages(['kehadiran' => 'Ada siswa yang bukan peserta pertemuan ini. Muat ulang halaman, lalu simpan lagi.']);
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
            'diisi_oleh' => $pelaku->getKey(),
        ]);

        $jurnal->updated_at = $jurnal->freshTimestamp();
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

            return [$jurnal, $fotoLama];
        }

        $tersimpan = $kehadiran->keyBy('siswa_id');

        foreach ($peserta as $satu) {
            $id = (int) $satu->siswa->getKey();
            $statusSiswa = isset($valid['kehadiran'][$id]) ? StatusKehadiranKelas::from($valid['kehadiran'][$id]) : $satu->status;
            $baris = $tersimpan->get($id) ?? new KehadiranKelas(['pertemuan_kelas_id' => $jurnal->getKey(), 'siswa_id' => $id, 'rombel_id' => $satu->rombel->getKey()]);
            $baris->fill(['status' => $statusSiswa, 'penanda' => $satu->penanda])->save();
        }

        return [$jurnal, $fotoLama];
    }

    /**
     * Blok guru ini yang kuncinya dikirim, pada hari ini.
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

        if ($tanggal < $hariIni) {
            throw PelanggaranAturanPresensi::batasJurnalLewat();
        }

        if ($tanggal > $hariIni) {
            throw PelanggaranAturanPresensi::jurnalBelumBolehDiisi();
        }

        foreach ($this->pertemuanGuru->pada($guru, $tanggal)->blok as $blok) {
            if ($blok->kunci() === ($data['blok'] ?? null)) {
                return $blok;
            }
        }

        throw PelanggaranAturanPresensi::bukanJamMengajar();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{status: string, materi?: string, alasan?: string, keterangan_alasan?: string|null, kehadiran?: array<int|string, string>}
     *
     * @throws ValidationException
     */
    private function validasi(array $data): array
    {
        /** @var array{status: string, materi?: string, alasan?: string, keterangan_alasan?: string|null, kehadiran?: array<int|string, string>} */
        return Validator::make($data, [
            'status' => ['required', Rule::enum(StatusPertemuan::class)],
            'materi' => ['exclude_unless:status,'.StatusPertemuan::Terlaksana->value, 'required', 'string', 'max:2000'],
            'kehadiran' => ['exclude_unless:status,'.StatusPertemuan::Terlaksana->value, 'array'],
            'kehadiran.*' => ['exclude_unless:status,'.StatusPertemuan::Terlaksana->value, Rule::in(array_keys(StatusKehadiranKelas::pilihanGuru()))],
            'alasan' => ['exclude_unless:status,'.StatusPertemuan::TidakTerlaksana->value, 'required', Rule::enum(AlasanTidakTerlaksana::class)],
            'keterangan_alasan' => ['exclude_unless:status,'.StatusPertemuan::TidakTerlaksana->value, 'nullable', 'required_if:alasan,'.AlasanTidakTerlaksana::Lainnya->value, 'string', 'max:500'],
        ], [
            'status.required' => 'Pilih apakah pertemuan terlaksana.',
            'status.enum' => 'Pilih apakah pertemuan terlaksana.',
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
        try {
            $jpeg = $this->pemrosesFoto->proses((string) $foto->get());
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
