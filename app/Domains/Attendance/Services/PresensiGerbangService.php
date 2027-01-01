<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Attendance\Enums\AksiPresensi;
use App\Domains\Attendance\Enums\HasilScan;
use App\Domains\Attendance\Enums\JenisKejadianPresensi;
use App\Domains\Attendance\Enums\JenisPresensi;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPermohonanHari;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Enums\SumberPresensi;
use App\Domains\Attendance\Events\PresensiDihapus;
use App\Domains\Attendance\Events\PresensiTercatat;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Models\PenutupanPresensi;
use App\Domains\Attendance\Models\PermohonanPresensiHari;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Models\ScanPresensi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KeunikanDatabase;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\MessageBag;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The only place that writes gate attendance: scans (pindai), the daily
 * records they make, manual entries (catatManual) and corrections
 * (koreksi).
 *
 * Every scan is kept in scan_presensi, refused ones included. A scan is
 * refused, with a message for the kiosk, when:
 * - no card has the code; the card is deactivated; the holder is not active
 * - a student has no rombel in the active school year (RombelSiswa)
 * - attendance has not started: PengaturanPresensi::mulai_berlaku is empty
 *   or after today
 * - it is a holiday or no school day for the holder's group (JadwalPresensi)
 * - it is before arrival opens (mulai_masuk) or after the minute of the
 *   leaving limit (batas_pulang)
 * - the person is already recorded as izin, sakit, alpa or bolos that day
 *
 * Otherwise, on the school's clock (WaktuSekolah):
 * - before mulai_pulang, the first scan is the arrival: hadir, with the
 *   whole minutes after batas_masuk (07:15:59 is on time, 07:16:00 is one
 *   minute late); a later scan is a repeat (ganda) and changes nothing
 * - from mulai_pulang, the first scan is the leaving; without an arrival
 *   the person is hadir with the note "Tidak scan masuk."; a later scan is
 *   a repeat
 * A staff member's own attendance days (HariWajibPtkService) do not matter
 * here: whoever scans on a school day is present.
 *
 * Locks: only the person's daily record (presensi_harian, by its unique
 * person and date), FOR UPDATE, inside a transaction that retries on a
 * deadlock. Two scans of the same person meet there: the second waits, then
 * sees the first one's record and is a repeat. When both find no record and
 * the second one's insert breaks the unique index, it runs again and is a
 * repeat. A lock timeout or deadlock left after the retries ends as a
 * "scan again" message, never an error. The card, the holder, the rombel
 * and the schedule are read without locks, and no identity lock
 * (KunciIdentitas) is ever taken, so a scan never waits on an import or on
 * a change of student data.
 *
 * An arrival or a leaving is announced with PresensiTercatat after the
 * commit.
 */
class PresensiGerbangService
{
    private const int ATTEMPTS = 3;

    public const string PESAN_BERSAMAAN = 'Ada scan lain untuk kartu ini yang sedang diproses. Coba scan lagi.';

    public const string PESAN_DISKORS = 'Siswa sedang diskors. Batalkan skorsingnya dulu bila keliru.';

    public const string PESAN_SUDAH_DIUBAH = 'Presensi ini baru saja diubah petugas lain. Periksa lagi.';

    private const string KETERANGAN_TANPA_MASUK = 'Tidak scan masuk.';

    /**
     * @var array<string, array{string, string}>
     */
    private const array INDEKS_UNIK_MANUAL = [
        'presensi_harian_siswa_id_tanggal_unique' => ['orang_id', 'Presensi orang ini baru saja tercatat pada tanggal itu. Periksa daftar, lalu gunakan Koreksi.'],
        'presensi_harian_ptk_id_tanggal_unique' => ['orang_id', 'Presensi orang ini baru saja tercatat pada tanggal itu. Periksa daftar, lalu gunakan Koreksi.'],
    ];

    /**
     * Status presensi manual: alpa hanya dari penutupan harian dan bolos
     * hanya dari koreksi.
     *
     * @var list<StatusPresensi>
     */
    private const array STATUS_MANUAL = [StatusPresensi::Hadir, StatusPresensi::Izin, StatusPresensi::Sakit, StatusPresensi::DinasLuar, StatusPresensi::Dispensasi];

    public function __construct(
        private WaktuSekolah $waktuSekolah,
        private PengenalKartu $pengenalKartu,
        private JadwalPresensi $jadwalPresensi,
        private RombelSiswa $rombelSiswa,
        private PenutupanJurnalService $penutupanJurnal,
        private PeriodeAkademik $periodeAkademik,
        private SinkronAlasanJurnalService $sinkronAlasan,
        private SkorsingPresensi $skorsingPresensi,
    ) {}

    public function pindai(User $perangkat, string $dibaca): HasilPindai
    {
        $sekarang = $this->waktuSekolah->sekarang();
        $tanggal = $sekarang->toDateString();
        $jam = $sekarang->format('H:i:s');
        $dibaca = mb_substr(trim($dibaca), 0, 100);
        $dikenali = $this->pengenalKartu->kenali($dibaca);
        $kartu = $dikenali->kartu;
        $scan = [
            'jenis' => JenisPresensi::Gerbang,
            'dipindai_pada' => $sekarang->format('Y-m-d H:i:s'),
            'tanggal' => $tanggal,
            'kode_dibaca' => $dibaca,
            'kode_normal' => $dikenali->kodeNormal,
            'kartu_presensi_id' => $kartu?->getKey(),
            'siswa_id' => $kartu?->siswa_id,
            'ptk_id' => $kartu?->ptk_id,
            'metode' => $dikenali->metode,
            'perangkat_user_id' => $perangkat->getKey(),
        ];

        if ($kartu === null) {
            return $this->tolak($scan, 'Kartu tidak dikenal.', $jam);
        }

        $orang = $this->orang($kartu);

        if (! $kartu->aktif()) {
            return $this->tolak($scan, "Kartu ini sudah dinonaktifkan ({$kartu->alasan_nonaktif?->label()}). Hubungi petugas presensi.", $jam, $orang);
        }

        if ($orang['tidak_aktif'] !== null) {
            return $this->tolak($scan, "{$orang['nama']} tidak aktif ({$orang['tidak_aktif']}).", $jam, $orang);
        }

        $rombelId = null;

        if ($kartu->siswa !== null) {
            $rombel = $this->rombelSiswa->rombelTahunAjaranAktif($kartu->siswa);

            if ($rombel === null) {
                return $this->tolak($scan, "{$orang['nama']} belum punya rombel di tahun ajaran aktif.", $jam, $orang);
            }

            $rombelId = (int) $rombel->getKey();
            $orang['keterangan'] = $rombel->nama;
        }

        $mulaiBerlaku = app(PengaturanPresensi::class)->mulai_berlaku;

        if ($mulaiBerlaku === null) {
            return $this->tolak($scan, 'Presensi gerbang belum dimulai. Hubungi operator.', $jam, $orang);
        }

        if ($tanggal < $mulaiBerlaku) {
            return $this->tolak($scan, "Presensi gerbang baru berlaku mulai {$mulaiBerlaku}.", $jam, $orang);
        }

        $jadwal = $this->jadwalPresensi->untuk($kartu->kelompok(), $tanggal);

        if ($jadwal->libur !== null) {
            return $this->tolak($scan, "Hari ini libur: {$jadwal->libur->nama}.", $jam, $orang);
        }

        if ($jadwal->jam === null) {
            return $this->tolak($scan, 'Hari ini bukan hari sekolah.', $jam, $orang);
        }

        $menit = substr($jam, 0, 5);

        if ($menit < substr($jadwal->jam->mulaiMasuk, 0, 5)) {
            return $this->tolak($scan, 'Presensi masuk dibuka pukul '.self::tampilJam($jadwal->jam->mulaiMasuk).'.', $jam, $orang);
        }

        if ($this->jadwalPresensi->sudahSelesai($jadwal)) {
            return $this->tolak($scan, 'Presensi hari ini sudah ditutup pukul '.self::tampilJam($jadwal->jam->batasPulang).'.', $jam, $orang);
        }

        $catat = fn (): HasilPindai => DB::transaction(
            fn (): HasilPindai => $this->catat($scan, $kartu, $tanggal, $jam, $jadwal->jam, $rombelId, $perangkat, $orang),
            self::ATTEMPTS,
        );

        try {
            try {
                return $catat();
            } catch (UniqueConstraintViolationException) {
                // Another scan made the record between our locking read and
                // our insert: run again, now finding it.
                return $catat();
            }
        } catch (QueryException $exception) {
            if (! in_array($exception->errorInfo[1] ?? null, [1205, 1213], true)) {
                throw $exception;
            }

            return $this->tolak($scan, self::PESAN_BERSAMAAN, $jam, $orang);
        }
    }

    /**
     * Pilihan status presensi manual untuk kelompok itu, nilai => label.
     *
     * @return array<string, string>
     */
    public function pilihanStatusManual(KelompokPresensi $kelompok): array
    {
        return self::pilihanStatus(self::STATUS_MANUAL, $kelompok);
    }

    /**
     * Pilihan status koreksi untuk kelompok itu, nilai => label.
     *
     * @return array<string, string>
     */
    public function pilihanStatusKoreksi(KelompokPresensi $kelompok): array
    {
        return self::pilihanStatus(StatusPresensi::cases(), $kelompok);
    }

    /**
     * Presensi manual oleh petugas, untuk orang yang belum punya catatan
     * hari itu (misalnya kartu tertinggal, atau kabar sakit dari orang tua).
     *
     * Aturan:
     * - kelompok dan orang_id menunjuk siswa, atau PTK aktif. Siswa yang
     *   sudah Lulus atau Keluar boleh untuk tanggal sebelum hari ini yang
     *   tidak sesudah tanggal_keluar-nya; hari ini siswa harus aktif. Rombel
     *   siswa diambil dari tahun ajaran yang memuat tanggal catatan (aktif
     *   atau tidak), jadi 26 Juni yang dicatat awal Juli memakai rombel
     *   tahun ajaran lama; ditolak kalau tanggal itu tidak masuk tahun
     *   ajaran mana pun atau siswa tidak punya rombel di tahun ajaran itu;
     * - tanggal hari ini atau sebelumnya, tidak sebelum mulai_berlaku
     *   PengaturanPresensi (tanpa presensi manual sebelum presensi dimulai),
     *   dan hari sekolah bagi kelompok itu (JadwalPresensi);
     * - status hadir, izin, sakit, dinas luar (hanya PTK), atau dispensasi
     *   (hanya siswa) (pilihanStatusManual); alpa hanya dari penutupan
     *   harian dan bolos hanya dari koreksi. Hadir wajib punya jam_masuk
     *   (JJ:MM), yang dipakai menghitung menit terlambat seperti scan. Untuk
     *   tanggal hari ini, jam masuk tidak boleh lebih lambat dari jam sekolah
     *   saat dicatat. Status lain tidak menyimpan jam;
     * - orang yang sudah punya catatan hari itu ditolak; itu lewat koreksi;
     * - siswa yang sedang diskors pada tanggal itu (dibaca lewat kontrak
     *   SkorsingPresensi) tidak boleh dicatat Hadir secara manual: ditolak
     *   dengan pesan PESAN_DISKORS pada kolom orang_id (keputusan 18
     *   Desember 2026). Hanya status Hadir yang ditolak; status lain, scan
     *   di kios, dan koreksi tidak berubah. Dibaca dengan kunci bersama
     *   sesudah baris dibuat, di transaksi yang sama, sehingga skorsing
     *   yang ditulis bersamaan menunggu atau terlihat di sini.
     *
     * Dicatat di log atas nama petugas (event presensi_manual) dan diumumkan
     * dengan PresensiTercatat (manual) sesudah commit. Siswa yang dicatat
     * pada tanggal yang jurnalnya sudah ditutup: kehadiran kelas dari
     * penutupan ikut dihitung ulang, di transaksi yang sama
     * (PenutupanJurnalService::sesuaikanDenganGerbang). PTK: alasan jam
     * tidak terisi ikut disinkronkan (SinkronAlasanJurnalService). Mengunci
     * catatan orang itu pada tanggal itu, dan baris kehadiran kelas yang
     * berubah.
     *
     * @param  array<string, mixed>  $data  kelompok, orang_id, tanggal, status, jam_masuk, keterangan
     *
     * @throws ValidationException
     */
    public function catatManual(User $petugas, array $data): PresensiHarian
    {
        $data['keterangan'] = is_string($data['keterangan'] ?? null) ? self::rapikan($data['keterangan']) : null;

        $validator = Validator::make($data, [
            'kelompok' => ['bail', 'required', 'string', Rule::enum(KelompokPresensi::class)],
            'orang_id' => ['bail', 'required', 'integer'],
            'tanggal' => ['bail', 'required', 'date_format:Y-m-d'],
            'status' => ['bail', 'required', 'string', Rule::in(array_map(fn (StatusPresensi $status): string => $status->value, self::STATUS_MANUAL))],
            'jam_masuk' => ['nullable', 'string'],
            'keterangan' => ['nullable', 'string', 'max:500'],
        ], [], ['kelompok' => 'kelompok', 'orang_id' => 'nama', 'tanggal' => 'tanggal', 'status' => 'status', 'jam_masuk' => 'jam masuk', 'keterangan' => 'keterangan']);

        $orang = null;
        $jamPresensi = null;

        $validator->after(function ($validator) use ($data, &$orang, &$jamPresensi): void {
            $galat = $validator->errors();

            if (! $galat->hasAny(['kelompok', 'orang_id'])) {
                $orang = $this->orangManual(KelompokPresensi::from((string) $data['kelompok']), (int) $data['orang_id']);

                if ($orang['pesan'] !== null) {
                    $galat->add('orang_id', $orang['pesan']);
                }
            }

            if (! $galat->hasAny(['kelompok', 'tanggal'])) {
                $pesan = $this->masalahTanggal(KelompokPresensi::from((string) $data['kelompok']), (string) $data['tanggal'], $jamPresensi);

                if ($pesan !== null) {
                    $galat->add('tanggal', $pesan);
                }
            }

            if (! $galat->hasAny(['kelompok', 'orang_id', 'tanggal']) && $orang['model'] instanceof Siswa) {
                $this->siswaTidakAktifPadaTanggal($orang['model'], $orang['nama'], (string) $data['tanggal'], $galat);
            }

            if (! $galat->hasAny(['kelompok', 'orang_id', 'tanggal']) && $orang['model'] instanceof Siswa) {
                $this->rombelPadaTanggal($orang, (string) $data['tanggal'], $galat);
            }

            if (! $galat->hasAny(['kelompok', 'status']) && ($pesan = self::statusBukanUntuk(StatusPresensi::from((string) $data['status']), KelompokPresensi::from((string) $data['kelompok']))) !== null) {
                $galat->add('status', $pesan);
            }

            if (! $galat->has('status') && $data['status'] === StatusPresensi::Hadir->value) {
                if (blank($data['jam_masuk'] ?? null)) {
                    $galat->add('jam_masuk', 'Jam masuk wajib diisi kalau hadir.');
                } elseif (! self::jamSah((string) $data['jam_masuk'])) {
                    $galat->add('jam_masuk', 'Jam masuk harus berformat JJ:MM, misalnya 07:15.');
                } elseif (! $galat->has('tanggal') && ($pesan = $this->jamMasukSesudahSekarang((string) $data['tanggal'], (string) $data['jam_masuk'])) !== null) {
                    $galat->add('jam_masuk', $pesan);
                }
            }
        });

        $validator->validate();

        /** @var array{model: Siswa|Ptk, nama: string, rombel_id: int|null, pesan: null} $orang */
        /** @var JamPresensi $jamPresensi */
        $status = StatusPresensi::from((string) $data['status']);
        $jamMasuk = $status === StatusPresensi::Hadir ? self::jamNormal((string) $data['jam_masuk']) : null;
        $kelompok = KelompokPresensi::from((string) $data['kelompok']);
        $tanggal = (string) $data['tanggal'];

        return KeunikanDatabase::jaga(self::INDEKS_UNIK_MANUAL, fn (): PresensiHarian => DB::transaction(function () use ($petugas, $orang, $jamPresensi, $status, $jamMasuk, $kelompok, $tanggal, $data): PresensiHarian {
            $kolom = $kelompok === KelompokPresensi::Siswa ? 'siswa_id' : 'ptk_id';
            $ada = PresensiHarian::query()->where($kolom, $orang['model']->getKey())->where('tanggal', $tanggal)->lockForUpdate()->first();

            if ($ada !== null) {
                throw ValidationException::withMessages(['orang_id' => "{$orang['nama']} sudah tercatat {$ada->status->label()} pada {$tanggal}. Gunakan Koreksi."]);
            }

            $rekap = PresensiHarian::query()->create([
                'kelompok' => $kelompok,
                'siswa_id' => $kelompok === KelompokPresensi::Siswa ? $orang['model']->getKey() : null,
                'ptk_id' => $kelompok === KelompokPresensi::Ptk ? $orang['model']->getKey() : null,
                'tanggal' => $tanggal,
                'status' => $status,
                'jam_masuk' => $jamMasuk,
                'menit_terlambat' => $jamMasuk === null ? null : self::menitTerlambat($jamMasuk, $jamPresensi->batasMasuk),
                'sumber' => SumberPresensi::Manual,
                'keterangan' => $data['keterangan'],
                'rombel_id' => $orang['rombel_id'],
                'dicatat_oleh' => $petugas->getKey(),
            ]);

            if ($kelompok === KelompokPresensi::Siswa && $status === StatusPresensi::Hadir && $this->skorsingPresensi->diskorsPada((int) $orang['model']->getKey(), $tanggal)) {
                throw ValidationException::withMessages(['orang_id' => self::PESAN_DISKORS]);
            }

            activity('presensi')
                ->causedBy($petugas)
                ->performedOn($rekap)
                ->event(AksiPresensi::PresensiManual->value)
                ->withChanges(['attributes' => array_filter(['status' => $status->value, 'jam_masuk' => $jamMasuk, 'keterangan' => $data['keterangan']], fn (?string $nilai): bool => $nilai !== null)])
                ->withProperties(['label' => $this->labelRekap($rekap)])
                ->log(AksiPresensi::PresensiManual->label());

            if ($kelompok === KelompokPresensi::Siswa) {
                $this->penutupanJurnal->sesuaikanDenganGerbang($petugas, $tanggal, (int) $orang['model']->getKey());
            } elseif ($kelompok === KelompokPresensi::Ptk) {
                $this->sinkronAlasan->sinkronPtk($petugas, (int) $orang['model']->getKey(), $tanggal, $status, $data['keterangan'] ?? null);
            }

            PresensiTercatat::dispatch((int) $rekap->getKey(), JenisKejadianPresensi::Manual);

            return $rekap;
        }, self::ATTEMPTS));
    }

    /**
     * Koreksi oleh petugas, dengan alasan (wajib): status apa pun yang boleh
     * untuk kelompok catatan itu (termasuk bolos; dinas luar hanya PTK,
     * dispensasi hanya siswa), jam masuk, jam pulang, dan keterangan
     * (misalnya nomor surat tugas; kosong menghapusnya). Kunci yang tidak
     * dikirim tetap nilainya. Hasil berstatus hadir wajib punya jam masuk.
     * Jam masuk baru untuk tanggal hari ini tidak boleh lebih lambat dari jam
     * sekolah saat dicatat. Selama jam masuk tetap sama (juga kalau dikirim
     * tanpa detiknya), menit terlambat tetap seperti dihitung dulu; jam masuk
     * baru dihitung terhadap batas masuk tanggal itu (JadwalPresensi, versi
     * mingguan yang berlaku pada tanggal itu); tanpa jam masuk tidak ada
     * menit terlambat. Jam pulang tidak sebelum jam masuk. Koreksi yang
     * tidak mengubah apa pun ditolak. Dengan $statusDiharapkan, koreksi juga
     * ditolak bila status catatan (dibaca sesudah dikunci) sudah lain, supaya
     * tulisan petugas lain tidak tertimpa.
     *
     * Catatan buatan permohonan izin atau sakit yang masih aktif ditolak untuk
     * semua peran selama semester tanggalnya belum berakhir; permohonannya
     * dibatalkan lebih dulu. Hanya pembatalan oleh PermohonanPresensiService
     * yang mengisi $olehPermohonan, karena saat itu harinya masih aktif.
     *
     * sumber catatan menjadi koreksi dan diubah_oleh petugas itu. Dicatat di
     * log (event presensi_dikoreksi) dengan nilai lama, nilai baru, dan
     * alasannya, lalu diumumkan dengan PresensiTercatat (koreksi) sesudah
     * commit. Status atau jam masuk siswa yang dikoreksi pada tanggal yang
     * jurnalnya sudah ditutup ikut menghitung ulang kehadiran kelas yang
     * ditetapkan sistem, di transaksi yang sama
     * (PenutupanJurnalService::sesuaikanDenganGerbang). Status atau
     * keterangan PTK yang berubah ikut menyinkronkan alasan jam tidak
     * terisi (SinkronAlasanJurnalService). Mengunci catatan itu dan baris
     * kehadiran kelas yang berubah.
     *
     * @param  array<string, mixed>  $data  status, jam_masuk, jam_pulang, keterangan, alasan
     *
     * @throws ValidationException
     */
    public function koreksi(User $petugas, PresensiHarian $rekap, array $data, ?StatusPresensi $statusDiharapkan = null, bool $olehPermohonan = false): PresensiHarian
    {
        $data['alasan'] = is_string($data['alasan'] ?? null) ? self::rapikan($data['alasan']) : null;

        if (array_key_exists('keterangan', $data)) {
            $data['keterangan'] = is_string($data['keterangan']) ? self::rapikan($data['keterangan']) : null;
        }

        $validator = Validator::make($data, [
            'status' => ['bail', 'required', 'string', Rule::enum(StatusPresensi::class)],
            'jam_masuk' => ['nullable', 'string'],
            'jam_pulang' => ['nullable', 'string'],
            'keterangan' => ['nullable', 'string', 'max:500'],
            'alasan' => ['required', 'string', 'max:500'],
        ], [], ['status' => 'status', 'jam_masuk' => 'jam masuk', 'jam_pulang' => 'jam pulang', 'keterangan' => 'keterangan', 'alasan' => 'alasan']);

        $validator->after(function ($validator) use ($data, $rekap): void {
            if (! $validator->errors()->has('status') && ($pesan = self::statusBukanUntuk(StatusPresensi::from((string) $data['status']), $rekap->kelompok)) !== null) {
                $validator->errors()->add('status', $pesan);
            }

            foreach (['jam_masuk' => 'Jam masuk', 'jam_pulang' => 'Jam pulang'] as $field => $nama) {
                if (filled($data[$field] ?? null) && ! self::jamSah((string) $data[$field])) {
                    $validator->errors()->add($field, "{$nama} harus berformat JJ:MM, misalnya 07:15.");
                }
            }
        });

        $validator->validate();

        return DB::transaction(function () use ($petugas, $rekap, $data, $statusDiharapkan, $olehPermohonan): PresensiHarian {
            $terkunci = PresensiHarian::query()->lockForUpdate()->findOrFail($rekap->getKey());

            if (! $olehPermohonan) {
                $this->pastikanBukanDariPermohonanAktif($terkunci);
            }

            if ($statusDiharapkan !== null && $terkunci->status !== $statusDiharapkan) {
                throw ValidationException::withMessages(['status' => self::PESAN_SUDAH_DIUBAH]);
            }

            $jamMasuk = array_key_exists('jam_masuk', $data) ? self::jamKoreksi($data['jam_masuk'], $terkunci->jam_masuk) : $terkunci->jam_masuk;
            $jamPulang = array_key_exists('jam_pulang', $data) ? self::jamKoreksi($data['jam_pulang'], $terkunci->jam_pulang) : $terkunci->jam_pulang;

            if ($jamMasuk === null && $data['status'] === StatusPresensi::Hadir->value) {
                throw ValidationException::withMessages(['jam_masuk' => 'Jam masuk wajib diisi kalau hadir.']);
            }

            if ($jamMasuk !== null && $jamMasuk !== $terkunci->jam_masuk && ($pesan = $this->jamMasukSesudahSekarang($terkunci->tanggal->toDateString(), $jamMasuk)) !== null) {
                throw ValidationException::withMessages(['jam_masuk' => $pesan]);
            }

            if ($jamMasuk !== null && $jamPulang !== null && $jamPulang < $jamMasuk) {
                throw ValidationException::withMessages(['jam_pulang' => 'Jam pulang tidak boleh sebelum jam masuk.']);
            }

            $jamPresensi = $jamMasuk === $terkunci->jam_masuk ? null : $this->jadwalPresensi->untuk($terkunci->kelompok, $terkunci->tanggal->toDateString())->jam;
            $baru = [
                'status' => StatusPresensi::from((string) $data['status'])->value,
                'jam_masuk' => $jamMasuk,
                'jam_pulang' => $jamPulang,
                'menit_terlambat' => match (true) {
                    $jamMasuk === $terkunci->jam_masuk => $terkunci->menit_terlambat,
                    $jamMasuk === null || $jamPresensi === null => null,
                    default => self::menitTerlambat($jamMasuk, $jamPresensi->batasMasuk),
                },
                'keterangan' => array_key_exists('keterangan', $data) ? $data['keterangan'] : $terkunci->keterangan,
            ];
            $lama = [
                'status' => $terkunci->status->value,
                'jam_masuk' => $terkunci->jam_masuk,
                'jam_pulang' => $terkunci->jam_pulang,
                'menit_terlambat' => $terkunci->menit_terlambat,
                'keterangan' => $terkunci->keterangan,
            ];
            $berubah = array_filter($baru, fn (string|int|null $nilai, string $kunci): bool => $nilai !== $lama[$kunci], ARRAY_FILTER_USE_BOTH);

            if ($berubah === []) {
                throw ValidationException::withMessages(['status' => 'Tidak ada yang berubah.']);
            }

            $terkunci->update([...$baru, 'sumber' => SumberPresensi::Koreksi, 'diubah_oleh' => $petugas->getKey()]);

            activity('presensi')
                ->causedBy($petugas)
                ->performedOn($terkunci)
                ->event(AksiPresensi::PresensiDikoreksi->value)
                ->withChanges(['attributes' => $berubah, 'old' => array_intersect_key($lama, $berubah)])
                ->withProperties(['alasan' => $data['alasan'], 'label' => $this->labelRekap($terkunci)])
                ->log(AksiPresensi::PresensiDikoreksi->label());

            if ($terkunci->siswa_id !== null && (array_key_exists('status', $berubah) || array_key_exists('jam_masuk', $berubah))) {
                $this->penutupanJurnal->sesuaikanDenganGerbang($petugas, $terkunci->tanggal->toDateString(), (int) $terkunci->siswa_id);
            } elseif ($terkunci->ptk_id !== null && (array_key_exists('status', $berubah) || array_key_exists('keterangan', $berubah))) {
                $this->sinkronAlasan->sinkronPtk($petugas, (int) $terkunci->ptk_id, $terkunci->tanggal->toDateString(), $terkunci->status, $terkunci->keterangan ?? null);
            }

            PresensiTercatat::dispatch((int) $terkunci->getKey(), JenisKejadianPresensi::Koreksi);

            return $rekap->refresh();
        }, self::ATTEMPTS);
    }

    /**
     * Menolak koreksi catatan buatan permohonan izin atau sakit yang masih
     * aktif, selama semester tanggalnya belum berakhir. Dibaca tanpa kunci
     * sesudah catatan dikunci, sehingga pembatalan yang sedang berjalan (yang
     * memegang kunci catatan itu) sudah selesai lebih dulu.
     *
     * @throws ValidationException
     */
    private function pastikanBukanDariPermohonanAktif(PresensiHarian $rekap): void
    {
        $hari = PermohonanPresensiHari::query()
            ->with('permohonan')
            ->where('presensi_harian_id', $rekap->getKey())
            ->where('status', StatusPermohonanHari::Diterapkan->value)
            ->first();

        if ($hari === null) {
            return;
        }

        $semester = $this->periodeAkademik->semesterPada($rekap->tanggal->toDateString());

        if ($semester !== null && $semester->tanggal_selesai->toDateString() < $this->waktuSekolah->hariIni()) {
            return;
        }

        throw ValidationException::withMessages([
            'status' => "Catatan ini berasal dari {$hari->permohonan->penanda()}. Batalkan permohonannya lebih dulu; bila Anda tidak berwenang, hubungi operator.",
        ]);
    }

    /**
     * Catatan gerbang seorang siswa pada $tanggal. Dengan $kunci dipakai di
     * dalam transaksi pemanggil (FOR UPDATE).
     */
    public function catatanSiswa(int $siswaId, string $tanggal, bool $kunci = false): ?PresensiHarian
    {
        return PresensiHarian::query()
            ->where('siswa_id', $siswaId)
            ->where('tanggal', $tanggal)
            ->when($kunci, fn (Builder $query): Builder => $query->lockForUpdate())
            ->first();
    }

    /**
     * Jam ("JJ:MM:DD") scan gerbang pertama yang ditolak terhadap catatan ini
     * sejak $sejak, atau null. Satu-satunya penolakan yang menunjuk sebuah
     * catatan adalah karena status catatan itu bukan hadir, jadi dengan $sejak
     * saat izin diterapkan, yang terbaca adalah tap yang ditolak karena izin.
     */
    public function jamTapDitolakPertama(PresensiHarian $rekap, CarbonInterface $sejak): ?string
    {
        return ScanPresensi::query()
            ->where('presensi_harian_id', $rekap->getKey())
            ->where('jenis', JenisPresensi::Gerbang->value)
            ->where('hasil', HasilScan::Ditolak->value)
            ->where('dipindai_pada', '>=', $sejak->format('Y-m-d H:i:s'))
            ->orderBy('dipindai_pada')
            ->orderBy('id')
            ->first(['dipindai_pada'])
            ?->dipindai_pada
            ->format('H:i:s');
    }

    /**
     * Apakah ada scan yang menunjuk catatan ini; catatan begitu tidak bisa
     * dihapus.
     */
    public function adaScan(PresensiHarian $rekap): bool
    {
        return ScanPresensi::query()->where('presensi_harian_id', $rekap->getKey())->exists();
    }

    /**
     * Apakah presensi gerbang siswa pada $tanggal sudah ditutup sebagai hari
     * sekolah. Dengan $kunci dipakai di dalam transaksi pemanggil: penutupan
     * tanggal itu yang sedang atau akan berjalan menunggu sampai commit.
     */
    public function gerbangSudahDitutup(string $tanggal, bool $kunci = false): bool
    {
        return PenutupanPresensi::query()
            ->where('kelompok', KelompokPresensi::Siswa->value)
            ->where('tanggal', $tanggal)
            ->when($kunci, fn (Builder $query): Builder => $query->lockForUpdate())
            ->get(['hari_sekolah'])
            ->contains('hari_sekolah', true);
    }

    /**
     * Apakah $tanggal menuntut kehadiran siswa itu: hari sekolah
     * (JadwalPresensi), siswa sudah masuk sekolah (tanggal_masuk kosong atau
     * tidak sesudah $tanggal, sama dengan penutupan), dan tidak sedang
     * diskors.
     */
    public function wajibHadir(int $siswaId, string $tanggal): bool
    {
        return $this->jadwalPresensi->untuk(KelompokPresensi::Siswa, $tanggal)->hariSekolah()
            && ! Siswa::query()->whereKey($siswaId)->where('tanggal_masuk', '>', $tanggal)->exists()
            && ! $this->skorsingPresensi->diskorsPada($siswaId, $tanggal);
    }

    /**
     * Menghapus catatan izin atau sakit seorang siswa karena permohonannya
     * dibatalkan, selama statusnya masih $diharapkan. Ditolak bila ada scan
     * yang menunjuknya, atau gerbang hari itu sudah ditutup sementara tanggal
     * itu masih menuntut kehadiran (pakai kembalikanDariIzin). Dicatat di log
     * atas nama $petugas (catatan_izin_ditarik) dengan $alasan, yang tidak
     * boleh memuat alasan izin, dan diumumkan dengan PresensiDihapus.
     *
     * @throws ValidationException
     */
    public function tarikCatatan(User $petugas, PresensiHarian $rekap, StatusPresensi $diharapkan, string $alasan): void
    {
        DB::transaction(function () use ($petugas, $rekap, $diharapkan, $alasan): void {
            $tanggal = $rekap->tanggal->toDateString();
            $ditutup = $this->gerbangSudahDitutup($tanggal, kunci: true);
            $terkunci = $this->catatanSiswaDiharapkan($rekap, $diharapkan);
            $siswaId = (int) $terkunci->siswa_id;

            if ($this->adaScan($terkunci)) {
                throw ValidationException::withMessages(['status' => 'Catatan ini sudah ditunjuk scan kartu, jadi tidak bisa ditarik.']);
            }

            if ($ditutup && $this->wajibHadir($siswaId, $tanggal)) {
                throw ValidationException::withMessages(['status' => 'Presensi gerbang hari itu sudah ditutup, jadi catatan tidak bisa ditarik.']);
            }

            $label = $this->labelRekap($terkunci);
            $terkunci->delete();

            activity('presensi')
                ->causedBy($petugas)
                ->performedOn($terkunci)
                ->event(AksiPresensi::CatatanIzinDitarik->value)
                ->withChanges(['old' => ['status' => $diharapkan->value, 'keterangan' => $terkunci->keterangan]])
                ->withProperties(['alasan' => $alasan, 'label' => $label])
                ->log(AksiPresensi::CatatanIzinDitarik->label());

            PresensiDihapus::dispatch($tanggal, [$siswaId]);
        }, self::ATTEMPTS);
    }

    /**
     * Mengembalikan catatan izin atau sakit seorang siswa karena
     * permohonannya dibatalkan, selama statusnya masih $diharapkan. Tanpa
     * $jamTapPulang catatan menjadi alpa otomatis, seperti buatan penutupan.
     * Dengan $jamTapPulang (tap yang tadi ditolak, pada jam pulang) menjadi
     * hadir tanpa jam masuk, seperti scan pulang tanpa scan masuk. Dicatat di
     * log (presensi_dikembalikan), kehadiran kelas dari penutupan ikut
     * dihitung ulang, dan diumumkan dengan PresensiTercatat (koreksi).
     *
     * @throws ValidationException
     */
    public function kembalikanDariIzin(User $petugas, PresensiHarian $rekap, StatusPresensi $diharapkan, ?string $jamTapPulang, string $alasan): PresensiHarian
    {
        return DB::transaction(function () use ($petugas, $rekap, $diharapkan, $jamTapPulang, $alasan): PresensiHarian {
            $terkunci = $this->catatanSiswaDiharapkan($rekap, $diharapkan);
            $lama = [
                'status' => $diharapkan->value,
                'jam_pulang' => $terkunci->jam_pulang,
                'keterangan' => $terkunci->keterangan,
            ];
            $baru = $jamTapPulang === null
                ? ['status' => StatusPresensi::Alpa->value, 'jam_pulang' => null, 'keterangan' => null]
                : ['status' => StatusPresensi::Hadir->value, 'jam_pulang' => $jamTapPulang, 'keterangan' => self::KETERANGAN_TANPA_MASUK];

            $terkunci->update([
                ...$baru,
                'jam_masuk' => null,
                'menit_terlambat' => null,
                'sumber' => $jamTapPulang === null ? SumberPresensi::Otomatis : SumberPresensi::Koreksi,
                'diubah_oleh' => $petugas->getKey(),
            ]);

            activity('presensi')
                ->causedBy($petugas)
                ->performedOn($terkunci)
                ->event(AksiPresensi::PresensiDikembalikan->value)
                ->withChanges(['attributes' => $baru, 'old' => $lama])
                ->withProperties(['alasan' => $alasan, 'label' => $this->labelRekap($terkunci)])
                ->log(AksiPresensi::PresensiDikembalikan->label());

            $this->penutupanJurnal->sesuaikanDenganGerbang($petugas, $terkunci->tanggal->toDateString(), (int) $terkunci->siswa_id);
            PresensiTercatat::dispatch((int) $terkunci->getKey(), JenisKejadianPresensi::Koreksi);

            return $rekap->refresh();
        }, self::ATTEMPTS);
    }

    /**
     * Catatan siswa itu, dikunci, selama statusnya masih $diharapkan. Harus
     * dipanggil di dalam transaksi.
     *
     * @throws ValidationException
     */
    private function catatanSiswaDiharapkan(PresensiHarian $rekap, StatusPresensi $diharapkan): PresensiHarian
    {
        $terkunci = PresensiHarian::query()->whereNotNull('siswa_id')->lockForUpdate()->find($rekap->getKey());

        if ($terkunci === null || $terkunci->status !== $diharapkan) {
            throw ValidationException::withMessages(['status' => self::PESAN_SUDAH_DIUBAH]);
        }

        return $terkunci;
    }

    /**
     * Menit penuh sesudah batas masuk: untuk batas 07:15, jam 07:15:59 masih
     * tepat waktu dan 07:16:00 terlambat 1 menit.
     */
    public static function menitTerlambat(string $jamMasuk, string $batasMasuk): int
    {
        return max(0, intdiv(self::detik($jamMasuk) - self::detik($batasMasuk), 60));
    }

    /**
     * "Presensi Budi Santoso (NIS 2026000123) 2026-12-01".
     */
    public function labelRekap(PresensiHarian $rekap): string
    {
        $rekap->loadMissing(['siswa.user', 'ptk.user']);

        return "Presensi {$rekap->labelOrang()} {$rekap->tanggal->toDateString()}";
    }

    /**
     * The person of a manual entry, with their rombel today and why they
     * cannot have one (null when they can). Plain reads: no lock.
     *
     * @return array{model: Siswa|Ptk|null, nama: string, rombel_id: int|null, pesan: string|null}
     */
    private function orangManual(KelompokPresensi $kelompok, int $id): array
    {
        if ($kelompok === KelompokPresensi::Siswa) {
            $siswa = Siswa::query()->with('user')->find($id);

            if ($siswa === null) {
                return ['model' => null, 'nama' => '', 'rombel_id' => null, 'pesan' => 'Siswa tidak ditemukan.'];
            }

            return ['model' => $siswa, 'nama' => $siswa->user->name, 'rombel_id' => null, 'pesan' => null];
        }

        $ptk = Ptk::query()->with('user')->find($id);

        if ($ptk === null) {
            return ['model' => null, 'nama' => '', 'rombel_id' => null, 'pesan' => 'Guru/staf tidak ditemukan.'];
        }

        return ['model' => $ptk, 'nama' => $ptk->nama_lengkap, 'rombel_id' => null, 'pesan' => $ptk->status === StatusPtk::Aktif ? null : "{$ptk->nama_lengkap} tidak aktif ({$ptk->status->label()})."];
    }

    /**
     * Siswa yang tidak aktif lagi (Lulus, Mutasi keluar, Keluar) boleh
     * dicatat untuk tanggal sebelum hari ini selama tanggal itu tidak
     * sesudah tanggal_keluar-nya. Hari ini ditolak sebagai tidak aktif;
     * tanggal lampau tanpa tanggal_keluar (data lama) ditolak dengan
     * permintaan melengkapi tanggal keluar; tanggal sesudah tanggal_keluar
     * ditolak dengan menyebut tanggal itu.
     */
    private function siswaTidakAktifPadaTanggal(Siswa $siswa, string $nama, string $tanggal, MessageBag $galat): void
    {
        if ($siswa->status === StatusSiswa::Aktif) {
            return;
        }

        $tanggalKeluar = $siswa->tanggal_keluar?->toDateString();

        if ($tanggal === $this->waktuSekolah->hariIni()) {
            $galat->add('orang_id', "{$nama} tidak aktif ({$siswa->status->label()}).");
        } elseif ($tanggalKeluar === null) {
            $galat->add('orang_id', "{$nama} berstatus {$siswa->status->label()} tanpa tanggal keluar; isi tanggal keluar di data siswa dulu.");
        } elseif ($tanggal > $tanggalKeluar) {
            $galat->add('tanggal', "{$nama} berstatus {$siswa->status->label()} sejak {$tanggalKeluar}; presensi sesudah tanggal itu tidak bisa dicatat.");
        }
    }

    /**
     * Mengisi rombel_id siswa untuk presensi manual dari tahun ajaran yang
     * memuat tanggal catatan (PeriodeAkademik::tahunAjaranPada), bukan
     * selalu tahun ajaran aktif. Menambah galat kalau tanggal itu tidak
     * masuk tahun ajaran mana pun, atau siswa tidak punya rombel di tahun
     * ajaran itu.
     *
     * @param  array{model: Siswa|Ptk|null, nama: string, rombel_id: int|null, pesan: string|null}  $orang
     */
    private function rombelPadaTanggal(array &$orang, string $tanggal, MessageBag $galat): void
    {
        $tahunAjaran = $this->periodeAkademik->tahunAjaranPada($tanggal);

        if ($tahunAjaran === null) {
            $galat->add('tanggal', "Tanggal {$tanggal} tidak termasuk tahun ajaran mana pun.");

            return;
        }

        /** @var Siswa $siswa */
        $siswa = $orang['model'];
        $rombel = $this->rombelSiswa->rombelDi($siswa, (int) $tahunAjaran->getKey());

        if ($rombel === null) {
            $galat->add('orang_id', $orang['nama'].' belum punya rombel di tahun ajaran '.($tahunAjaran->status_aktif ? 'aktif' : $tahunAjaran->nama).'.');

            return;
        }

        $orang['rombel_id'] = (int) $rombel->getKey();
    }

    /**
     * Alasan tanggal itu tidak bisa diberi presensi manual (sesudah hari
     * ini, presensi belum dimulai, sebelum tanggal mulai berlaku, libur, atau
     * bukan hari sekolah), atau null kalau bisa. Jam presensi tanggal itu
     * dari JadwalPresensi::untuk diisikan ke $jamPresensi.
     */
    private function masalahTanggal(KelompokPresensi $kelompok, string $tanggal, ?JamPresensi &$jamPresensi): ?string
    {
        $mulaiBerlaku = app(PengaturanPresensi::class)->mulai_berlaku;

        if ($tanggal > $this->waktuSekolah->hariIni()) {
            return 'Tanggal tidak boleh sesudah hari ini.';
        }

        if ($mulaiBerlaku === null) {
            return 'Presensi belum dimulai. Tetapkan tanggal mulai berlaku di Pengaturan Presensi.';
        }

        if ($tanggal < $mulaiBerlaku) {
            return "Presensi baru berlaku mulai {$mulaiBerlaku}.";
        }

        $jadwal = $this->jadwalPresensi->untuk($kelompok, $tanggal);
        $jamPresensi = $jadwal->jam;

        return match (true) {
            $jadwal->libur !== null => "Tanggal itu libur: {$jadwal->libur->nama}.",
            $jadwal->jam === null => 'Tanggal itu bukan hari sekolah.',
            default => null,
        };
    }

    private static function jamSah(string $jam): bool
    {
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/', trim($jam)) === 1;
    }

    /**
     * Pesan kalau jam masuk untuk tanggal hari ini lebih lambat dari jam
     * sekolah saat dicatat (menit yang sama masih boleh), atau null.
     */
    private function jamMasukSesudahSekarang(string $tanggal, string $jamMasuk): ?string
    {
        $sekarang = $this->waktuSekolah->sekarang();

        if ($tanggal !== $sekarang->toDateString() || substr(self::jamNormal($jamMasuk), 0, 5) <= $sekarang->format('H:i')) {
            return null;
        }

        return 'Jam masuk hari ini paling lambat '.$sekarang->format('H:i').', jam saat dicatat.';
    }

    /**
     * Jam dari form koreksi (JJ:MM), atau null kalau dikosongkan. Form
     * menampilkan jam tersimpan tanpa detik, jadi jam yang dikirim kembali
     * dengan menit yang sama mempertahankan jam tersimpan beserta detiknya.
     */
    private static function jamKoreksi(mixed $isian, ?string $tersimpan): ?string
    {
        if (blank($isian)) {
            return null;
        }

        $jam = self::jamNormal((string) $isian);

        return $tersimpan !== null && substr($tersimpan, 0, 5) === substr($jam, 0, 5) ? $tersimpan : $jam;
    }

    /**
     * "07:15" or "07:15:30" → "07:15:00".
     */
    private static function jamNormal(string $jam): string
    {
        return substr(trim($jam), 0, 5).':00';
    }

    /**
     * @param  list<StatusPresensi>  $status
     * @return array<string, string>
     */
    private static function pilihanStatus(array $status, KelompokPresensi $kelompok): array
    {
        $pilihan = [];

        foreach ($status as $satu) {
            if ($satu->bolehUntuk($kelompok)) {
                $pilihan[$satu->value] = $satu->label();
            }
        }

        return $pilihan;
    }

    private static function statusBukanUntuk(StatusPresensi $status, KelompokPresensi $kelompok): ?string
    {
        if ($status->bolehUntuk($kelompok)) {
            return null;
        }

        $untuk = $kelompok === KelompokPresensi::Siswa ? KelompokPresensi::Ptk : KelompokPresensi::Siswa;

        return "{$status->label()} hanya untuk ".mb_strtolower($untuk->label()).'.';
    }

    private static function rapikan(string $teks): ?string
    {
        $teks = trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $teks));

        return $teks === '' ? null : $teks;
    }

    /**
     * Must run inside a transaction: the person's record of the day is
     * locked first.
     *
     * @param  array<string, mixed>  $scan
     * @param  array{nama: string, keterangan: string, user_id: int|null, tidak_aktif: string|null}  $orang
     */
    private function catat(array $scan, KartuPresensi $kartu, string $tanggal, string $jam, JamPresensi $jamPresensi, ?int $rombelId, User $perangkat, array $orang): HasilPindai
    {
        $kolom = $kartu->siswa_id !== null ? 'siswa_id' : 'ptk_id';
        $rekap = PresensiHarian::query()
            ->where($kolom, $kartu->siswa_id ?? $kartu->ptk_id)
            ->where('tanggal', $tanggal)
            ->lockForUpdate()
            ->first();

        if ($rekap !== null && $rekap->status !== StatusPresensi::Hadir) {
            return $this->simpanScan($scan, HasilScan::Ditolak, "Sudah tercatat {$rekap->status->label()} hari ini. Hubungi petugas presensi.", $jam, $orang, $rekap);
        }

        $fasePulang = substr($jam, 0, 5) >= substr($jamPresensi->mulaiPulang, 0, 5);

        if (! $fasePulang) {
            if ($rekap !== null) {
                $status = $rekap->jam_masuk === null ? 'Sudah tercatat hadir hari ini.' : 'Sudah tercatat masuk pukul '.self::tampilJam($rekap->jam_masuk).'.';

                return $this->simpanScan($scan, HasilScan::Ganda, $status, $jam, $orang, $rekap, $status);
            }

            $menitTerlambat = self::menitTerlambat($jam, $jamPresensi->batasMasuk);
            $rekap = PresensiHarian::query()->create([
                ...$this->rekapBaru($kartu, $tanggal, $rombelId, $perangkat),
                'jam_masuk' => $jam,
                'menit_terlambat' => $menitTerlambat,
            ]);
            $status = $menitTerlambat === 0 ? 'Tepat waktu' : "Terlambat {$menitTerlambat} menit";

            return $this->umumkan($this->simpanScan($scan, HasilScan::Masuk, "{$orang['nama']} tercatat masuk pukul ".self::tampilJam($jam).'.', $jam, $orang, $rekap, $status), $rekap, JenisKejadianPresensi::Masuk);
        }

        if ($rekap !== null && $rekap->jam_pulang !== null) {
            $status = 'Sudah tercatat pulang pukul '.self::tampilJam($rekap->jam_pulang).'.';

            return $this->simpanScan($scan, HasilScan::Ganda, $status, $jam, $orang, $rekap, $status);
        }

        if ($rekap === null) {
            $rekap = PresensiHarian::query()->create([
                ...$this->rekapBaru($kartu, $tanggal, $rombelId, $perangkat),
                'jam_pulang' => $jam,
                'keterangan' => self::KETERANGAN_TANPA_MASUK,
            ]);
        } else {
            $rekap->update(['jam_pulang' => $jam]);
        }

        return $this->umumkan(
            $this->simpanScan($scan, HasilScan::Pulang, "{$orang['nama']} tercatat pulang pukul ".self::tampilJam($jam).'.', $jam, $orang, $rekap, 'Pulang '.self::tampilJam($jam)),
            $rekap,
            JenisKejadianPresensi::Pulang,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function rekapBaru(KartuPresensi $kartu, string $tanggal, ?int $rombelId, User $perangkat): array
    {
        return [
            'kelompok' => $kartu->kelompok(),
            'siswa_id' => $kartu->siswa_id,
            'ptk_id' => $kartu->ptk_id,
            'tanggal' => $tanggal,
            'status' => StatusPresensi::Hadir,
            'sumber' => SumberPresensi::Scan,
            'rombel_id' => $rombelId,
            'dicatat_oleh' => $perangkat->getKey(),
        ];
    }

    private function umumkan(HasilPindai $hasil, PresensiHarian $rekap, JenisKejadianPresensi $jenis): HasilPindai
    {
        PresensiTercatat::dispatch((int) $rekap->getKey(), $jenis);

        return $hasil;
    }

    /**
     * @param  array<string, mixed>  $scan
     * @param  array{nama: string, keterangan: string, user_id: int|null, tidak_aktif: string|null}|null  $orang
     */
    private function tolak(array $scan, string $pesan, string $jam, ?array $orang = null): HasilPindai
    {
        return $this->simpanScan($scan, HasilScan::Ditolak, $pesan, $jam, $orang);
    }

    /**
     * @param  array<string, mixed>  $scan
     * @param  array{nama: string, keterangan: string, user_id: int|null, tidak_aktif: string|null}|null  $orang
     */
    private function simpanScan(array $scan, HasilScan $hasil, string $pesan, string $jam, ?array $orang, ?PresensiHarian $rekap = null, ?string $status = null): HasilPindai
    {
        ScanPresensi::query()->create([...$scan, 'hasil' => $hasil, 'pesan' => $pesan, 'presensi_harian_id' => $rekap?->getKey()]);

        return new HasilPindai(
            diterima: $hasil !== HasilScan::Ditolak,
            hasil: $hasil,
            pesan: $pesan,
            status: $status ?? $pesan,
            jam: self::tampilJam($jam),
            nama: $orang['nama'] ?? null,
            keterangan: $orang['keterangan'] ?? null,
            userId: $orang['user_id'] ?? null,
        );
    }

    /**
     * The holder as the kiosk names them, and why they are not active
     * (null when they are).
     *
     * @return array{nama: string, keterangan: string, user_id: int|null, tidak_aktif: string|null}
     */
    private function orang(KartuPresensi $kartu): array
    {
        if ($kartu->siswa !== null) {
            return [
                'nama' => $kartu->siswa->user->name,
                'keterangan' => 'Siswa',
                'user_id' => (int) $kartu->siswa->user_id,
                'tidak_aktif' => $kartu->siswa->status === StatusSiswa::Aktif ? null : $kartu->siswa->status->label(),
            ];
        }

        $ptk = $kartu->ptk;

        return [
            'nama' => (string) $ptk?->nama_lengkap,
            'keterangan' => $kartu->kelompok() === KelompokPresensi::Ptk ? 'Guru/Staf' : '',
            'user_id' => $ptk === null ? null : (int) $ptk->user_id,
            'tidak_aktif' => $ptk === null || $ptk->status === StatusPtk::Aktif ? null : $ptk->status->label(),
        ];
    }

    /**
     * "07:15:00" → "07.15".
     */
    public static function tampilJam(string $jam): string
    {
        return str_replace(':', '.', substr($jam, 0, 5));
    }

    private static function detik(string $jam): int
    {
        [$j, $m, $d] = array_map('intval', explode(':', $jam.':00:00'));

        return $j * 3600 + $m * 60 + $d;
    }
}
