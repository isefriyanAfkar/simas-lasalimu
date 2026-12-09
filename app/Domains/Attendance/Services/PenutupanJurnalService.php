<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Attendance\Enums\JenisPertemuan;
use App\Domains\Attendance\Enums\StatusKehadiranKelas;
use App\Domains\Attendance\Enums\StatusPertemuan;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PenutupanJurnal;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Models\Ptk;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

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
 * - kehadiran "tidak hadir" semua jurnal tanggal itu ditetapkan menjadi
 *   bolos atau alpa (tetapkanAlpaBolos);
 * - jumlahnya disimpan di baris penutupan.
 *
 * Jadwal dan presensi gerbang dibaca tanpa kunci; baris kehadiran_kelas
 * yang diubah dikunci. Modul ini tidak mengambil kunci identitas dan tidak
 * menulis presensi_harian.
 */
class PenutupanJurnalService
{
    public function __construct(
        private WaktuSekolah $waktuSekolah,
        private PertemuanGuru $pertemuanGuru,
        private PresensiGerbang $presensiGerbang,
    ) {}

    /**
     * Menutup setiap tanggal yang sudah waktunya; mengembalikan yang
     * ditutup, urut dari yang terlama.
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

        for ($tanggal = CarbonImmutable::parse($mulaiBerlaku); $tanggal->toDateString() < $hariIni; $tanggal = $tanggal->addDay()) {
            $hari = $tanggal->toDateString();

            if ($sudah->has($hari)) {
                continue;
            }

            $tertutup = $this->tutup($hari);

            if ($tertutup !== null) {
                $hasil[] = $tertutup;
            }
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
     * Kehadiran "tidak hadir" pada jurnal-jurnal ini menjadi bolos kalau
     * siswa itu tercatat masuk gerbang (PresensiGerbang::statusSiswaPada,
     * hadir atau bolos) sebelum blok jurnalnya berakhir, atau tercatat
     * masuk tanpa jam masuk (catatan lama). Selain itu, termasuk yang
     * masuk tepat saat atau sesudah blok berakhir, menjadi alpa. Baris
     * yang diubah dikunci. Dipanggil di dalam transaksi pemanggil.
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

        $selesai = PertemuanKelas::query()->whereKey($baris->pluck('pertemuan_kelas_id')->unique()->all())->pluck('selesai', 'id');
        $gerbang = $this->presensiGerbang->statusSiswaPada($tanggal, $baris->pluck('siswa_id')->map(fn (mixed $id): int => (int) $id)->unique()->values()->all());

        foreach ($baris as $satu) {
            $masuk = $gerbang[(int) $satu->siswa_id] ?? null;
            $bolos = $masuk !== null
                && in_array($masuk['status'], [StatusPresensi::Hadir, StatusPresensi::Bolos], true)
                && ($masuk['jam_masuk'] === null || self::jam($masuk['jam_masuk']) < self::jam((string) $selesai[$satu->pertemuan_kelas_id]));
            $satu->update(['status' => $bolos ? StatusKehadiranKelas::Bolos : StatusKehadiranKelas::Alpa]);
            $jumlah[$bolos ? 'bolos' : 'alpa']++;
        }

        return $jumlah;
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
            $tidakTerisi = 0;

            foreach ($blok as $satu) {
                $baris = $satu->jurnal === null ? $this->barisTidakTerisi($satu, $sekarang) : null;

                if ($baris !== null) {
                    $tidakTerisi += DB::table('pertemuan_kelas')->insertOrIgnore($baris);
                }
            }

            $jumlah = $this->tetapkanAlpaBolos($tanggal, PertemuanKelas::query()->where('tanggal', $tanggal)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());

            PenutupanJurnal::query()->where('tanggal', $tanggal)->update([
                'ada_pelajaran' => $blok !== [],
                'jumlah_tidak_terisi' => $tidakTerisi,
                'jumlah_alpa' => $jumlah['alpa'],
                'jumlah_bolos' => $jumlah['bolos'],
            ]);

            return ['tanggal' => $tanggal, 'ada_pelajaran' => $blok !== [], 'tidak_terisi' => $tidakTerisi, 'alpa' => $jumlah['alpa'], 'bolos' => $jumlah['bolos']];
        });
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
