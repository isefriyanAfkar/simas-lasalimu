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
use App\Domains\Attendance\Enums\TindakanPembatalan;
use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Models\PermohonanPresensiHari;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PDOException;
use SensitiveParameter;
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

    public const string PESAN_GAGAL_SIMPAN = 'Permohonan gagal disimpan karena galat sistem. Coba lagi; bila berulang, hubungi operator.';

    private const int ATTEMPTS = 3;

    public function __construct(
        private WaktuSekolah $waktuSekolah,
        private JadwalPresensi $jadwalPresensi,
        private PeriodeAkademik $periodeAkademik,
        private RombelSiswa $rombelSiswa,
        private WaliKelasService $waliKelas,
        private PresensiGerbangService $gerbang,
        private SkorsingPresensi $skorsingPresensi,
        private PenutupanJurnalService $penutupanJurnal,
        private BuktiPermohonan $bukti,
    ) {}

    /**
     * Rombel tahun ajaran aktif yang saat ini diwalikan $pelaku; kosong bila
     * ia bukan wali kelas yang aktif (juga bila akun atau status gurunya
     * tidak aktif).
     *
     * @return list<Rombel>
     */
    public function rombelWali(User $pelaku): array
    {
        $ptk = $pelaku->status_aktif ? $pelaku->ptk : null;

        if ($ptk === null || ! $ptk->adalahGuruAktif()) {
            return [];
        }

        return $this->waliKelas->rombelDiwalikan($ptk);
    }

    /**
     * Siswa yang boleh dipilih wali kelas saat mencatat: anggota aktif rombel
     * yang diwalikannya.
     *
     * @return array<int, string> id siswa => "Nama (NIS) · rombel"
     */
    public function pilihanSiswaWali(User $pelaku): array
    {
        $pilihan = [];

        foreach ($this->rombelWali($pelaku) as $rombel) {
            foreach ($this->rombelSiswa->anggotaAktifBerurut($rombel) as $siswa) {
                $pilihan[(int) $siswa->getKey()] = "{$siswa->user->name} ({$siswa->nis}) · {$rombel->nama}";
            }
        }

        return $pilihan;
    }

    /**
     * Permohonan tahun ajaran aktif milik siswa yang saat ini ada di rombel
     * yang diwalikan $pelaku (hak mengikuti rombel sekarang, bukan rombel
     * saat dicatat). Kosong bila bukan wali kelas.
     *
     * @return Builder<PermohonanPresensi>
     */
    public function queryUntukWali(User $pelaku): Builder
    {
        $siswaId = [];

        foreach ($this->rombelWali($pelaku) as $rombel) {
            $siswaId = [...$siswaId, ...$this->rombelSiswa->anggota($rombel)->modelKeys()];
        }

        return PermohonanPresensi::query()
            ->whereIn('siswa_id', $siswaId)
            ->where('tahun_ajaran_id', $this->periodeAkademik->tahunAjaranAktif()?->getKey() ?? 0);
    }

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
     * @param  array<string, mixed>  $data  siswa_id, jenis, tanggal_mulai, tanggal_selesai, alasan,
     *                                      dan bukti (opsional; path berkas yang sudah diunggah,
     *                                      diperiksa BuktiPermohonan)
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

        $unggahan = $data['bukti'] ?? null;
        $data = $this->validasi($data);
        $bukti = $this->bukti->periksa($unggahan);
        $tanggal = self::tanggalDalam($data['tanggal_mulai'], $data['tanggal_selesai']);
        $this->pastikanTanggalBebas((int) $siswa->getKey(), $tanggal);

        $permohonan = $this->tanpaIsiGalat(null, 'alasan', function () use ($pelaku, $siswa, $rombel, $data, $tanggal, $bukti): PermohonanPresensi {
            try {
                return DB::transaction(function () use ($pelaku, $siswa, $rombel, $data, $tanggal, $bukti): PermohonanPresensi {
                    $permohonan = PermohonanPresensi::query()->create([
                        'siswa_id' => $siswa->getKey(),
                        'tahun_ajaran_id' => $rombel->tahun_ajaran_id,
                        'rombel_id' => $rombel->getKey(),
                        'jenis' => $data['jenis'],
                        'tanggal_mulai' => $data['tanggal_mulai'],
                        'tanggal_selesai' => $data['tanggal_selesai'],
                        'alasan' => $data['alasan'],
                        'bukti_path' => $bukti,
                        'diajukan_oleh' => $pelaku->getKey(),
                    ]);

                    foreach ($tanggal as $satu) {
                        $permohonan->hari()->create(['siswa_id' => $siswa->getKey(), 'tanggal' => $satu]);
                    }

                    $this->catatLog($pelaku, $permohonan, AksiPresensi::PermohonanDicatat, ['jumlah_hari' => count($tanggal)]);

                    return $permohonan;
                }, self::ATTEMPTS);
            } catch (UniqueConstraintViolationException $exception) {
                // Kiriman lain masuk di antara pemeriksaan dan tulisan.
                $this->pastikanTanggalBebas((int) $siswa->getKey(), $tanggal);

                throw $exception;
            }
        });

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
     * dilempar; log hanya memuat nomor permohonan, kelas galat, dan kode
     * galat.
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
            Log::error('Penerapan permohonan gagal.', ['permohonan_id' => $hari->permohonan_presensi_id, 'galat' => $exception::class, 'kode' => $exception->getCode()]);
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

    /**
     * Apa yang akan terjadi pada tiap tanggal aktif bila permohonan
     * dibatalkan (atau dipendekkan mulai $tanggalMasuk), tanpa menulis apa
     * pun. Hak aksesnya sama dengan batalkan.
     *
     * @return list<RencanaHariBatal>
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function rencanaPembatalan(User $pelaku, PermohonanPresensi $permohonan, ?string $tanggalMasuk = null): array
    {
        $sebagaiOperator = $this->pastikanBolehMembatalkan($pelaku, $permohonan);
        $terkini = PermohonanPresensi::query()->findOrFail($permohonan->getKey());
        $this->pastikanBelumDibatalkan($terkini);
        $mulaiDari = $tanggalMasuk === null ? null : $this->mulaiDibatalkan($terkini, $tanggalMasuk);
        $rencana = [];

        foreach ($this->hariAktif($terkini, $mulaiDari) as $hari) {
            $rencana[] = $this->rencanaHari($terkini, $hari, $sebagaiOperator, kunci: false);
        }

        return $rencana;
    }

    /**
     * Membatalkan semua tanggal aktif. Boleh: wali kelas aktif rombel siswa
     * saat ini, dan operator atau super admin. Wali kelas hanya bisa
     * membatalkan tanggal yang paling lama MUNDUR_MAKS_HARI hari yang lalu;
     * tanggal di semester yang sudah berakhir tidak bisa dibatalkan siapa
     * pun. Semua tanggal dalam satu transaksi. Lihat rencanaHari untuk apa
     * yang terjadi pada presensi tiap tanggal.
     *
     * @return list<RencanaHariBatal> hasil tiap tanggal
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function batalkan(User $pelaku, PermohonanPresensi $permohonan): array
    {
        return $this->batalkanMulai($pelaku, $permohonan, null);
    }

    /**
     * Siswa masuk lebih cepat: membatalkan tanggal mulai $tanggalMasuk saja,
     * dengan aturan yang sama dengan batalkan. Hasil pemeriksaan operator
     * tidak berubah.
     *
     * @return list<RencanaHariBatal> hasil tiap tanggal
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function pendekkan(User $pelaku, PermohonanPresensi $permohonan, string $tanggalMasuk): array
    {
        return $this->batalkanMulai($pelaku, $permohonan, $tanggalMasuk);
    }

    /**
     * Yang boleh membuka bukti: wali kelas aktif siswa saat ini, operator,
     * dan super admin. Dipakai PermohonanPresensiPolicy.
     */
    public function bolehMelihatBukti(User $pelaku, PermohonanPresensi $permohonan): bool
    {
        return $this->bolehMemeriksa($pelaku) || $this->waliKelasSiswanya($pelaku, $permohonan);
    }

    /**
     * Banyaknya permohonan yang masih menunggu diperiksa operator.
     */
    public function jumlahMenungguPemeriksaan(): int
    {
        return PermohonanPresensi::query()->menungguPemeriksaan()->count();
    }

    /**
     * Operator atau super admin membenarkan permohonan. Hanya menandai:
     * presensi, jurnal, dan poin tidak berubah.
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function konfirmasi(User $pelaku, PermohonanPresensi $permohonan): void
    {
        $this->pastikanPemeriksa($pelaku);

        $this->tanpaIsiGalat((int) $permohonan->getKey(), 'permohonan', fn () => DB::transaction(function () use ($pelaku, $permohonan): void {
            $terkunci = $this->kunciPermohonan($permohonan);
            $this->pastikanBisaDiperiksa($terkunci);
            $this->tandaiDiperiksa($pelaku, $terkunci, PemeriksaanPermohonan::Dikonfirmasi);
            $this->catatLog($pelaku, $terkunci, AksiPresensi::PermohonanDikonfirmasi);
        }, self::ATTEMPTS));
    }

    /**
     * Operator atau super admin menolak, dengan alasan (wajib, terlihat wali
     * kelas, tidak masuk log). Semua tanggal aktif dibatalkan lewat jalur
     * yang sama dengan batalkan, tanpa batas hari mundur, dan tidak bisa
     * dicatat ulang wali kelas. Ditolak seluruhnya bila ada tanggal di
     * semester yang sudah berakhir.
     *
     * @return list<RencanaHariBatal> hasil tiap tanggal
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function tolak(User $pelaku, PermohonanPresensi $permohonan, #[SensitiveParameter] string $alasan): array
    {
        $this->pastikanPemeriksa($pelaku);
        $alasan = self::rapikan($alasan);
        Validator::make(['alasan' => $alasan], ['alasan' => ['required', 'string', 'max:500']], [], ['alasan' => 'alasan penolakan'])->validate();

        return $this->tanpaIsiGalat((int) $permohonan->getKey(), 'alasan', fn (): array => DB::transaction(function () use ($pelaku, $permohonan, $alasan): array {
            $terkunci = $this->kunciPermohonan($permohonan);
            $this->pastikanBisaDiperiksa($terkunci);
            $hari = $terkunci->hari()->lockForUpdate()->get()->where('status', '!=', StatusPermohonanHari::Dibatalkan);

            if ($hari->contains(fn (PermohonanPresensiHari $satu): bool => $this->semesterSudahBerakhir($satu->tanggal->toDateString()))) {
                throw ValidationException::withMessages(['permohonan' => 'Sebagian tanggal permohonan ini ada di semester yang sudah berakhir, jadi tidak bisa ditolak.']);
            }

            PermohonanPresensiHari::query()->whereKey($hari->modelKeys())->update(['ditolak' => true]);
            $this->tandaiDiperiksa($pelaku, $terkunci, PemeriksaanPermohonan::Ditolak, $alasan);
            $hasil = $this->batalkanHari($pelaku, $terkunci, null, sebagaiOperator: true);
            $this->catatLog($pelaku, $terkunci, AksiPresensi::PermohonanDitolak, ['jumlah_hari' => count($hasil)]);

            return $hasil;
        }, self::ATTEMPTS));
    }

    /**
     * @return list<RencanaHariBatal>
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    private function batalkanMulai(User $pelaku, PermohonanPresensi $permohonan, ?string $tanggalMasuk): array
    {
        $sebagaiOperator = $this->pastikanBolehMembatalkan($pelaku, $permohonan);

        return $this->tanpaIsiGalat((int) $permohonan->getKey(), 'permohonan', fn (): array => DB::transaction(function () use ($pelaku, $permohonan, $tanggalMasuk, $sebagaiOperator): array {
            $terkunci = $this->kunciPermohonan($permohonan);
            $this->pastikanBelumDibatalkan($terkunci);
            $mulaiDari = $tanggalMasuk === null ? null : $this->mulaiDibatalkan($terkunci, $tanggalMasuk);
            $hasil = $this->batalkanHari($pelaku, $terkunci, $mulaiDari, $sebagaiOperator);
            $jumlah = count(array_filter($hasil, fn (RencanaHariBatal $satu): bool => $satu->tindakan->membatalkanHari()));

            if ($hasil !== [] && $jumlah === 0) {
                throw ValidationException::withMessages(['permohonan' => self::pesanSemuaTertahan($hasil)]);
            }

            $this->catatLog(
                $pelaku,
                $terkunci,
                $mulaiDari === null ? AksiPresensi::PermohonanDibatalkan : AksiPresensi::PermohonanDipendekkan,
                ['jumlah_hari' => $jumlah, ...($mulaiDari === null ? [] : ['mulai_dari' => $mulaiDari])],
            );

            return $hasil;
        }, self::ATTEMPTS));
    }

    /**
     * Penolakan bila tidak ada satu tanggal pun yang bisa dibatalkan. Saran
     * menghubungi operator hanya untuk tanggal yang lewat batas; tanggal di
     * semester yang berakhir tidak bisa dibatalkan siapa pun.
     *
     * @param  list<RencanaHariBatal>  $hasil
     */
    private static function pesanSemuaTertahan(array $hasil): string
    {
        $tetap = RencanaHariBatal::tertahan($hasil);
        $lewatBatas = $tetap[TindakanPembatalan::LewatBatas->value] ?? null;
        $satuSebab = count($tetap) === 1;

        $sebab = $satuSebab
            ? reset($tetap)['sebab']
            : implode('; ', array_map(fn (array $kelompok): string => "{$kelompok['rentang']} karena {$kelompok['sebab']}", $tetap));

        $saran = match (true) {
            $lewatBatas === null => '',
            $satuSebab => ' Hubungi operator.',
            default => " Hubungi operator bila {$lewatBatas['rentang']} perlu diubah.",
        };

        return "Tidak ada tanggal yang bisa dibatalkan: {$sebab}.{$saran}";
    }

    /**
     * Satu-satunya jalur pembatalan tanggal, dipakai batalkan, pendekkan, dan
     * tolak. Harus dipanggil di dalam transaksi dengan permohonan terkunci.
     * Permohonan ditandai dibatalkan bila tidak ada tanggal aktif tersisa.
     *
     * @return list<RencanaHariBatal>
     */
    private function batalkanHari(User $pelaku, PermohonanPresensi $permohonan, ?string $mulaiDari, bool $sebagaiOperator): array
    {
        $hasil = [];

        foreach ($this->hariAktif($permohonan, $mulaiDari, kunci: true) as $hari) {
            $rencana = $this->rencanaHari($permohonan, $hari, $sebagaiOperator, kunci: true);
            $this->kembalikanPresensi($pelaku, $permohonan, $hari, $rencana);

            if ($rencana->tindakan->membatalkanHari()) {
                $hari->update(['status' => StatusPermohonanHari::Dibatalkan, 'dibatalkan_pada' => $this->waktuSekolah->sekarang()]);
            }

            $hasil[] = $rencana;
        }

        if ($this->hariAktif($permohonan, null)->isEmpty()) {
            $permohonan->update(['dibatalkan_oleh' => $pelaku->getKey(), 'dibatalkan_pada' => $this->waktuSekolah->sekarang()]);
        }

        return $hasil;
    }

    /**
     * Keputusan untuk satu tanggal. Yang belum diterapkan cukup dibatalkan.
     * Yang sudah diterapkan: tetap berlaku bila semesternya berakhir atau
     * (wali kelas) lewat batas hari; tidak disentuh bila catatannya bukan
     * lagi buatan permohonan ini; bila ada tap yang ditolak karena izin ini,
     * menjadi hadir dari jam tap pertama; tanpa tap, catatan ditarik selama
     * gerbang belum ditutup atau hari itu tidak menuntut kehadiran, selain
     * itu kembali menjadi alpa.
     */
    private function rencanaHari(PermohonanPresensi $permohonan, PermohonanPresensiHari $hari, bool $sebagaiOperator, bool $kunci): RencanaHariBatal
    {
        $tanggal = $hari->tanggal->toDateString();
        $rencana = fn (TindakanPembatalan $tindakan, ?string $jamTap = null, ?int $menit = null): RencanaHariBatal => new RencanaHariBatal((int) $hari->getKey(), $tanggal, $tindakan, $jamTap, $menit);

        if ($hari->status !== StatusPermohonanHari::Diterapkan) {
            return $rencana(TindakanPembatalan::BelumBerlaku);
        }

        if ($this->semesterSudahBerakhir($tanggal)) {
            return $rencana(TindakanPembatalan::SemesterBerakhir);
        }

        if (! $sebagaiOperator && $tanggal < $this->batasMundur()) {
            return $rencana(TindakanPembatalan::LewatBatas);
        }

        $siswaId = (int) $hari->siswa_id;
        // Penutupan dikunci lebih dulu, urutan yang sama dengan tarikCatatan.
        $ditutup = $this->gerbang->gerbangSudahDitutup($tanggal, $kunci);
        $rekap = $this->gerbang->catatanSiswa($siswaId, $tanggal, $kunci);

        if ($rekap === null) {
            return $rencana(TindakanPembatalan::CatatanHilang);
        }

        if ((int) $rekap->getKey() !== $hari->presensi_harian_id || $rekap->status !== $permohonan->jenis->statusPresensi() || $rekap->keterangan !== $permohonan->penanda()) {
            return $rencana(TindakanPembatalan::SudahDiubah);
        }

        $jamTap = $hari->diterapkan_pada === null ? null : $this->gerbang->jamTapDitolakPertama($rekap, $hari->diterapkan_pada);
        $jam = $this->gerbang->wajibHadir($siswaId, $tanggal)
            ? $this->jadwalPresensi->untuk(KelompokPresensi::Siswa, $tanggal)->jam
            : null;

        if ($jam === null) {
            return $rencana($jamTap !== null || $this->gerbang->adaScan($rekap) ? TindakanPembatalan::TidakWajib : TindakanPembatalan::Ditarik);
        }

        if ($jamTap === null) {
            return $rencana($ditutup || $this->gerbang->adaScan($rekap) ? TindakanPembatalan::Alpa : TindakanPembatalan::Ditarik);
        }

        if (substr($jamTap, 0, 5) >= substr($jam->mulaiPulang, 0, 5)) {
            return $rencana(TindakanPembatalan::HadirTanpaMasuk, $jamTap);
        }

        return $rencana(TindakanPembatalan::Hadir, $jamTap, PresensiGerbangService::menitTerlambat(substr($jamTap, 0, 5).':00', $jam->batasMasuk));
    }

    /**
     * Mengubah presensi gerbang satu tanggal menurut $rencana, lalu
     * membetulkan kehadiran kelasnya. Baris kelas ditandai SEBELUM gerbang
     * berubah, supaya penyesuaian otomatis jurnal tidak menjadikannya bolos.
     * Tindakan yang tidak menyentuh gerbang tidak menyentuh jurnal.
     */
    private function kembalikanPresensi(User $pelaku, PermohonanPresensi $permohonan, PermohonanPresensiHari $hari, RencanaHariBatal $rencana): void
    {
        $siswaId = (int) $hari->siswa_id;
        $rekap = $this->gerbang->catatanSiswa($siswaId, $rencana->tanggal, kunci: true);

        if ($rekap === null || ! in_array($rencana->tindakan, [TindakanPembatalan::Ditarik, TindakanPembatalan::Alpa, TindakanPembatalan::Hadir, TindakanPembatalan::HadirTanpaMasuk], true)) {
            return;
        }

        $status = $permohonan->jenis->statusPresensi();
        $penanda = $permohonan->penanda();
        $this->penutupanJurnal->tandaiPembatalanIzin($rencana->tanggal, $siswaId, $status);

        match ($rencana->tindakan) {
            TindakanPembatalan::Ditarik => $this->gerbang->tarikCatatan($pelaku, $rekap, $status, $penanda),
            TindakanPembatalan::Alpa => $this->gerbang->kembalikanDariIzin($pelaku, $rekap, $status, null, $penanda),
            TindakanPembatalan::HadirTanpaMasuk => $this->gerbang->kembalikanDariIzin($pelaku, $rekap, $status, $rencana->jamTap, $penanda),
            default => $this->gerbang->koreksi($pelaku, $rekap, [
                'status' => StatusPresensi::Hadir->value,
                'jam_masuk' => substr((string) $rencana->jamTap, 0, 5),
                'keterangan' => null,
                'alasan' => $penanda,
            ], $status, olehPermohonan: true),
        };

        $this->penutupanJurnal->betulkanPembatalanIzin($rencana->tanggal, $siswaId, $pelaku);
    }

    /**
     * @return Collection<int, PermohonanPresensiHari> tanggal yang masih
     *                                                 menunggu, diterapkan, atau gagal, urut tanggal
     */
    private function hariAktif(PermohonanPresensi $permohonan, ?string $mulaiDari, bool $kunci = false): Collection
    {
        return PermohonanPresensiHari::query()
            ->where('permohonan_presensi_id', $permohonan->getKey())
            ->whereIn('status', array_map(fn (StatusPermohonanHari $status): string => $status->value, StatusPermohonanHari::yangAktif()))
            ->when($mulaiDari !== null, fn (Builder $query): Builder => $query->where('tanggal', '>=', $mulaiDari))
            ->when($kunci, fn (Builder $query): Builder => $query->lockForUpdate())
            ->orderBy('tanggal')
            ->get();
    }

    /**
     * @throws ValidationException
     */
    private function mulaiDibatalkan(PermohonanPresensi $permohonan, string $tanggalMasuk): string
    {
        Validator::make(['tanggal_masuk' => $tanggalMasuk], ['tanggal_masuk' => ['required', 'date_format:Y-m-d']], [], ['tanggal_masuk' => 'tanggal masuk'])->validate();

        $selesai = $permohonan->tanggal_selesai->toDateString();

        if ($tanggalMasuk > $selesai) {
            throw ValidationException::withMessages(['tanggal_masuk' => "Tanggal masuk harus di dalam rentang permohonan (sampai {$selesai})."]);
        }

        return $tanggalMasuk;
    }

    private function kunciPermohonan(PermohonanPresensi $permohonan): PermohonanPresensi
    {
        return PermohonanPresensi::query()->lockForUpdate()->findOrFail($permohonan->getKey());
    }

    /**
     * Operator atau super admin.
     */
    private function bolehMemeriksa(User $pelaku): bool
    {
        return $pelaku->status_aktif && $pelaku->can('Update:PermohonanPresensi');
    }

    /**
     * @throws AuthorizationException
     */
    private function pastikanPemeriksa(User $pelaku): void
    {
        if (! $this->bolehMemeriksa($pelaku)) {
            throw new AuthorizationException('Hanya operator yang bisa memeriksa permohonan.');
        }
    }

    /**
     * @return bool true bila $pelaku membatalkan sebagai operator, false bila
     *              sebagai wali kelas siswa itu
     *
     * @throws AuthorizationException
     */
    private function pastikanBolehMembatalkan(User $pelaku, PermohonanPresensi $permohonan): bool
    {
        if ($this->bolehMemeriksa($pelaku)) {
            return true;
        }

        if (! $this->waliKelasSiswanya($pelaku, $permohonan)) {
            throw new AuthorizationException('Hanya wali kelas siswa itu atau operator yang bisa membatalkan izinnya.');
        }

        return false;
    }

    /**
     * Wali kelas aktif rombel siswa itu saat ini.
     */
    private function waliKelasSiswanya(User $pelaku, PermohonanPresensi $permohonan): bool
    {
        $siswa = Siswa::query()->find($permohonan->siswa_id);

        return $siswa !== null && $this->rombelYangDiwalikan($pelaku, $siswa) !== null;
    }

    /**
     * @throws ValidationException
     */
    private function pastikanBelumDibatalkan(PermohonanPresensi $permohonan): void
    {
        if ($permohonan->dibatalkan_pada !== null) {
            throw ValidationException::withMessages(['permohonan' => 'Permohonan ini sudah dibatalkan.']);
        }
    }

    /**
     * @throws ValidationException
     */
    private function pastikanBisaDiperiksa(PermohonanPresensi $permohonan): void
    {
        if ($permohonan->pemeriksaan !== PemeriksaanPermohonan::BelumDiperiksa) {
            throw ValidationException::withMessages(['permohonan' => "Permohonan ini sudah diperiksa: {$permohonan->pemeriksaan->label()}."]);
        }

        $this->pastikanBelumDibatalkan($permohonan);
    }

    private function tandaiDiperiksa(User $pelaku, PermohonanPresensi $permohonan, PemeriksaanPermohonan $hasil, #[SensitiveParameter] ?string $alasanPenolakan = null): void
    {
        $permohonan->update([
            'pemeriksaan' => $hasil,
            'diperiksa_oleh' => $pelaku->getKey(),
            'diperiksa_pada' => $this->waktuSekolah->sekarang(),
            'alasan_penolakan' => $alasanPenolakan,
        ]);
    }

    /**
     * Log aktivitas permohonan, tanpa alasan izin maupun alasan penolakan.
     *
     * @param  array<string, mixed>  $tambahan
     */
    private function catatLog(User $pelaku, PermohonanPresensi $permohonan, AksiPresensi $aksi, array $tambahan = []): void
    {
        activity('presensi')
            ->causedBy($pelaku)
            ->performedOn($permohonan)
            ->event($aksi->value)
            ->withProperties([
                'siswa_id' => (int) $permohonan->siswa_id,
                'jenis' => $permohonan->jenis->value,
                'tanggal_mulai' => $permohonan->tanggal_mulai->toDateString(),
                'tanggal_selesai' => $permohonan->tanggal_selesai->toDateString(),
                ...$tambahan,
                'label' => "{$permohonan->penanda()} {$permohonan->siswa?->user->name}",
            ])
            ->log($aksi->label());
    }

    private function batasMundur(): string
    {
        return CarbonImmutable::parse($this->waktuSekolah->hariIni())->subDays(self::MUNDUR_MAKS_HARI)->toDateString();
    }

    /**
     * Menjalankan satu tulisan permohonan. Pesan galat database memuat isi
     * query, termasuk alasan izin atau alasan penolakan, jadi tidak pernah
     * diteruskan: yang dicatat hanya nomor permohonan, kelas galat, dan kode
     * galat, dan pelaku menerima pesan umum pada kolom $kolom.
     *
     * @template TNilai
     *
     * @param  Closure(): TNilai  $tulis
     * @return TNilai
     *
     * @throws ValidationException
     */
    private function tanpaIsiGalat(?int $permohonanId, string $kolom, Closure $tulis): mixed
    {
        try {
            return $tulis();
        } catch (PDOException $galat) {
            Log::error('Penulisan permohonan gagal.', ['permohonan_id' => $permohonanId, 'galat' => $galat::class, 'kode' => $galat->getCode()]);

            throw ValidationException::withMessages([$kolom => self::PESAN_GAGAL_SIMPAN]);
        }
    }

    private static function rapikan(#[SensitiveParameter] string $teks): string
    {
        return trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $teks));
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
        $diwalikan = $this->rombelWali($pelaku);

        if ($diwalikan === []) {
            return null;
        }

        $rombel = $this->rombelSiswa->rombelTahunAjaranAktif($siswa);

        foreach ($diwalikan as $satu) {
            if ($rombel !== null && $satu->is($rombel)) {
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
        $data['alasan'] = is_string($data['alasan'] ?? null) ? self::rapikan($data['alasan']) : null;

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
        $batas = $this->batasMundur();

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
