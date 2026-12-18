<?php

namespace App\Domains\Foundation\Services;

use App\Domains\Foundation\Settings\CatatanKesehatan;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Pemeriksaan kesehatan server untuk halaman Kesehatan Server (hanya
 * super_admin). Nilainya dibaca dari PHP yang sedang berjalan; dipanggil
 * dari halaman web, jadi yang terbaca adalah PHP web (misalnya PHP 8.4
 * lewat .htaccess), bukan PHP baris perintah atau pengaturan paket di
 * hPanel.
 *
 * Setiap baris diberi tanda dengan alasannya: Cukup atau Kurang untuk
 * pengaturan server, Cukup atau Perlu dicek untuk catatan pekerjaan
 * terjadwal. Batasnya sama dengan docs/pemasangan-hostinger.md:
 * - PHP 8.4 atau lebih baru;
 * - upload_max_filesize minimal 16M, post_max_size minimal 20M,
 *   memory_limit minimal 512M (atau -1), max_execution_time minimal 30
 *   detik (atau 0, tanpa batas);
 * - ekstensi gd dan exif aktif;
 * - zona waktu aplikasi sama dengan zona waktu sekolah;
 * - schedule:run tercatat berjalan paling lama 5 menit yang lalu
 *   (catatJadwalBerjalan, dipanggil setiap kali perintah itu dimulai);
 * - batas foto PemrosesFoto sama dengan batas unggahan sementara Livewire;
 * - penutupan jurnal terakhir yang berhasil paling lama 1 hari yang lalu
 *   (catatPenutupanJurnal, dipanggil modul jurnal sesudah semua tanggal
 *   tertutup tanpa galat). Selama jurnal belum berlaku
 *   (PengaturanPresensi::jurnal_mulai_berlaku kosong) baris ini tidak
 *   diperiksa;
 * - penutupan gagal terakhir (catatPenutupanGagal, dipanggil
 *   PenutupanPresensiService dan PenutupanJurnalService): ditandai Perlu
 *   dicek selama kegagalannya belum lebih dari 48 jam dan belum ada
 *   penutupan berhasil jenis yang sama sesudahnya (catatPenutupanGerbang
 *   atau catatPenutupanJurnal); dibaca lewat penutupanGagalTerbuka, yang
 *   juga dipakai widget dasbor;
 * - hari pelajaran cocok dengan hari gerbang siswa (KecocokanHariSekolah,
 *   diisi Attendance); hari yang tidak cocok ditandai Perlu dicek;
 * - alamat dasar QR verifikasi dokumen resmi (AlamatVerifikasi, dari
 *   APP_URL): Kurang bila kosong, bukan https, atau localhost/127.0.0.1;
 * - diagnosis proxy (hanya Info): IP terdeteksi untuk permintaan ini dan
 *   ada tidaknya header X-Forwarded-For, tanpa nilai headernya.
 *
 * Tidak ada nilai .env, kunci, atau path server yang dikembalikan.
 */
class KesehatanServer
{
    private const int MENIT_JADWAL_MAKS = 5;

    private const int JAM_GAGAL_MAKS = 48;

    private const int PESAN_MAKS_KARAKTER = 200;

    public function __construct(private WaktuSekolah $waktuSekolah) {}

    /**
     * Pemeriksaan atas PHP yang sedang berjalan.
     *
     * @return list<array{nama: string, nilai: string, cukup: bool, tanda: string, alasan: string}>
     */
    public function periksa(): array
    {
        $catatan = app(CatatanKesehatan::class);
        $tercatat = $catatan->jadwal_terakhir;
        $penutupan = $catatan->penutupan_jurnal_terakhir;
        $aturan = (array) config('livewire.temporary_file_upload.rules', []);
        $batasLivewire = null;

        foreach ($aturan as $satu) {
            if (is_string($satu) && preg_match('/^max:(\d+)$/', $satu, $cocok) === 1) {
                $batasLivewire = (int) $cocok[1];
            }
        }

        $versiDb = DB::selectOne('SELECT VERSION() as ver');

        return [...$this->nilai([
            'versi_php' => PHP_VERSION,
            'driver_database' => config('database.default', 'mysql'),
            'versi_database' => $versiDb->ver ?? 'tidak diketahui',
            'upload_max_filesize' => ini_get('upload_max_filesize'),
            'post_max_size' => ini_get('post_max_size'),
            'memory_limit' => ini_get('memory_limit'),
            'max_execution_time' => ini_get('max_execution_time'),
            'gd' => extension_loaded('gd'),
            'exif' => extension_loaded('exif'),
            'zona_aplikasi' => date_default_timezone_get(),
            'zona_sekolah' => app(PengaturanSekolah::class)->zona_waktu->value,
            'jadwal_terakhir' => is_int($tercatat) ? CarbonImmutable::createFromTimestamp($tercatat, date_default_timezone_get()) : null,
            'sekarang' => $this->waktuSekolah->sekarang(),
            'batas_livewire_kb' => $batasLivewire,
            'jurnal_mulai_berlaku' => app(PengaturanPresensi::class)->jurnal_mulai_berlaku,
            'penutupan_jurnal_terakhir' => is_int($penutupan) ? CarbonImmutable::createFromTimestamp($penutupan, date_default_timezone_get()) : null,
            'penutupan_gagal' => $this->penutupanGagalTerbuka(),
            'hari_tidak_cocok' => app(KecocokanHariSekolah::class)->ketidakcocokan(),
        ]), ...$this->barisProxy((string) request()->ip(), request()->headers->has('X-Forwarded-For')), ...$this->barisAlamatVerifikasi()];
    }

    /**
     * Baris alamat dasar QR verifikasi dokumen resmi (APP_URL, dibaca lewat
     * AlamatVerifikasi). Kurang bila alamatnya kosong, bukan https, atau
     * mengarah ke localhost atau 127.0.0.1: QR yang tercetak tidak akan
     * bisa dipindai dari perangkat lain, dan di produksi persetujuan
     * dokumen ditolak. Alasannya memuat peringatan itu.
     *
     * @return list<array{nama: string, nilai: string, cukup: bool, tanda: string, alasan: string}>
     */
    public function barisAlamatVerifikasi(): array
    {
        $alamat = app(AlamatVerifikasi::class);
        $dasar = $alamat->dasar();
        $masalah = $alamat->masalah();

        return [self::baris(
            'Alamat QR verifikasi dokumen',
            $dasar === '' ? 'belum diisi' : $dasar,
            $masalah === null,
            $masalah ?? "QR pada dokumen resmi mengarah ke {$alamat->urlUntuk('kode')} (kode sesuai persetujuan). Alamat diatur lewat APP_URL.",
        )];
    }

    /**
     * Dua baris diagnosis proxy, hanya informasi: IP yang dikenali untuk
     * permintaan ini, dan apakah header X-Forwarded-For ikut terkirim.
     * Kalau IP terdeteksi sama dengan IP proxy hosting padahal headernya
     * ada, pembatas percobaan masuk per IP menganggap semua pengguna satu
     * alamat. Nilai header sengaja tidak ditampilkan.
     *
     * @return list<array{nama: string, nilai: string, cukup: bool, tanda: string, alasan: string}>
     */
    private function barisProxy(string $ip, bool $adaForwardedFor): array
    {
        return [
            self::baris('IP terdeteksi untuk permintaan ini', $ip === '' ? 'tidak diketahui' : $ip, true, 'IP yang dipakai SIMAS untuk permintaan ini, termasuk oleh pembatas percobaan masuk.', 'Info'),
            self::baris('Header X-Forwarded-For', $adaForwardedFor ? 'ada' : 'tidak ada', true, 'Ada berarti permintaan lewat proxy atau CDN. Nilai headernya tidak ditampilkan.', 'Info'),
        ];
    }

    /**
     * Menilai satu bacaan server.
     *
     * @param  array{versi_php: string, driver_database: string, versi_database: string, upload_max_filesize: string|false, post_max_size: string|false, memory_limit: string|false, max_execution_time: string|false, gd: bool, exif: bool, zona_aplikasi: string, zona_sekolah: string, jadwal_terakhir: CarbonImmutable|null, sekarang: CarbonImmutable, batas_livewire_kb: int|null, jurnal_mulai_berlaku: string|null, penutupan_jurnal_terakhir: CarbonImmutable|null, penutupan_gagal: array{jenis: string, label: string, pada: CarbonImmutable, pesan: string}|null, hari_tidak_cocok: list<string>}  $bacaan
     * @return list<array{nama: string, nilai: string, cukup: bool, tanda: string, alasan: string}>
     */
    public function nilai(array $bacaan): array
    {
        $memori = (string) $bacaan['memory_limit'];
        $waktuEksekusi = (int) $bacaan['max_execution_time'];
        $jadwal = $bacaan['jadwal_terakhir'];
        $penutupan = $bacaan['penutupan_jurnal_terakhir'];
        $jurnalBerlaku = $bacaan['jurnal_mulai_berlaku'] !== null;
        $penutupanCukup = ! $jurnalBerlaku || ($penutupan !== null && $penutupan->greaterThanOrEqualTo($bacaan['sekarang']->subDay()));
        $gagal = $bacaan['penutupan_gagal'];
        $batasFotoMb = intdiv(PemrosesFoto::MAKS_BYTE, 1024 * 1024);
        $batasLivewireMb = $bacaan['batas_livewire_kb'] === null ? null : intdiv($bacaan['batas_livewire_kb'], 1024);

        return [
            self::baris('Versi PHP', $bacaan['versi_php'], version_compare($bacaan['versi_php'], '8.4.0', '>='), 'SIMAS memerlukan PHP 8.4 atau lebih baru.'),
            self::baris('Versi database', "{$bacaan['driver_database']} {$bacaan['versi_database']}", true, 'Versi database server yang sedang terhubung.', 'Info'),
            self::baris('upload_max_filesize', (string) $bacaan['upload_max_filesize'], self::keByte($bacaan['upload_max_filesize']) >= 16 * 1024 * 1024, 'Minimal 16M, supaya foto 15 MB tidak dibuang PHP sebelum sampai ke SIMAS.'),
            self::baris('post_max_size', (string) $bacaan['post_max_size'], self::keByte($bacaan['post_max_size']) >= 20 * 1024 * 1024, 'Minimal 20M, supaya kiriman foto beserta isian form tidak ditolak.'),
            self::baris('memory_limit', $memori === '-1' ? 'tanpa batas' : $memori, $memori === '-1' || self::keByte($memori) >= 512 * 1024 * 1024, 'Minimal 512M, supaya foto sampai 40 megapiksel bisa dibuka GD.'),
            self::baris('max_execution_time', $waktuEksekusi === 0 ? 'tanpa batas' : $waktuEksekusi.' detik', $waktuEksekusi === 0 || $waktuEksekusi >= 30, 'Minimal 30 detik (atau tanpa batas), supaya pemrosesan foto dan cetak roster selesai.'),
            self::baris('Ekstensi gd', $bacaan['gd'] ? 'aktif' : 'tidak aktif', $bacaan['gd'], 'Dipakai untuk mengecilkan foto bukti mengajar.'),
            self::baris('Ekstensi exif', $bacaan['exif'] ? 'aktif' : 'tidak aktif', $bacaan['exif'], 'Dipakai untuk membaca arah foto dari kamera ponsel.'),
            self::baris('Zona waktu', "aplikasi {$bacaan['zona_aplikasi']}, sekolah {$bacaan['zona_sekolah']}", $bacaan['zona_aplikasi'] === $bacaan['zona_sekolah'], 'Zona waktu aplikasi harus sama dengan zona waktu sekolah di Pengaturan Sekolah.'),
            self::baris(
                'Penjadwal (schedule:run)',
                $jadwal === null ? 'belum pernah tercatat' : 'terakhir berjalan '.$jadwal->setTimezone($bacaan['sekarang']->getTimezone())->format('d/m/Y H.i'),
                $jadwal !== null && $jadwal->greaterThanOrEqualTo($bacaan['sekarang']->subMinutes(self::MENIT_JADWAL_MAKS)),
                'Cron menjalankan schedule:run setiap menit. Lebih dari 5 menit tanpa catatan berarti cron tidak berjalan.',
            ),
            self::baris(
                'Batas foto',
                "{$batasFotoMb} MB (unggahan sementara Livewire ".($batasLivewireMb === null ? 'tanpa batas' : "{$batasLivewireMb} MB").')',
                $bacaan['batas_livewire_kb'] !== null && $bacaan['batas_livewire_kb'] * 1024 === PemrosesFoto::MAKS_BYTE,
                'Batas PemrosesFoto dan unggahan sementara Livewire harus sama, supaya guru selalu melihat pesan yang sama.',
            ),
            self::baris(
                'Penutupan jurnal terakhir berhasil',
                match (true) {
                    ! $jurnalBerlaku => 'jurnal belum berlaku',
                    $penutupan === null => 'belum pernah tercatat',
                    default => $penutupan->setTimezone($bacaan['sekarang']->getTimezone())->format('d/m/Y H.i'),
                },
                $penutupanCukup,
                'Penutupan jurnal (simas:tutup-jurnal) berjalan setiap 15 menit. Lebih dari 1 hari tanpa penutupan yang berhasil berarti ada tanggal yang gagal ditutup; lihat log aplikasi.',
                $penutupanCukup ? 'Cukup' : 'Perlu dicek',
            ),
            self::baris(
                'Penutupan gagal terakhir',
                $gagal === null ? 'tidak ada' : "{$gagal['label']}, {$gagal['pada']->setTimezone($bacaan['sekarang']->getTimezone())->format('d/m/Y H.i')}: {$gagal['pesan']}",
                $gagal === null,
                $gagal === null
                    ? 'Penutupan presensi gerbang dan jurnal yang gagal dicatat di sini sampai penutupan jenis yang sama berhasil lagi, paling lama 48 jam.'
                    : 'Ada penutupan yang gagal dan belum berhasil lagi. Lihat log aplikasi untuk rincian; penutupan dicoba lagi otomatis di jalan berikutnya.',
                $gagal === null ? 'Cukup' : 'Perlu dicek',
            ),
            self::baris(
                'Hari pelajaran dan hari gerbang siswa',
                $bacaan['hari_tidak_cocok'] === [] ? 'cocok' : implode(' ', $bacaan['hari_tidak_cocok']),
                $bacaan['hari_tidak_cocok'] === [],
                'Hari yang punya pelajaran di jadwal jam pelajaran mingguan harus punya jam gerbang siswa di Pengaturan Presensi, dan sebaliknya.',
                $bacaan['hari_tidak_cocok'] === [] ? 'Cukup' : 'Perlu dicek',
            ),
        ];
    }

    /**
     * Mencatat bahwa schedule:run baru saja dimulai (dipanggil dari
     * pendengar CommandStarting di AppServiceProvider).
     */
    public function catatJadwalBerjalan(): void
    {
        $catatan = app(CatatanKesehatan::class);
        $catatan->jadwal_terakhir = $this->waktuSekolah->sekarang()->getTimestamp();
        $catatan->save();
    }

    /**
     * Mencatat bahwa penutupan jurnal baru saja selesai tanpa galat di
     * tanggal mana pun (dipanggil PenutupanJurnalService::jalankan).
     */
    public function catatPenutupanJurnal(): void
    {
        $catatan = app(CatatanKesehatan::class);
        $catatan->penutupan_jurnal_terakhir = $this->waktuSekolah->sekarang()->getTimestamp();
        $catatan->save();
    }

    /**
     * Mencatat bahwa penutupan presensi gerbang baru saja selesai tanpa
     * pasangan (tanggal, kelompok) yang gagal (dipanggil
     * PenutupanPresensiService::jalankan).
     */
    public function catatPenutupanGerbang(): void
    {
        $catatan = app(CatatanKesehatan::class);
        $catatan->penutupan_gerbang_terakhir = $this->waktuSekolah->sekarang()->getTimestamp();
        $catatan->save();
    }

    /**
     * Mencatat penutupan ($jenis: 'gerbang' atau 'jurnal') yang gagal:
     * waktu, jenis, dan pesan galat dijadikan satu baris paling banyak
     * PESAN_MAKS_KARAKTER karakter. Dipanggil sesudah transaksi yang gagal
     * di-rollback, jadi catatan ini tidak ikut hilang. Tidak pernah melempar
     * galat ke pemanggil: kegagalan menyimpan hanya dilaporkan lewat report().
     */
    public function catatPenutupanGagal(string $jenis, Throwable $galat): void
    {
        try {
            $pesan = trim((string) preg_replace('/\s+/u', ' ', class_basename($galat).': '.$galat->getMessage()));
            $catatan = app(CatatanKesehatan::class);
            $catatan->penutupan_gagal_pada = $this->waktuSekolah->sekarang()->getTimestamp();
            $catatan->penutupan_gagal_jenis = $jenis;
            $catatan->penutupan_gagal_pesan = mb_strimwidth($pesan, 0, self::PESAN_MAKS_KARAKTER, '…');
            $catatan->save();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Kegagalan penutupan terakhir yang masih perlu diperhatikan: tidak
     * lebih lama dari JAM_GAGAL_MAKS jam yang lalu, dan belum ada penutupan
     * berhasil jenis yang sama sesudahnya (gerbang: penutupan_gerbang_terakhir,
     * jurnal: penutupan_jurnal_terakhir). Null kalau tidak ada.
     *
     * @return array{jenis: string, label: string, pada: CarbonImmutable, pesan: string}|null
     */
    public function penutupanGagalTerbuka(): ?array
    {
        $catatan = app(CatatanKesehatan::class);
        $gagalPada = $catatan->penutupan_gagal_pada;
        $jenis = $catatan->penutupan_gagal_jenis;

        if ($gagalPada === null || ! in_array($jenis, ['gerbang', 'jurnal'], true)) {
            return null;
        }

        $sekarang = $this->waktuSekolah->sekarang();
        $pada = CarbonImmutable::createFromTimestamp($gagalPada, $sekarang->getTimezone());

        if ($pada->lessThan($sekarang->subHours(self::JAM_GAGAL_MAKS))) {
            return null;
        }

        $berhasil = $jenis === 'gerbang' ? $catatan->penutupan_gerbang_terakhir : $catatan->penutupan_jurnal_terakhir;

        if ($berhasil !== null && $berhasil > $gagalPada) {
            return null;
        }

        return [
            'jenis' => $jenis,
            'label' => $jenis === 'gerbang' ? 'Penutupan presensi gerbang (simas:tutup-presensi)' : 'Penutupan jurnal (simas:tutup-jurnal)',
            'pada' => $pada,
            'pesan' => (string) $catatan->penutupan_gagal_pesan,
        ];
    }

    /**
     * Satu baris pemeriksaan; tandanya Cukup atau Kurang kalau tidak
     * diberikan.
     *
     * @return array{nama: string, nilai: string, cukup: bool, tanda: string, alasan: string}
     */
    private static function baris(string $nama, string $nilai, bool $cukup, string $alasan, ?string $tanda = null): array
    {
        return ['nama' => $nama, 'nilai' => $nilai, 'cukup' => $cukup, 'tanda' => $tanda ?? ($cukup ? 'Cukup' : 'Kurang'), 'alasan' => $alasan];
    }

    /**
     * Ukuran ini PHP ("16M", "16384K", "1G", atau angka byte) dalam byte;
     * nilai yang tidak terbaca menjadi 0.
     */
    private static function keByte(string|false $ukuran): int
    {
        if ($ukuran === false || preg_match('/^\s*(\d+)\s*([KMG]?)\s*$/i', $ukuran, $cocok) !== 1) {
            return 0;
        }

        return (int) $cocok[1] * match (strtoupper($cocok[2])) {
            'K' => 1024,
            'M' => 1024 * 1024,
            'G' => 1024 * 1024 * 1024,
            default => 1,
        };
    }
}
