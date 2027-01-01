<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Academic\Services\WaliKelasService;
use App\Domains\Attendance\Enums\AksiPresensi;
use App\Domains\Attendance\Enums\JenisPermohonan;
use App\Domains\Attendance\Enums\KeadaanAwal;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\PemeriksaanPermohonan;
use App\Domains\Attendance\Enums\StatusPermohonanHari;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Models\PermohonanPresensiHari;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Satu-satunya penulis permohonan tidak hadir (izin atau sakit) dan
 * rinciannya per tanggal. Presensi gerbang hanya ditulis lewat
 * PresensiGerbangService. Alasan izin tidak pernah dikirim ke presensi,
 * jurnal, atau log aktivitas; yang ditulis di sana hanya
 * PermohonanPresensi::penanda().
 */
class PermohonanPresensiService
{
    public const int RENTANG_MAKS_HARI = 30;

    public const int MUNDUR_MAKS_HARI = 7;

    public const string PESAN_GAGAL = 'Gagal diterapkan karena galat sistem. Dicoba lagi otomatis.';

    private const int ATTEMPTS = 3;

    public function __construct(
        private WaktuSekolah $waktuSekolah,
        private JadwalPresensi $jadwalPresensi,
        private PeriodeAkademik $periodeAkademik,
        private RombelSiswa $rombelSiswa,
        private WaliKelasService $waliKelas,
        private PresensiGerbangService $gerbang,
        private SkorsingPresensi $skorsingPresensi,
    ) {}

    /**
     * Mencatat permohonan oleh wali kelas aktif rombel siswa saat ini. Izin
     * berlaku sejak dicatat: tanggal sampai hari ini langsung diterapkan
     * (terapkanHari), tanggal mendatang menunggu harinya.
     *
     * Rentang paling lama RENTANG_MAKS_HARI hari, mulai paling jauh
     * MUNDUR_MAKS_HARI hari kalender ke belakang, di dalam tahun ajaran
     * aktif; tanggal lampau hanya di semester yang belum berakhir. Satu siswa
     * paling banyak punya satu permohonan aktif per tanggal, dan tanggal yang
     * pernah ditolak operator tidak bisa dicatat ulang.
     *
     * @param  array<string, mixed>  $data  siswa_id, jenis, tanggal_mulai, tanggal_selesai, alasan
     * @return PermohonanPresensi dengan hasil tiap tanggal di relasi hari
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function catat(User $pelaku, array $data): PermohonanPresensi
    {
        $siswa = Siswa::query()->with('user')->find((int) ($data['siswa_id'] ?? 0));
        $rombel = $siswa === null ? null : $this->rombelYangDiwalikan($pelaku, $siswa);

        if ($siswa === null || $rombel === null) {
            throw new AuthorizationException('Hanya wali kelas siswa itu yang bisa mencatat izinnya.');
        }

        $data = $this->validasi($data);
        $tanggal = self::tanggalDalam($data['tanggal_mulai'], $data['tanggal_selesai']);
        $this->pastikanTanggalBebas((int) $siswa->getKey(), $tanggal);

        try {
            $permohonan = DB::transaction(function () use ($pelaku, $siswa, $rombel, $data, $tanggal): PermohonanPresensi {
                $permohonan = PermohonanPresensi::query()->create([
                    'siswa_id' => $siswa->getKey(),
                    'tahun_ajaran_id' => $rombel->tahun_ajaran_id,
                    'rombel_id' => $rombel->getKey(),
                    'jenis' => $data['jenis'],
                    'tanggal_mulai' => $data['tanggal_mulai'],
                    'tanggal_selesai' => $data['tanggal_selesai'],
                    'alasan' => $data['alasan'],
                    'diajukan_oleh' => $pelaku->getKey(),
                ]);

                foreach ($tanggal as $satu) {
                    $permohonan->hari()->create(['siswa_id' => $siswa->getKey(), 'tanggal' => $satu]);
                }

                activity('presensi')
                    ->causedBy($pelaku)
                    ->performedOn($permohonan)
                    ->event(AksiPresensi::PermohonanDicatat->value)
                    ->withProperties([
                        'siswa_id' => (int) $siswa->getKey(),
                        'jenis' => $data['jenis'],
                        'tanggal_mulai' => $data['tanggal_mulai'],
                        'tanggal_selesai' => $data['tanggal_selesai'],
                        'jumlah_hari' => count($tanggal),
                        'label' => "{$permohonan->penanda()} {$siswa->user->name}",
                    ])
                    ->log(AksiPresensi::PermohonanDicatat->label());

                return $permohonan;
            }, self::ATTEMPTS);
        } catch (UniqueConstraintViolationException $exception) {
            // Kiriman lain masuk di antara pemeriksaan dan tulisan.
            $this->pastikanTanggalBebas((int) $siswa->getKey(), $tanggal);

            throw $exception;
        }

        foreach ($permohonan->hari()->get() as $hari) {
            $this->terapkanHari($hari);
        }

        return $permohonan->load('hari');
    }

    /**
     * Menerapkan satu tanggal yang sudah tiba ke presensi gerbang, di
     * transaksinya sendiri. Hanya hari Menunggu atau Gagal yang diproses,
     * jadi aman dipanggil berkali-kali. Belum ada catatan: dicatat izin atau
     * sakit. Alpa dari penutupan: dikoreksi. Selain itu tanggalnya Dilewati
     * dengan alasan. Galat tak terduga menjadi status Gagal dan tidak
     * dilempar; log hanya memuat nomor permohonan dan jenis galat.
     */
    public function terapkanHari(PermohonanPresensiHari $hari): void
    {
        try {
            try {
                $this->terapkanDalamTransaksi((int) $hari->getKey());
            } catch (ValidationException) {
                // Catatan hari itu berubah di tengah jalan: baca sekali lagi.
                $this->terapkanDalamTransaksi((int) $hari->getKey());
            }
        } catch (ValidationException $exception) {
            $this->tandaiBelumDiterapkan($hari, StatusPermohonanHari::Dilewati, (string) collect($exception->errors())->flatten()->first());
        } catch (Throwable $exception) {
            $this->tandaiBelumDiterapkan($hari, StatusPermohonanHari::Gagal, self::PESAN_GAGAL);
            Log::error('Penerapan permohonan gagal.', ['permohonan_id' => $hari->permohonan_presensi_id, 'galat' => $exception::class]);
        }
    }

    /**
     * Menerapkan setiap tanggal Menunggu atau Gagal yang sudah tiba, dari
     * permohonan yang tidak dibatalkan dan tidak ditolak operator. Dipakai
     * perintah simas:terapkan-permohonan dan sebelum penutupan presensi,
     * supaya tanggal yang sudah berizin tidak sempat menjadi alpa.
     *
     * @return array{diterapkan: int, dilewati: int, gagal: int}
     */
    public function terapkanYangJatuhTempo(): array
    {
        $jatuhTempo = PermohonanPresensiHari::query()
            ->whereIn('status', [StatusPermohonanHari::Menunggu->value, StatusPermohonanHari::Gagal->value])
            ->where('tanggal', '<=', $this->waktuSekolah->hariIni())
            ->whereHas('permohonan', fn (Builder $permohonan): Builder => $permohonan
                ->whereNull('dibatalkan_pada')
                ->where('pemeriksaan', '!=', PemeriksaanPermohonan::Ditolak->value))
            ->orderBy('tanggal')
            ->orderBy('id')
            ->get();

        $hasil = ['diterapkan' => 0, 'dilewati' => 0, 'gagal' => 0];

        foreach ($jatuhTempo as $hari) {
            $this->terapkanHari($hari);
            $status = $hari->refresh()->status->value;

            if (array_key_exists($status, $hasil)) {
                $hasil[$status]++;
            }
        }

        return $hasil;
    }

    private function terapkanDalamTransaksi(int $hariId): void
    {
        DB::transaction(function () use ($hariId): void {
            $hari = PermohonanPresensiHari::query()->lockForUpdate()->findOrFail($hariId);
            $tanggal = $hari->tanggal->toDateString();

            if (! in_array($hari->status, [StatusPermohonanHari::Menunggu, StatusPermohonanHari::Gagal], true) || $tanggal > $this->waktuSekolah->hariIni()) {
                return;
            }

            $siswaId = (int) $hari->siswa_id;
            $alasanLewat = $this->alasanTidakDiterapkan($siswaId, $tanggal);
            $rekap = null;

            if ($alasanLewat === null) {
                $rekap = $this->gerbang->catatanSiswa($siswaId, $tanggal, kunci: true);
                $alasanLewat = $rekap === null || self::alpaDariPenutupan($rekap) ? null : self::alasanSudahTercatat($rekap);
            }

            if ($alasanLewat !== null) {
                $hari->update(['status' => StatusPermohonanHari::Dilewati, 'alasan_lewat' => $alasanLewat]);

                return;
            }

            $permohonan = $hari->permohonan;
            $pengaju = $permohonan->pengaju()->firstOrFail();
            $status = $permohonan->jenis->statusPresensi()->value;
            $keadaan = $rekap === null ? KeadaanAwal::Kosong : KeadaanAwal::Alpa;
            $rekap = $rekap === null
                ? $this->gerbang->catatManual($pengaju, [
                    'kelompok' => KelompokPresensi::Siswa->value,
                    'orang_id' => $siswaId,
                    'tanggal' => $tanggal,
                    'status' => $status,
                    'keterangan' => $permohonan->penanda(),
                ])
                : $this->gerbang->koreksi($pengaju, $rekap, [
                    'status' => $status,
                    'keterangan' => $permohonan->penanda(),
                    'alasan' => $permohonan->penanda(),
                ], StatusPresensi::Alpa);

            $hari->update([
                'status' => StatusPermohonanHari::Diterapkan,
                'alasan_lewat' => null,
                'keadaan_awal' => $keadaan,
                'presensi_harian_id' => $rekap->getKey(),
                'diterapkan_pada' => $this->waktuSekolah->sekarang(),
            ]);
        }, self::ATTEMPTS);
    }

    private function tandaiBelumDiterapkan(PermohonanPresensiHari $hari, StatusPermohonanHari $status, string $alasan): void
    {
        PermohonanPresensiHari::query()
            ->whereKey($hari->getKey())
            ->whereIn('status', [StatusPermohonanHari::Menunggu->value, StatusPermohonanHari::Gagal->value])
            ->update(['status' => $status->value, 'alasan_lewat' => mb_substr($alasan, 0, 255)]);
    }

    /**
     * Alasan tanggal itu tidak boleh diberi izin, di luar isi catatan gerbang,
     * atau null.
     */
    private function alasanTidakDiterapkan(int $siswaId, string $tanggal): ?string
    {
        if (PermohonanPresensiHari::query()->where('siswa_id', $siswaId)->where('tanggal', $tanggal)->where('ditolak', true)->exists()) {
            return 'Tanggal ini pernah ditolak operator.';
        }

        if (! $this->jadwalPresensi->untuk(KelompokPresensi::Siswa, $tanggal)->hariSekolah()) {
            return 'Bukan hari sekolah.';
        }

        if ($this->semesterSudahBerakhir($tanggal)) {
            return 'Semester sudah berakhir.';
        }

        return $this->skorsingPresensi->diskorsPada($siswaId, $tanggal) ? 'Siswa diskors pada hari itu.' : null;
    }

    private function semesterSudahBerakhir(string $tanggal): bool
    {
        $semester = $this->periodeAkademik->semesterPada($tanggal);

        return $semester !== null && $semester->tanggal_selesai->toDateString() < $this->waktuSekolah->hariIni();
    }

    private static function alpaDariPenutupan(PresensiHarian $rekap): bool
    {
        return $rekap->status === StatusPresensi::Alpa && $rekap->sumber === SumberPresensi::Otomatis;
    }

    private static function alasanSudahTercatat(PresensiHarian $rekap): string
    {
        return match (true) {
            $rekap->status === StatusPresensi::Alpa => 'Alpa ditulis petugas.',
            $rekap->status === StatusPresensi::Hadir && $rekap->menit_terlambat > 0 => "Terlambat {$rekap->menit_terlambat} menit.",
            $rekap->status === StatusPresensi::Hadir => 'Sudah tercatat Hadir.',
            default => "Sudah dicatat {$rekap->status->label()} oleh petugas.",
        };
    }

    /**
     * Rombel siswa saat ini bila $pelaku wali kelas aktifnya, selain itu null.
     */
    private function rombelYangDiwalikan(User $pelaku, Siswa $siswa): ?Rombel
    {
        $ptk = $pelaku->status_aktif ? $pelaku->ptk : null;

        if ($ptk === null || ! $ptk->adalahGuruAktif()) {
            return null;
        }

        $rombel = $this->rombelSiswa->rombelTahunAjaranAktif($siswa);

        foreach ($this->waliKelas->rombelDiwalikan($ptk) as $diwalikan) {
            if ($rombel !== null && $diwalikan->is($rombel)) {
                return $rombel;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{jenis: string, tanggal_mulai: string, tanggal_selesai: string, alasan: string}
     *
     * @throws ValidationException
     */
    private function validasi(array $data): array
    {
        $data['alasan'] = is_string($data['alasan'] ?? null)
            ? trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $data['alasan']))
            : null;

        $validator = Validator::make($data, [
            'jenis' => ['bail', 'required', 'string', Rule::enum(JenisPermohonan::class)],
            'tanggal_mulai' => ['bail', 'required', 'date_format:Y-m-d'],
            'tanggal_selesai' => ['bail', 'required', 'date_format:Y-m-d'],
            'alasan' => ['required', 'string', 'max:500'],
        ], [], ['jenis' => 'jenis', 'tanggal_mulai' => 'tanggal mulai', 'tanggal_selesai' => 'tanggal selesai', 'alasan' => 'alasan']);

        $validator->after(function ($validator) use ($data): void {
            if (! $validator->errors()->hasAny(['tanggal_mulai', 'tanggal_selesai'])) {
                foreach ($this->masalahRentang((string) $data['tanggal_mulai'], (string) $data['tanggal_selesai']) as $kolom => $pesan) {
                    $validator->errors()->add($kolom, $pesan);
                }
            }
        });

        /** @var array{jenis: string, tanggal_mulai: string, tanggal_selesai: string, alasan: string} $sah */
        $sah = $validator->validate();

        return $sah;
    }

    /**
     * @return array<string, string> kolom => pesan, kosong kalau rentang boleh
     */
    private function masalahRentang(string $mulai, string $selesai): array
    {
        if ($selesai < $mulai) {
            return ['tanggal_selesai' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.'];
        }

        if (count(self::tanggalDalam($mulai, $selesai)) > self::RENTANG_MAKS_HARI) {
            return ['tanggal_selesai' => 'Satu permohonan paling lama '.self::RENTANG_MAKS_HARI.' hari.'];
        }

        $hariIni = $this->waktuSekolah->hariIni();
        $batas = CarbonImmutable::parse($hariIni)->subDays(self::MUNDUR_MAKS_HARI)->toDateString();

        if ($mulai < $batas) {
            return ['tanggal_mulai' => 'Tanggal mulai paling jauh '.self::MUNDUR_MAKS_HARI." hari ke belakang, yaitu {$batas}."];
        }

        $tahunAjaran = $this->periodeAkademik->tahunAjaranAktif();

        if ($tahunAjaran === null) {
            return ['tanggal_mulai' => 'Belum ada tahun ajaran aktif.'];
        }

        $awal = $tahunAjaran->tanggal_mulai->toDateString();
        $akhir = $tahunAjaran->tanggal_selesai->toDateString();

        if ($mulai < $awal || $selesai > $akhir) {
            return [($mulai < $awal ? 'tanggal_mulai' : 'tanggal_selesai') => "Tanggal harus berada di tahun ajaran aktif ({$awal} sampai {$akhir})."];
        }

        if ($mulai < $hariIni && $this->semesterSudahBerakhir($mulai)) {
            return ['tanggal_mulai' => "Semester untuk tanggal {$mulai} sudah berakhir. Hubungi operator."];
        }

        return [];
    }

    /**
     * @param  list<string>  $tanggal
     *
     * @throws ValidationException
     */
    private function pastikanTanggalBebas(int $siswaId, array $tanggal): void
    {
        $hari = PermohonanPresensiHari::query()
            ->where('siswa_id', $siswaId)
            ->whereIn('tanggal', $tanggal)
            ->orderBy('tanggal')
            ->get();

        $ditolak = $hari->where('ditolak', true)->map(fn (PermohonanPresensiHari $satu): string => $satu->tanggal->toDateString())->unique();

        if ($ditolak->isNotEmpty()) {
            throw ValidationException::withMessages(['tanggal_mulai' => "Tanggal {$ditolak->implode(', ')} pernah ditolak operator. Hubungi operator."]);
        }

        $terpakai = $hari
            ->filter(fn (PermohonanPresensiHari $satu): bool => in_array($satu->status, StatusPermohonanHari::yangAktif(), true))
            ->map(fn (PermohonanPresensiHari $satu): string => $satu->tanggal->toDateString());

        if ($terpakai->isNotEmpty()) {
            throw ValidationException::withMessages(['tanggal_mulai' => "Sudah ada permohonan untuk tanggal {$terpakai->implode(', ')}."]);
        }
    }

    /**
     * @return list<string> setiap tanggal dari $mulai sampai $selesai
     */
    private static function tanggalDalam(string $mulai, string $selesai): array
    {
        $daftar = [];

        for ($tanggal = CarbonImmutable::parse($mulai); $tanggal->toDateString() <= $selesai; $tanggal = $tanggal->addDay()) {
            $daftar[] = $tanggal->toDateString();
        }

        return $daftar;
    }
}
