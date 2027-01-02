<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Semester;
use App\Domains\Attendance\Enums\AksiPresensi;
use App\Domains\Attendance\Enums\AlasanTidakTerlaksana;
use App\Domains\Attendance\Enums\AsalStatusKehadiran;
use App\Domains\Attendance\Enums\JenisPertemuan;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\PenandaKehadiran;
use App\Domains\Attendance\Enums\StatusKehadiranKelas;
use App\Domains\Attendance\Enums\StatusPermohonanHari;
use App\Domains\Attendance\Enums\StatusPertemuan;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Events\KehadiranKelasBerubah;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PenutupanJurnal;
use App\Domains\Attendance\Models\PermohonanPresensiHari;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KesehatanServer;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Penutupan jurnal mengajar (simas:tutup-jurnal, setiap 15 menit).
 * Satu-satunya pemberi status jam tidak terisi, serta alpa dan bolos
 * presensi kelas (bersama JurnalMengajarService, yang memakai
 * tetapkanAlpaBolos untuk jurnal tanggal yang sudah ditutup).
 *
 * Tanggal yang ditutup: sejak PengaturanPresensi::jurnal_mulai_berlaku
 * (selama kosong, tidak ada yang ditutup) sampai kemarin menurut
 * WaktuSekolah, yang belum punya baris penutupan_jurnal. Tanggal yang
 * terlewat saat cron mati ikut ditutup, mulai dari yang terlama.
 *
 * Menutup satu tanggal, dalam satu transaksi:
 * - baris penutupan_jurnal disisipkan lebih dulu; tanggal yang unik membuat
 *   proses kedua, juga pada saat yang sama, melewati tanggal itu;
 * - setiap blok terjadwal tanggal itu (PertemuanGuru::blokTerjadwal; hari
 *   libur tidak punya blok) yang belum punya jurnal mendapat jurnal
 *   berstatus tidak terisi tanpa alasan, materi, dan pengisi. ptk_id-nya
 *   guru pengganti kalau ditunjuk (dengan penggantian_guru_id), selain itu
 *   guru pertama blok itu menurut nama beserta penugasannya. Blok yang
 *   sudah berjurnal, termasuk jam asli yang ditukar, tidak disentuh. Blok
 *   tanpa guru dilewati. ptk_id jam tidak terisi hanya satu guru, jadi
 *   tidak boleh dipakai untuk menghitung: setiap rekap atau hitungan "jam
 *   tidak terisi per guru" WAJIB membaca semua guru blok itu dari jadwal
 *   (PertemuanGuru::blokTerjadwalAntara), seperti
 *   RekapPresensiKelas::jamTidakTerisiPerGuru, sehingga team teaching
 *   terhitung bagi setiap gurunya; blok yang punya guru pengganti dihitung
 *   untuk penggantinya;
 * - kecuali, pada tanggal yang punya pengecualian waktu untuk kelompok
 *   siswa (JadwalPresensi), blok tanpa jurnal yang mulai pada atau sesudah
 *   mulai pulang pengecualian itu: jurnalnya tidak terlaksana dengan
 *   alasan pulang lebih awal, tanpa kehadiran, sehingga tanpa alpa dan
 *   bolos, dan tidak dihitung tidak terisi. Mulai pulang jadwal mingguan
 *   tidak memakai aturan ini; ketidakcocokannya dengan blok terakhir
 *   diperingatkan lewat KecocokanHariSekolah;
 * - kehadiran "tidak hadir" semua jurnal tanggal itu ditetapkan menjadi
 *   sakit, izin, dispensasi, bolos, atau alpa menurut gerbang
 *   (tetapkanAlpaBolos);
 * - jumlah alpa dan bolosnya disimpan di baris penutupan.
 *
 * Sesudah tanggal itu ditutup, gerbang siswa yang diubah (status atau jam
 * masuk: surat datang kemudian, lupa scan, atau salah catat) menghitung
 * ulang kehadiran kelas yang ditetapkan sistem dengan aturan yang sama
 * (sesuaikanDenganGerbang, dipanggil PresensiGerbangService).
 *
 * Pengecualiannya pembatalan izin atau sakit (PermohonanPresensiService):
 * baris yang masih sama dengan gerbang, dan baris yang ditandai tidak hadir
 * oleh guru, ditandai lebih dulu (tandaiPembatalanIzin), lalu mengikuti
 * gerbang tanpa pernah menjadi bolos (betulkanPembatalanIzin), pada hari itu
 * juga atau belum ditutup sekalipun. Yang gerbangnya masih kosong dibetulkan
 * saat siswanya tercatat di gerbang atau saat tanggal itu ditutup di sini.
 *
 * Jadwal dan presensi gerbang dibaca tanpa kunci; baris kehadiran_kelas
 * yang diubah dikunci. Daftar jurnal tanggal itu dibaca dengan kunci
 * bersama, supaya jurnal yang disimpan guru di sesi lain sesudah snapshot
 * transaksi ini terbentuk tetap ikut ditetapkan. Di MariaDB dengan
 * innodb_snapshot_isolation menyala, pembacaan itu ditolak (galat 1020)
 * dan transaksinya diulang dari awal (ATTEMPTS). Modul ini tidak mengambil
 * kunci identitas dan tidak menulis presensi_harian.
 */
class PenutupanJurnalService
{
    private const int ATTEMPTS = 3;

    public function __construct(
        private WaktuSekolah $waktuSekolah,
        private PertemuanGuru $pertemuanGuru,
        private PresensiGerbang $presensiGerbang,
        private KesehatanServer $kesehatanServer,
        private JadwalPresensi $jadwalPresensi,
        private SinkronAlasanJurnalService $sinkronAlasan,
        private SkorsingPresensi $skorsingPresensi,
    ) {}

    /**
     * Menutup setiap tanggal yang sudah waktunya; mengembalikan yang
     * ditutup, urut dari yang terlama. Galat di satu tanggal dicatat di log
     * aplikasi dan untuk Kesehatan Server (KesehatanServer::catatPenutupanGagal,
     * jenis jurnal, di luar transaksi yang sudah di-rollback), dan
     * transaksinya dibatalkan; tanggal lain tetap diproses, dan
     * tanggal yang gagal dicoba lagi di jalan berikutnya. Kalau tidak ada
     * tanggal yang gagal, waktunya dicatat untuk Kesehatan Server
     * (KesehatanServer::catatPenutupanJurnal).
     *
     * @return list<array{tanggal: string, ada_pelajaran: bool, tidak_terisi: int, alpa: int, bolos: int}>
     */
    public function jalankan(): array
    {
        $mulaiBerlaku = app(PengaturanPresensi::class)->jurnal_mulai_berlaku;

        if ($mulaiBerlaku === null) {
            return [];
        }

        $hariIni = $this->waktuSekolah->hariIni();
        $sudah = PenutupanJurnal::query()
            ->where('tanggal', '>=', $mulaiBerlaku)
            ->get(['tanggal'])
            ->map(fn (PenutupanJurnal $baris): string => $baris->tanggal->toDateString())
            ->flip();
        $hasil = [];
        $adaGalat = false;

        for ($tanggal = CarbonImmutable::parse($mulaiBerlaku); $tanggal->toDateString() < $hariIni; $tanggal = $tanggal->addDay()) {
            $hari = $tanggal->toDateString();

            if ($sudah->has($hari)) {
                continue;
            }

            try {
                $tertutup = $this->tutup($hari);
            } catch (Throwable $galat) {
                Log::error("Penutupan jurnal tanggal {$hari} gagal.", ['exception' => $galat]);
                $this->kesehatanServer->catatPenutupanGagal('jurnal', $galat);
                $adaGalat = true;

                continue;
            }

            if ($tertutup !== null) {
                $hasil[] = $tertutup;
            }
        }

        if (! $adaGalat) {
            $this->kesehatanServer->catatPenutupanJurnal();
        }

        return $hasil;
    }

    /**
     * Apakah tanggal itu sudah ditutup.
     */
    public function sudahDitutup(string $tanggal): bool
    {
        return PenutupanJurnal::query()->where('tanggal', $tanggal)->exists();
    }

    /**
     * Kehadiran "tidak hadir" pada jurnal-jurnal ini ditetapkan menurut
     * status gerbang siswa itu (PresensiGerbang::statusSiswaPada):
     * - sakit, izin, atau dispensasi di gerbang menjadi status yang sama;
     * - bolos kalau siswa itu tercatat masuk gerbang (hadir atau bolos)
     *   sebelum blok jurnalnya berakhir, atau tercatat masuk tanpa jam masuk
     *   (catatan lama);
     * - selain itu, termasuk yang masuk tepat saat atau sesudah blok
     *   berakhir, menjadi alpa. Pada hari tanpa jadwal gerbang siswa
     *   (JadwalPresensi, misalnya Sabtu yang tetap belajar) tidak ada
     *   pemeriksaan bolos: tidak hadir menjadi alpa.
     * Semuanya berasal dari penutupan (asal_status penutupan). Kecuali siswa
     * yang diskors pada tanggal itu (SkorsingPresensi, dibaca dengan kunci
     * bersama): menjadi skorsing dengan asal skorsing, bukan alpa atau
     * bolos, dan tidak dihitung di jumlah alpa dan bolos. Baris yang
     * bertanda pembatalan izin tidak pernah menjadi bolos: statusnya dari
     * statusSesudahIzinDibatalkan (tanpa catatan gerbang menjadi alpa) dan
     * asalnya tetap. Baris yang diubah dikunci; jam selesai jurnalnya dibaca
     * dengan kunci bersama, supaya jurnal yang di-commit sesi lain sesudah
     * snapshot transaksi ini tetap terbaca. Dipanggil di dalam transaksi
     * pemanggil. Siswa yang barisnya diubah dipancarkan sekali lewat
     * KehadiranKelasBerubah (sesudah commit).
     *
     * @param  list<int>  $pertemuanId
     * @return array{alpa: int, bolos: int}
     */
    public function tetapkanAlpaBolos(string $tanggal, array $pertemuanId): array
    {
        $jumlah = ['alpa' => 0, 'bolos' => 0];

        if ($pertemuanId === []) {
            return $jumlah;
        }

        $baris = KehadiranKelas::query()
            ->whereIn('pertemuan_kelas_id', $pertemuanId)
            ->where('status', StatusKehadiranKelas::TidakHadir->value)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($baris->isEmpty()) {
            return $jumlah;
        }

        $selesai = PertemuanKelas::query()->whereKey($baris->pluck('pertemuan_kelas_id')->unique()->all())->sharedLock()->pluck('selesai', 'id');
        $siswaId = $baris->pluck('siswa_id')->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();
        $gerbang = $this->presensiGerbang->statusSiswaPada($tanggal, $siswaId);
        $diskors = $this->skorsingPresensi->siswaDiskorsPada($tanggal, $siswaId);
        $adaGerbang = $this->jadwalPresensi->untuk(KelompokPresensi::Siswa, $tanggal)->hariSekolah();

        foreach ($baris as $satu) {
            if (in_array((int) $satu->siswa_id, $diskors, true)) {
                $satu->update(['status' => StatusKehadiranKelas::Skorsing, 'asal_status' => AsalStatusKehadiran::Skorsing, 'penanda' => PenandaKehadiran::Skorsing]);

                continue;
            }

            $masuk = $gerbang[(int) $satu->siswa_id] ?? null;
            $jamSelesai = (string) $selesai[$satu->pertemuan_kelas_id];

            if ($satu->asal_status?->tidakPernahBolos()) {
                $status = self::statusSesudahPembatalan($masuk, true, $jamSelesai, $satu->asal_status) ?? StatusKehadiranKelas::Alpa;
                $satu->update(['status' => $status]);
            } else {
                $status = self::statusDariGerbang($masuk, $adaGerbang, $jamSelesai);
                $satu->update(['status' => $status, 'asal_status' => AsalStatusKehadiran::Penutupan]);
            }

            if ($status === StatusKehadiranKelas::Alpa || $status === StatusKehadiranKelas::Bolos) {
                $jumlah[$status === StatusKehadiranKelas::Bolos ? 'bolos' : 'alpa']++;
            }
        }

        $siswaId = $baris->pluck('siswa_id')->map(fn (mixed $id): int => (int) $id)->unique()->sort()->values()->all();
        KehadiranKelasBerubah::dispatch($tanggal, $siswaId);

        return $jumlah;
    }

    /**
     * Catatan gerbang seorang siswa pada $tanggal baru saja berubah (status
     * atau jam masuk, lewat presensi manual atau koreksi di
     * PresensiGerbangService, dipanggil di dalam transaksinya). Hanya kalau
     * tanggal itu sudah ditutup: kehadiran kelas siswa itu yang ditetapkan
     * sistem (asal_status penutupan, termasuk hasil penyesuaian ini, atau
     * kosong pada baris alpa lama, karena alpa selalu dari penutupan)
     * dihitung ulang dengan aturan penutupan (statusDariGerbang) memakai
     * catatan gerbang yang baru. Bolos tidak diubah menjadi sakit, izin,
     * atau dispensasi, karena siswa itu sempat masuk. Status yang dipilih
     * guru tidak disentuh, begitu pula baris berstatus skorsing dan semua
     * baris siswa yang diskors pada tanggal itu (tidak ada yang dihitung
     * ulang). Hanya selama semester jurnal itu belum berakhir
     * menurut WaktuSekolah. Setiap baris yang berubah dicatat di log
     * aktivitas atas nama $pelaku. Mengembalikan jumlah baris yang berubah;
     * kalau lebih dari nol, KehadiranKelasBerubah dipancarkan untuk siswa itu
     * (sesudah commit).
     *
     * Baris penutupan tanggal itu dibaca dengan kunci bersama: penutupan
     * yang sedang berjalan ditunggu sampai selesai, sehingga alpa yang baru
     * ditetapkannya juga ikut disesuaikan; sebaliknya penutupan yang mulai
     * sesudahnya menunggu transaksi pemanggil dan membaca status gerbang
     * yang baru.
     */
    public function sesuaikanDenganGerbang(User $pelaku, string $tanggal, int $siswaId): int
    {
        if (! PenutupanJurnal::query()->where('tanggal', $tanggal)->sharedLock()->exists()) {
            return 0;
        }

        if ($this->skorsingPresensi->diskorsPada($siswaId, $tanggal)) {
            return 0;
        }

        $baris = KehadiranKelas::query()
            ->with(['siswa.user', 'pertemuan.rombel', 'pertemuan.kelompokMapelPilihan', 'pertemuan.mataPelajaran'])
            ->where('siswa_id', $siswaId)
            ->where(fn ($kueri) => $kueri
                ->where('asal_status', AsalStatusKehadiran::Penutupan->value)
                ->orWhere(fn ($lama) => $lama->whereNull('asal_status')->where('status', StatusKehadiranKelas::Alpa->value)))
            ->whereIn('pertemuan_kelas_id', $this->pertemuanSemesterBerjalan($tanggal))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($baris->isEmpty()) {
            return 0;
        }

        $gerbang = $this->presensiGerbang->statusSiswaPada($tanggal, [$siswaId])[$siswaId] ?? null;
        $adaGerbang = $this->jadwalPresensi->untuk(KelompokPresensi::Siswa, $tanggal)->hariSekolah();
        $berubah = 0;

        foreach ($baris as $satu) {
            $lama = $satu->status;
            $baru = self::statusDariGerbang($gerbang, $adaGerbang, (string) $satu->pertemuan->selesai);

            if ($baru === $lama || ($lama === StatusKehadiranKelas::Bolos && in_array($baru, [StatusKehadiranKelas::Sakit, StatusKehadiranKelas::Izin, StatusKehadiranKelas::Dispensasi], true))) {
                continue;
            }

            $satu->update(['status' => $baru, 'asal_status' => AsalStatusKehadiran::Penutupan]);
            $berubah++;

            activity('presensi')
                ->causedBy($pelaku)
                ->performedOn($satu)
                ->event(AksiPresensi::KehadiranKelasDisesuaikan->value)
                ->withChanges(['attributes' => ['status' => $baru->value], 'old' => ['status' => $lama->value]])
                ->withProperties(['siswa' => $satu->siswa->user->name, 'tanggal' => $tanggal, 'pertemuan' => $satu->pertemuan->label().' · '.$satu->pertemuan->jam()])
                ->log(AksiPresensi::KehadiranKelasDisesuaikan->label());
        }

        if ($berubah > 0) {
            KehadiranKelasBerubah::dispatch($tanggal, [$siswaId]);
        }

        return $berubah;
    }

    /**
     * Dipanggil PermohonanPresensiService di dalam transaksinya SEBELUM
     * presensi gerbang hari itu diubah karena izin atau sakitnya dibatalkan
     * ($jenis: status gerbang tepat sebelum pembatalan). Menandai kehadiran
     * kelas siswa itu yang akan mengikuti gerbang:
     * - pembatalan izin, tidak hadir: guru sendiri menandai tidak hadir
     *   (status tidak hadir dari guru, atau hasil penutupannya: status $jenis
     *   dari penutupan yang penandanya terisi). Penanda kosong berarti hasil
     *   penulisan ulang skorsing atau data lama, bukan pilihan guru;
     * - pembatalan izin: statusnya $jenis, dan ditetapkan penutupan, atau
     *   disimpan guru dengan membiarkan penanda gerbang yang sama; juga tidak
     *   hadir hasil skorsing yang dibatalkan, karena bukan pilihan guru.
     * Status lain yang dipilih guru sendiri (penandanya bukan $jenis) tidak
     * ditandai. Status baris belum berubah di sini; baris yang ditandai tidak
     * lagi disentuh sesuaikanDenganGerbang, jadi tidak bisa menjadi bolos.
     * Hanya selama semester jurnal itu belum berakhir, dan tidak pada hari
     * skorsing. Penutupan jurnal tanggal itu yang sedang berjalan ditunggu
     * dulu (kunci bersama).
     */
    public function tandaiPembatalanIzin(string $tanggal, int $siswaId, StatusPresensi $jenis): void
    {
        PenutupanJurnal::query()->where('tanggal', $tanggal)->sharedLock()->exists();

        if ($this->skorsingPresensi->diskorsPada($siswaId, $tanggal)) {
            return;
        }

        $baris = fn (): Builder => KehadiranKelas::query()
            ->where('siswa_id', $siswaId)
            ->whereIn('pertemuan_kelas_id', $this->pertemuanSemesterBerjalan($tanggal));
        $dariGuru = fn (Builder $kueri): Builder => $kueri->whereNull('asal_status')->orWhere('asal_status', AsalStatusKehadiran::Guru->value);

        // Yang tidak hadir menurut guru lebih dulu, sebelum aturan umum mengenai baris dari penutupan.
        $baris()
            ->where(fn (Builder $kueri): Builder => $kueri
                ->where(fn (Builder $belumDitutup): Builder => $belumDitutup
                    ->where('status', StatusKehadiranKelas::TidakHadir->value)
                    ->where($dariGuru))
                ->orWhere(fn (Builder $sudahDitutup): Builder => $sudahDitutup
                    ->where('status', $jenis->value)
                    ->where('asal_status', AsalStatusKehadiran::Penutupan->value)
                    ->whereNotNull('penanda')))
            ->update(['asal_status' => AsalStatusKehadiran::PembatalanIzinTidakHadir->value]);

        $baris()
            ->where('status', $jenis->value)
            ->where(fn (Builder $kueri): Builder => $kueri
                ->whereIn('asal_status', [AsalStatusKehadiran::Penutupan->value, AsalStatusKehadiran::PembatalanIzin->value, AsalStatusKehadiran::PembatalanSkorsing->value])
                ->orWhere(fn (Builder $guru): Builder => $guru->where($dariGuru)->where('penanda', $jenis->value)))
            ->update(['asal_status' => AsalStatusKehadiran::PembatalanIzin->value]);

        $baris()
            ->where('status', StatusKehadiranKelas::TidakHadir->value)
            ->where('asal_status', AsalStatusKehadiran::PembatalanSkorsing->value)
            ->update(['asal_status' => AsalStatusKehadiran::PembatalanIzin->value]);
    }

    /**
     * Membetulkan kehadiran kelas yang bertanda pembatalan izin, dan yang
     * bertanda pembatalan skorsing selain yang sudah Hadir, pada $tanggal
     * (semua siswa, atau hanya $siswaId) menurut gerbang saat ini:
     * - alpa, sakit, izin, atau dispensasi di gerbang menjadi status itu;
     * - hadir di gerbang menjadi Hadir. Pada pembatalan izin, blok yang sudah
     *   berakhir saat siswa itu masuk (jam masuk pada atau sesudah jam
     *   selesai) menjadi Alpa; hadir tanpa jam masuk menjadi Hadir. Baris
     *   yang gurunya sendiri menandai tidak hadir selalu menjadi Alpa;
     * - belum ada catatan gerbang: dibiarkan. Saat $saatPenutupan pada hari
     *   sekolah menjadi Alpa.
     * Tidak pernah menghasilkan bolos. Baris siswa yang diskors dan baris di
     * semester yang sudah berakhir tidak disentuh. Setiap baris yang berubah
     * dicatat di log aktivitas atas nama $pelaku, tanpa alasan izin.
     * Mengembalikan jumlah baris yang berubah; siswanya dipancarkan lewat
     * KehadiranKelasBerubah (sesudah commit).
     */
    public function betulkanPembatalanIzin(string $tanggal, ?int $siswaId = null, ?User $pelaku = null, bool $saatPenutupan = false): int
    {
        $bertanda = fn (): Builder => KehadiranKelas::query()
            ->where(fn (Builder $kueri): Builder => $kueri
                ->whereIn('asal_status', [AsalStatusKehadiran::PembatalanIzin->value, AsalStatusKehadiran::PembatalanIzinTidakHadir->value])
                ->orWhere(fn (Builder $skorsing): Builder => $skorsing
                    ->where('asal_status', AsalStatusKehadiran::PembatalanSkorsing->value)
                    ->where('status', '!=', StatusKehadiranKelas::Hadir->value)))
            ->when($siswaId !== null, fn (Builder $kueri): Builder => $kueri->where('siswa_id', $siswaId))
            ->whereIn('pertemuan_kelas_id', $this->pertemuanSemesterBerjalan($tanggal));

        // Hampir setiap tap tidak punya baris seperti ini: periksa dulu tanpa kunci.
        if (! $bertanda()->exists()) {
            return 0;
        }

        return DB::transaction(function () use ($tanggal, $pelaku, $saatPenutupan, $bertanda): int {
            $baris = $bertanda()
                ->with(['siswa.user', 'pertemuan.rombel', 'pertemuan.kelompokMapelPilihan', 'pertemuan.mataPelajaran'])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $semuaSiswa = $baris->pluck('siswa_id')->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();
            $gerbang = $this->presensiGerbang->statusSiswaPada($tanggal, $semuaSiswa);
            $diskors = $this->skorsingPresensi->siswaDiskorsPada($tanggal, $semuaSiswa);
            $alpaTanpaCatatan = $saatPenutupan && $this->jadwalPresensi->untuk(KelompokPresensi::Siswa, $tanggal)->hariSekolah();
            $siswaBerubah = [];
            $berubah = 0;

            foreach ($baris as $satu) {
                $idSiswa = (int) $satu->siswa_id;

                if (in_array($idSiswa, $diskors, true)) {
                    continue;
                }

                $lama = $satu->status;
                $baru = self::statusSesudahPembatalan($gerbang[$idSiswa] ?? null, $alpaTanpaCatatan, (string) $satu->pertemuan->selesai, $satu->asal_status);

                if ($baru === null || $baru === $lama) {
                    continue;
                }

                $satu->update(['status' => $baru, 'penanda' => PenandaKehadiran::tryFrom($baru->value)]);
                $siswaBerubah[$idSiswa] = $idSiswa;
                $berubah++;

                $aksi = $satu->asal_status === AsalStatusKehadiran::PembatalanSkorsing ? AksiPresensi::KehadiranKelasDisesuaikan : AksiPresensi::KehadiranKelasDibetulkanIzin;
                activity('presensi')
                    ->causedBy($pelaku)
                    ->performedOn($satu)
                    ->event($aksi->value)
                    ->withChanges(['attributes' => ['status' => $baru->value], 'old' => ['status' => $lama->value]])
                    ->withProperties(['siswa' => $satu->siswa->user->name, 'tanggal' => $tanggal, 'pertemuan' => $satu->pertemuan->label().' · '.$satu->pertemuan->jam()])
                    ->log($aksi->label());
            }

            if ($berubah > 0) {
                sort($siswaBerubah);
                KehadiranKelasBerubah::dispatch($tanggal, $siswaBerubah);
            }

            return $berubah;
        }, self::ATTEMPTS);
    }

    /**
     * Dipanggil SkorsingService di dalam transaksinya SEBELUM skorsing
     * siswa itu ditulis atau dibatalkan, dan sebelum kunci apa pun di
     * tabel skorsing. Urutannya, sama dengan urutan penulis jurnal
     * (penutupan, semester, jurnal, kehadiran):
     * 1. baris penutupan_jurnal pada $dari sampai $sampai (indeks unik
     *    tanggal; tanggal yang belum ditutup ikut terkunci sebagai celah,
     *    jadi penutupan tanggal itu menunggu skorsing commit lalu membaca
     *    skorsingnya);
     * 2. semester yang rentangnya beririsan dengan rentang itu. Guru yang
     *    menyimpan jurnal memegang kunci bersama semester sejak langkah
     *    pertama (kunciSasaran), jadi ini menunggu jurnal yang sedang
     *    disimpan, dan jurnal yang baru mulai menunggu skorsing. Hanya ini
     *    yang menutup celah jurnal yang baru dibuat dan belum punya baris
     *    kehadiran untuk dikunci;
     * 3. baris kehadiran_kelas siswa itu di rentang (lewat pertemuan_kelas
     *    menurut tanggal; kehadiran_kelas sendiri tidak punya tanggal).
     * Pembacaan biasa baru sesudah ini, jadi snapshot transaksi terbentuk
     * sesudah semua penulis di rentang itu selesai.
     */
    public function kunciUntukSkorsing(int $siswaId, string $dari, string $sampai): void
    {
        PenutupanJurnal::query()
            ->whereBetween('tanggal', [$dari, $sampai])
            ->orderBy('tanggal')
            ->lockForUpdate()
            ->get(['id']);

        Semester::query()
            ->where('tanggal_mulai', '<=', $sampai)
            ->where('tanggal_selesai', '>=', $dari)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);

        KehadiranKelas::query()
            ->where('siswa_id', $siswaId)
            ->whereIn('pertemuan_kelas_id', PertemuanKelas::query()->whereBetween('tanggal', [$dari, $sampai])->select('id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id']);
    }

    /**
     * Dipanggil SkorsingService di dalam transaksinya SESUDAH skorsing
     * ditulis atau dibatalkan, untuk rentang skorsing itu saja. Setiap baris
     * kehadiran_kelas siswa itu di rentang, menurut kontrak SkorsingPresensi
     * (kunci bersama; hari milik skorsing lain tetap diskors):
     * - diskors: status skorsing, asal skorsing, penanda skorsing (Alpa,
     *   Bolos, Hadir, apa pun asalnya). Baris yang memuat pengamatan guru
     *   "tidak hadir" padahal siswanya hadir di gerbang (pengamatanTidakHadir)
     *   berasal "skorsing, tidak hadir";
     * - tidak diskors dan baris itu berasal skorsing (skorsing dibatalkan):
     *   - yang berasal "skorsing, tidak hadir" dikembalikan menjadi
     *     pengamatan guru: tanggal yang sudah ditutup (penutupan_jurnal)
     *     dihitung dengan aturan penutupan, termasuk bolos; yang belum
     *     menjadi tidak hadir dari guru;
     *   - selain itu, siswa yang hari itu Hadir di gerbang menjadi Hadir,
     *     karena selama skorsing aktif guru tidak bisa mencatat
     *     kehadirannya. Yang lain: tanggal yang sudah ditutup mengikuti
     *     gerbang (tanpa catatan menjadi Alpa), yang belum menjadi tidak
     *     hadir. Asalnya pembatalan skorsing, atau pembatalan izin bila
     *     izin atau sakit siswa itu pada tanggal tersebut sudah diterapkan
     *     lalu dibatalkan; keduanya tidak pernah menjadi bolos.
     *   Penanda dikosongkan.
     * Setiap tanggal yang berubah dicatat di log ("presensi",
     * kehadiran_kelas_disesuaikan_skorsing) atas $penyebab, dan
     * KehadiranKelasBerubah dipancarkan (sesudah commit).
     */
    public function sesuaikanSkorsing(Model $penyebab, int $siswaId, string $dari, string $sampai): void
    {
        DB::transaction(function () use ($penyebab, $siswaId, $dari, $sampai): void {
            $baris = KehadiranKelas::query()
                ->with('pertemuan')
                ->where('siswa_id', $siswaId)
                ->whereIn('pertemuan_kelas_id', PertemuanKelas::query()->whereBetween('tanggal', [$dari, $sampai])->select('id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($baris->isEmpty()) {
                return;
            }

            $ditutup = PenutupanJurnal::query()
                ->whereBetween('tanggal', [$dari, $sampai])
                ->sharedLock()
                ->pluck('tanggal')
                ->map(fn (mixed $tanggal): string => CarbonImmutable::parse($tanggal)->toDateString())
                ->flip();

            foreach ($baris->groupBy(fn (KehadiranKelas $satu): string => $satu->pertemuan->tanggal->toDateString()) as $tanggal => $hari) {
                $this->sesuaikanSkorsingSatuHari($penyebab, $siswaId, (string) $tanggal, $hari->all(), $ditutup->has((string) $tanggal));
            }
        });
    }

    /**
     * @param  list<KehadiranKelas>  $hari
     */
    private function sesuaikanSkorsingSatuHari(Model $penyebab, int $siswaId, string $tanggal, array $hari, bool $ditutup): void
    {
        $diskors = $this->skorsingPresensi->diskorsPada($siswaId, $tanggal);
        $gerbang = $diskors ? null : ($this->presensiGerbang->statusSiswaPada($tanggal, [$siswaId])[$siswaId] ?? null);
        $adaGerbang = $diskors ? false : $this->jadwalPresensi->untuk(KelompokPresensi::Siswa, $tanggal)->hariSekolah();
        $hadirDiGerbang = $gerbang !== null && $gerbang['status'] === StatusPresensi::Hadir;
        $izinDibatalkan = ! $diskors && $this->izinDibatalkanPada($siswaId, $tanggal);
        $berubah = 0;

        foreach ($hari as $satu) {
            if ($diskors) {
                $asal = self::pengamatanTidakHadir($satu) ? AsalStatusKehadiran::SkorsingTidakHadir : AsalStatusKehadiran::Skorsing;
                $baru = [StatusKehadiranKelas::Skorsing, $asal, PenandaKehadiran::Skorsing];
            } elseif ($satu->asal_status === AsalStatusKehadiran::SkorsingTidakHadir) {
                $baru = $ditutup
                    ? [self::statusDariGerbang($gerbang, $adaGerbang, (string) $satu->pertemuan->selesai), AsalStatusKehadiran::Penutupan, null]
                    : [StatusKehadiranKelas::TidakHadir, AsalStatusKehadiran::Guru, null];
            } elseif ($satu->asal_status === AsalStatusKehadiran::Skorsing || $satu->status === StatusKehadiranKelas::Skorsing) {
                $asal = $izinDibatalkan ? AsalStatusKehadiran::PembatalanIzin : AsalStatusKehadiran::PembatalanSkorsing;
                $baru = match (true) {
                    $hadirDiGerbang => [StatusKehadiranKelas::Hadir, AsalStatusKehadiran::PembatalanSkorsing, null],
                    $ditutup => [self::statusSesudahPembatalan($gerbang, true, (string) $satu->pertemuan->selesai, $asal) ?? StatusKehadiranKelas::Alpa, $asal, null],
                    default => [StatusKehadiranKelas::TidakHadir, $asal, null],
                };
            } else {
                continue;
            }

            if ($satu->status === $baru[0] && $satu->asal_status === $baru[1] && $satu->penanda === $baru[2]) {
                continue;
            }

            $satu->update(['status' => $baru[0], 'asal_status' => $baru[1], 'penanda' => $baru[2]]);
            $berubah++;
        }

        if ($berubah === 0) {
            return;
        }

        KehadiranKelasBerubah::dispatch($tanggal, [$siswaId]);

        activity('presensi')
            ->performedOn($penyebab)
            ->event(AksiPresensi::KehadiranKelasDisesuaikanSkorsing->value)
            ->withProperties(['siswa_id' => $siswaId, 'tanggal' => $tanggal, 'jumlah' => $berubah, 'diskors' => $diskors])
            ->log(AksiPresensi::KehadiranKelasDisesuaikanSkorsing->label());
    }

    /**
     * Apakah baris yang akan menjadi skorsing memuat pengamatan guru "tidak
     * hadir" terhadap siswa yang saat jurnal disimpan hadir di gerbang
     * (penanda kosong), atau sudah ditetapkan bolos dari pengamatan itu.
     * Baris yang sudah bertanda demikian tetap.
     */
    private static function pengamatanTidakHadir(KehadiranKelas $baris): bool
    {
        if ($baris->asal_status === AsalStatusKehadiran::SkorsingTidakHadir || $baris->status === StatusKehadiranKelas::Bolos) {
            return true;
        }

        return $baris->penanda === null
            && in_array($baris->status, [StatusKehadiranKelas::TidakHadir, StatusKehadiranKelas::Alpa], true)
            && in_array($baris->asal_status, [AsalStatusKehadiran::Guru, AsalStatusKehadiran::Penutupan, null], true);
    }

    /**
     * Apakah izin atau sakit siswa itu pada $tanggal pernah diterapkan lalu
     * dibatalkan.
     */
    private function izinDibatalkanPada(int $siswaId, string $tanggal): bool
    {
        return PermohonanPresensiHari::query()
            ->where('siswa_id', $siswaId)
            ->where('tanggal', $tanggal)
            ->where('status', StatusPermohonanHari::Dibatalkan->value)
            ->whereNotNull('diterapkan_pada')
            ->exists();
    }

    /**
     * Status kehadiran kelas yang ditetapkan sistem dari status gerbang
     * siswa ($masuk, null tanpa catatan) untuk blok yang berakhir pukul
     * $selesai: sakit, izin, dan dispensasi tetap; bolos kalau hadir atau
     * bolos dan masuk sebelum blok berakhir (atau tanpa jam masuk) pada hari
     * yang punya jadwal gerbang siswa; selain itu alpa.
     *
     * @param  array{status: StatusPresensi, jam_masuk: string|null}|null  $masuk
     */
    private static function statusDariGerbang(?array $masuk, bool $adaGerbang, string $selesai): StatusKehadiranKelas
    {
        return match (true) {
            $masuk !== null && $masuk['status'] === StatusPresensi::Sakit => StatusKehadiranKelas::Sakit,
            $masuk !== null && $masuk['status'] === StatusPresensi::Izin => StatusKehadiranKelas::Izin,
            $masuk !== null && $masuk['status'] === StatusPresensi::Dispensasi => StatusKehadiranKelas::Dispensasi,
            $adaGerbang
                && $masuk !== null
                && in_array($masuk['status'], [StatusPresensi::Hadir, StatusPresensi::Bolos], true)
                && ($masuk['jam_masuk'] === null || self::jam($masuk['jam_masuk']) < self::jam($selesai)) => StatusKehadiranKelas::Bolos,
            default => StatusKehadiranKelas::Alpa,
        };
    }

    /**
     * Status kehadiran kelas sesudah izin, sakit, atau skorsing dibatalkan,
     * dari catatan gerbang ($masuk) untuk blok yang berakhir pukul $selesai;
     * null berarti baris itu dibiarkan. Hadir di gerbang menjadi Hadir,
     * kecuali pada $asal pembatalan izin: menjadi alpa bila gurunya sendiri
     * menandai tidak hadir, atau siswanya masuk sesudah blok berakhir. Tidak
     * pernah bolos.
     *
     * @param  array{status: StatusPresensi, jam_masuk: string|null}|null  $masuk
     */
    private static function statusSesudahPembatalan(?array $masuk, bool $alpaTanpaCatatan, string $selesai, AsalStatusKehadiran $asal): ?StatusKehadiranKelas
    {
        if ($masuk === null) {
            return $alpaTanpaCatatan ? StatusKehadiranKelas::Alpa : null;
        }

        return match ($masuk['status']) {
            StatusPresensi::Alpa => StatusKehadiranKelas::Alpa,
            StatusPresensi::Sakit => StatusKehadiranKelas::Sakit,
            StatusPresensi::Izin => StatusKehadiranKelas::Izin,
            StatusPresensi::Dispensasi => StatusKehadiranKelas::Dispensasi,
            StatusPresensi::Hadir => $asal === AsalStatusKehadiran::PembatalanIzinTidakHadir
                || ($asal === AsalStatusKehadiran::PembatalanIzin && $masuk['jam_masuk'] !== null && self::jam($masuk['jam_masuk']) >= self::jam($selesai))
                ? StatusKehadiranKelas::Alpa
                : StatusKehadiranKelas::Hadir,
            default => null,
        };
    }

    /**
     * Id pertemuan pada $tanggal yang semesternya belum berakhir menurut
     * WaktuSekolah, sebagai subkueri.
     *
     * @return Builder<PertemuanKelas>
     */
    private function pertemuanSemesterBerjalan(string $tanggal): Builder
    {
        return PertemuanKelas::query()
            ->where('tanggal', $tanggal)
            ->whereIn('semester_id', Semester::query()->where('tanggal_selesai', '>=', $this->waktuSekolah->hariIni())->select('id'))
            ->select('id');
    }

    /**
     * Menutup satu tanggal; null kalau proses lain sudah menutupnya.
     *
     * @return array{tanggal: string, ada_pelajaran: bool, tidak_terisi: int, alpa: int, bolos: int}|null
     */
    private function tutup(string $tanggal): ?array
    {
        return DB::transaction(function () use ($tanggal): ?array {
            $sekarang = $this->waktuSekolah->sekarang()->format('Y-m-d H:i:s');
            $baru = DB::table('penutupan_jurnal')->insertOrIgnore([
                'tanggal' => $tanggal,
                'ada_pelajaran' => false,
                'ditutup_pada' => $sekarang,
                'created_at' => $sekarang,
                'updated_at' => $sekarang,
            ]);

            if ($baru === 0) {
                return null;
            }

            $blok = $this->pertemuanGuru->blokTerjadwal($tanggal);
            $jadwalSiswa = $this->jadwalPresensi->untuk(KelompokPresensi::Siswa, $tanggal);
            $jamPulang = $jadwalSiswa->pengecualian !== null ? $jadwalSiswa->jam?->mulaiPulang : null;
            $tidakTerisi = 0;

            foreach ($blok as $satu) {
                $baris = $satu->jurnal === null ? $this->barisTidakTerisi($satu, $sekarang) : null;

                if ($baris === null) {
                    continue;
                }

                if ($jamPulang !== null && self::jam($satu->mulai) >= self::jam($jamPulang)) {
                    DB::table('pertemuan_kelas')->insertOrIgnore([
                        ...$baris,
                        'status' => StatusPertemuan::TidakTerlaksana->value,
                        'alasan' => AlasanTidakTerlaksana::PulangLebihAwal->value,
                    ]);

                    continue;
                }

                $tidakTerisi += DB::table('pertemuan_kelas')->insertOrIgnore($baris);
            }

            $jumlah = $this->tetapkanAlpaBolos($tanggal, PertemuanKelas::query()->where('tanggal', $tanggal)->sharedLock()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
            $this->betulkanPembatalanIzin($tanggal, saatPenutupan: true);

            PenutupanJurnal::query()->where('tanggal', $tanggal)->update([
                'ada_pelajaran' => $blok !== [],
                'jumlah_tidak_terisi' => $tidakTerisi,
                'jumlah_alpa' => $jumlah['alpa'],
                'jumlah_bolos' => $jumlah['bolos'],
            ]);

            $this->sinkronAlasan->sinkronTanggal($tanggal);

            return ['tanggal' => $tanggal, 'ada_pelajaran' => $blok !== [], 'tidak_terisi' => $tidakTerisi, 'alpa' => $jumlah['alpa'], 'bolos' => $jumlah['bolos']];
        }, self::ATTEMPTS);
    }

    /**
     * Baris jurnal tidak terisi untuk blok ini, atau null kalau bloknya
     * tanpa guru.
     *
     * @return array<string, mixed>|null
     */
    private function barisTidakTerisi(BlokPertemuan $blok, string $sekarang): ?array
    {
        $pengganti = $blok->penggantian;
        $guru = $blok->guru[0] ?? null;

        if ($pengganti === null && $guru === null) {
            return null;
        }

        $penugasan = $pengganti === null ? self::penugasanGuru($blok, $guru) : null;

        return [
            'semester_id' => $blok->kelompok !== null ? $blok->kelompok->semester_id : $blok->penugasan[0]->semester_id,
            'tanggal' => $blok->tanggal,
            'jam_mulai_ke' => $blok->jamMulaiKe,
            'jam_selesai_ke' => $blok->jamSelesaiKe,
            'mulai' => $blok->mulai,
            'selesai' => $blok->selesai,
            'rombel_id' => $blok->kelompok === null ? $blok->rombel?->getKey() : null,
            'kelompok_mapel_pilihan_id' => $blok->kelompok?->getKey(),
            'mata_pelajaran_id' => $blok->mataPelajaran->getKey(),
            'jenis' => JenisPertemuan::Terjadwal->value,
            'status' => StatusPertemuan::TidakTerisi->value,
            'ptk_id' => $pengganti !== null ? $pengganti->ptk_pengganti_id : $guru->getKey(),
            'penugasan_mengajar_id' => $penugasan?->getKey(),
            'penggantian_guru_id' => $pengganti?->getKey(),
            'created_at' => $sekarang,
            'updated_at' => $sekarang,
        ];
    }

    private static function penugasanGuru(BlokPertemuan $blok, Ptk $guru): ?PenugasanMengajar
    {
        foreach ($blok->penugasan as $penugasan) {
            if ((int) $penugasan->ptk_id === (int) $guru->getKey()) {
                return $penugasan;
            }
        }

        return null;
    }

    /**
     * "HH:MM:SS" dari "HH:MM" atau "HH:MM:SS", untuk dibandingkan.
     */
    private static function jam(string $jam): string
    {
        return strlen($jam) === 5 ? $jam.':00' : substr($jam, 0, 8);
    }
}
