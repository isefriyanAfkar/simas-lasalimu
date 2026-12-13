<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Enums\JenisSlotJam;
use App\Domains\Academic\Enums\SumberJamPelajaran;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Services\JadwalPelajaran;
use App\Domains\Academic\Services\JamPelajaran;
use App\Domains\Academic\Services\KejadianPelajaran;
use App\Domains\Academic\Services\PenugasanGuru;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Academic\Services\SlotJamPelajaran;
use App\Domains\Attendance\Enums\JenisPertemuan;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\PenandaKehadiran;
use App\Domains\Attendance\Enums\StatusKehadiranKelas;
use App\Domains\Attendance\Enums\StatusPertemuan;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\PenggantianGuru;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Enums\JenisPtk;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;

/**
 * Pertemuan seorang guru pada satu tanggal, untuk panel guru dan jurnal
 * mengajar. Dibaca dari JadwalPelajaran::untuk, jadi hari libur, periode
 * khusus, versi roster yang berlaku, dan penugasan pengganti tetap sudah
 * ditangani di sana; modul ini tidak membaca roster atau jam pelajaran
 * sendiri.
 *
 * - Blok: jam ke- berurutan (menurut nomornya, juga kalau di antaranya ada
 *   istirahat) untuk sasaran yang sama dan guru yang sama pada tanggal itu.
 *   Sasarannya rombel dan mapel untuk pelajaran rombel, atau kelompok mapel
 *   pilihan. Kalau gurunya berganti di jam berikutnya (mapel dibagi dua
 *   guru), blok dipecah. Satu blok diisi satu jurnal.
 * - Team teaching (beberapa penugasan untuk rombel, mapel, dan jam yang
 *   sama) menjadi satu blok dengan semua gurunya; blok itu tampil bagi
 *   setiap guru tersebut.
 * - Tanggal libur tidak punya blok, dan nama liburnya disebut.
 * - Blok "sekarang" (hanya untuk hari ini menurut WaktuSekolah): yang
 *   sedang berlangsung; kalau tidak ada, blok berikutnya; kalau semua sudah
 *   lewat, blok terakhir.
 * - Setiap blok membawa jurnalnya kalau sudah diisi (satu query untuk
 *   semua blok tanggal itu), dan peserta() membaca peserta sebuah blok.
 *
 * Satu-satunya pembaca jurnal mengajar dan presensi kelas untuk guru.
 * Hanya membaca, tanpa kunci, kecuali peserta() yang membaca skorsing
 * lewat kontrak SkorsingPresensi dengan kunci bersama.
 */
class PertemuanGuru
{
    /**
     * Jam asli yang ditukar paling jauh sekian hari sebelum atau sesudah
     * hari ini.
     */
    public const int BATAS_HARI_TUKAR = 6;

    public function __construct(
        private JadwalPelajaran $jadwalPelajaran,
        private JamPelajaran $jamPelajaran,
        private WaktuSekolah $waktuSekolah,
        private RombelSiswa $rombelSiswa,
        private PenugasanGuru $penugasanGuru,
        private PresensiGerbang $presensiGerbang,
        private PengenalKartu $pengenalKartu,
        private JadwalPresensi $jadwalPresensi,
        private SkorsingPresensi $skorsingPresensi,
    ) {}

    public function hariIni(Ptk $ptk): HariMengajar
    {
        return $this->pada($ptk, $this->waktuSekolah->hariIni());
    }

    public function pada(Ptk $ptk, string $tanggal): HariMengajar
    {
        $hari = $this->jamPelajaran->untuk($tanggal);
        $penggantian = $this->penggantian($tanggal);
        $id = (int) $ptk->getKey();
        $blok = [];

        foreach ($this->blok($this->jadwalPelajaran->untuk($tanggal)) as $satu) {
            $ganti = $penggantian[$satu->kunci()] ?? null;

            if (self::diajar($satu, $id) || ($ganti !== null && (int) $ganti->ptk_pengganti_id === $id)) {
                $blok[] = $satu->denganPenggantian($ganti);
            }
        }

        $jurnal = $this->jurnal($tanggal, $blok);
        $blok = [
            ...array_map(fn (BlokPertemuan $satu): BlokPertemuan => $satu->denganJurnal($jurnal[$satu->kunci()] ?? null), $blok),
            ...$this->blokDiLuarJadwal($ptk, $tanggal),
        ];
        usort($blok, fn (BlokPertemuan $a, BlokPertemuan $b): int => [$a->jamMulaiKe, $a->label()] <=> [$b->jamMulaiKe, $b->label()]);

        return new HariMengajar(
            $tanggal,
            $hari->sumber === SumberJamPelajaran::Libur ? $hari->nama : null,
            $blok,
            $tanggal === $this->waktuSekolah->hariIni() ? $this->sekarang($blok) : null,
        );
    }

    /**
     * Semua blok terjadwal pada tanggal itu, masing-masing dengan
     * penunjukan pengganti dan jurnalnya, untuk penutupan jurnal. Tanggal
     * libur tidak punya blok.
     *
     * @return list<BlokPertemuan>
     */
    public function blokTerjadwal(string $tanggal): array
    {
        $penggantian = $this->penggantian($tanggal);
        $blok = array_map(fn (BlokPertemuan $satu): BlokPertemuan => $satu->denganPenggantian($penggantian[$satu->kunci()] ?? null), $this->blok($this->jadwalPelajaran->untuk($tanggal)));
        $jurnal = $this->jurnal($tanggal, $blok);

        return array_map(fn (BlokPertemuan $satu): BlokPertemuan => $satu->denganJurnal($jurnal[$satu->kunci()] ?? null), $blok);
    }

    /**
     * Semua blok terjadwal dari $dari sampai $sampai (keduanya termasuk),
     * seperti blokTerjadwal per tanggal, urut tanggal lalu jam. Jadwal,
     * penunjukan pengganti, dan jurnal masing-masing dibaca sekali untuk
     * seluruh rentang, jadi jumlah query tidak bertambah per tanggal.
     *
     * @return list<BlokPertemuan>
     */
    public function blokTerjadwalAntara(string $dari, string $sampai): array
    {
        $perTanggal = [];

        foreach ($this->jadwalPelajaran->antara($dari, $sampai) as $kejadian) {
            $perTanggal[$kejadian->tanggal][] = $kejadian;
        }

        if ($perTanggal === []) {
            return [];
        }

        $penggantian = PenggantianGuru::query()
            ->with(['ptkAsal.user', 'ptkPengganti.user'])
            ->whereBetween('tanggal', [$dari, $sampai])
            ->get()
            ->mapWithKeys(fn (PenggantianGuru $satu): array => [$satu->tanggal->toDateString().'|'.self::kunciPenggantian($satu) => $satu])
            ->all();
        $jurnal = PertemuanKelas::query()
            ->with('ditukarKe')
            ->whereBetween('tanggal', [$dari, $sampai])
            ->get()
            ->mapWithKeys(fn (PertemuanKelas $satu): array => [$satu->tanggal->toDateString().'|'.self::kunciJurnal($satu) => $satu])
            ->all();
        ksort($perTanggal);
        $hasil = [];

        foreach ($perTanggal as $tanggal => $kejadian) {
            foreach ($this->blok($kejadian) as $satu) {
                $kunci = $tanggal.'|'.$satu->kunci();
                $hasil[] = $satu->denganPenggantian($penggantian[$kunci] ?? null)->denganJurnal($jurnal[$kunci] ?? null);
            }
        }

        return $hasil;
    }

    /**
     * Siswa pemilik kartu yang dipindai guru di Isi jurnal, kalau ia salah
     * satu $pesertaId (peserta blok yang sedang diisi). Kartu dikenali lewat
     * PengenalKartu. Ditolak dengan pesan: kode yang tidak dikenali, kartu
     * yang sudah nonaktif, kartu guru atau staf, dan kartu siswa yang bukan
     * peserta pertemuan ini. Hanya membaca; menandai hadir dilakukan
     * halaman pada isian yang baru disimpan lewat JurnalMengajarService.
     *
     * @param  list<int>  $pesertaId
     * @return array{id: int, nama: string}
     *
     * @throws PelanggaranAturanPresensi
     */
    public function pesertaDariKartu(string $kode, array $pesertaId): array
    {
        $kartu = $this->pengenalKartu->kenali($kode)->kartu;

        if ($kartu === null) {
            throw PelanggaranAturanPresensi::kartuTidakDikenali();
        }

        if ($kartu->dinonaktifkan_pada !== null) {
            throw PelanggaranAturanPresensi::kartuSudahNonaktif();
        }

        $siswa = $kartu->siswa;

        if ($siswa === null) {
            throw PelanggaranAturanPresensi::bukanKartuSiswa();
        }

        if (! in_array((int) $siswa->getKey(), $pesertaId, true)) {
            throw PelanggaranAturanPresensi::bukanPesertaPertemuan($siswa->user->name);
        }

        return ['id' => (int) $siswa->getKey(), 'nama' => $siswa->user->name];
    }

    /**
     * Blok guru ini pada tanggal yang sudah lewat yang jurnalnya sedang
     * dibuka operator (dibuka_sampai belum lewat), urut tanggal lalu jam.
     *
     * @return list<BlokPertemuan>
     */
    public function jurnalDibuka(Ptk $ptk): array
    {
        $sekarang = $this->waktuSekolah->sekarang();
        $tanggal = PertemuanKelas::query()
            ->where('dibuka_sampai', '>', $sekarang->format('Y-m-d H:i:s'))
            ->where('tanggal', '<', $this->waktuSekolah->hariIni())
            ->orderBy('tanggal')
            ->distinct()
            ->pluck('tanggal')
            ->map(fn (mixed $satu): string => CarbonImmutable::parse($satu)->toDateString())
            ->unique();
        $blok = [];

        foreach ($tanggal as $satu) {
            foreach ($this->pada($ptk, $satu)->blok as $kandidat) {
                if ($kandidat->jurnal !== null && $kandidat->jurnal->masihDibukaPada($sekarang) && ! $kandidat->digantikanBagi($ptk)) {
                    $blok[] = $kandidat;
                }
            }
        }

        return $blok;
    }

    /**
     * Guru yang punya blok terjadwal pada tanggal itu, urut nama, untuk
     * memilih guru yang berhalangan.
     *
     * @return list<Ptk>
     */
    public function guruBerjadwal(string $tanggal): array
    {
        $guru = [];

        foreach ($this->blok($this->jadwalPelajaran->untuk($tanggal)) as $blok) {
            foreach ($blok->guru as $satu) {
                $guru[(int) $satu->getKey()] = $satu;
            }
        }

        return self::urutNama(array_values($guru));
    }

    /**
     * Blok terjadwal $asal pada tanggal itu yang masih bisa diserahkan
     * kepada guru pengganti: belum berjurnal, belum punya pengganti, dan
     * bukan blok yang $asal sendiri gantikan.
     *
     * @return list<BlokPertemuan>
     */
    public function blokBisaDigantikan(Ptk $asal, string $tanggal): array
    {
        return array_values(array_filter(
            $this->pada($asal, $tanggal)->blok,
            fn (BlokPertemuan $blok): bool => $blok->jurnal === null && $blok->penggantian === null,
        ));
    }

    /**
     * Guru yang boleh ditunjuk menggantikan blok ini, urut nama: guru
     * aktif yang bukan guru blok itu dan tidak sedang mengajar di jam itu
     * (guruSibuk).
     *
     * @return list<Ptk>
     */
    public function calonPengganti(BlokPertemuan $blok): array
    {
        $tidakBoleh = [
            ...array_map(fn (Ptk $guru): int => (int) $guru->getKey(), $blok->guru),
            ...$this->guruSibuk($blok->tanggal, $blok->jamMulaiKe, $blok->jamSelesaiKe),
        ];

        return self::urutNama(Ptk::query()
            ->with('user')
            ->where('jenis_ptk', JenisPtk::Guru)
            ->where('status', StatusPtk::Aktif)
            ->whereKeyNot($tidakBoleh)
            ->get()
            ->all());
    }

    /**
     * Id guru yang mengajar pada tanggal itu di salah satu jam ke-
     * $jamMulaiKe sampai $jamSelesaiKe: menurut roster, sebagai guru
     * pengganti, atau di luar jadwal (jurnal tukar).
     *
     * @return list<int>
     */
    public function guruSibuk(string $tanggal, int $jamMulaiKe, int $jamSelesaiKe): array
    {
        $id = [];

        foreach ($this->jadwalPelajaran->untuk($tanggal) as $kejadian) {
            if ($kejadian->ptk !== null && $kejadian->jamKe >= $jamMulaiKe && $kejadian->jamKe <= $jamSelesaiKe) {
                $id[] = (int) $kejadian->ptk->getKey();
            }
        }

        $bertumpang = fn (Builder $query): Builder => $query->where('tanggal', $tanggal)->where('jam_mulai_ke', '<=', $jamSelesaiKe)->where('jam_selesai_ke', '>=', $jamMulaiKe);
        $id = [
            ...$id,
            ...PenggantianGuru::query()->tap($bertumpang)->pluck('ptk_pengganti_id')->map(fn (mixed $satu): int => (int) $satu)->all(),
            ...PertemuanKelas::query()->tap($bertumpang)->where('jenis', JenisPertemuan::Tukar)->pluck('ptk_id')->map(fn (mixed $satu): int => (int) $satu)->all(),
        ];

        return array_values(array_unique($id));
    }

    /**
     * Kelas yang boleh dipilih guru untuk mengajar di luar jadwal: rombel
     * dan mapel penugasannya, lalu kelompoknya, di semester aktif, sebagai
     * kunci sasaran ("r12-m5" atau "k4") => label.
     *
     * @return array<string, string>
     */
    public function pilihanSasaranTukar(Ptk $ptk): array
    {
        $pilihan = [];

        foreach ($this->penugasanGuru->penugasanSemesterAktif($ptk) as $penugasan) {
            $pilihan['r'.$penugasan->rombel_id.'-m'.$penugasan->mata_pelajaran_id] = "{$penugasan->rombel->nama} · {$penugasan->mataPelajaran->nama}";
        }

        foreach ($this->penugasanGuru->kelompokSemesterAktif($ptk) as $kelompok) {
            $pilihan['k'.$kelompok->getKey()] = "Kelompok {$kelompok->nama} · {$kelompok->mataPelajaran->nama}";
        }

        return $pilihan;
    }

    /**
     * Jam pelajaran hari ini yang bisa dipakai guru ini untuk mengajar di
     * luar jadwal: jam ke- yang tidak bertabrakan dengan bloknya yang lain
     * (blok yang ia serahkan kepada pengganti tidak dihitung), sebagai
     * jam ke- => "Jam ke-4 · 09.15–10.00".
     *
     * @return array<int, string>
     */
    public function pilihanJamTukar(Ptk $ptk): array
    {
        $hari = $this->jamPelajaran->hariIni();
        $terpakai = array_filter($this->pada($ptk, $hari->tanggal)->blok, fn (BlokPertemuan $blok): bool => ! $blok->digantikanBagi($ptk));
        $pilihan = [];

        foreach ($hari->slot as $slot) {
            if ($slot->jenis !== JenisSlotJam::Pelajaran || $slot->jamKe === null) {
                continue;
            }

            foreach ($terpakai as $blok) {
                if ($blok->jamMulaiKe <= $slot->jamKe && $slot->jamKe <= $blok->jamSelesaiKe) {
                    continue 2;
                }
            }

            $pilihan[$slot->jamKe] = 'Jam ke-'.$slot->jamKe.' · '.str_replace(':', '.', $slot->mulai).'–'.str_replace(':', '.', $slot->selesai);
        }

        return $pilihan;
    }

    /**
     * Jam asli yang boleh ditukar ke hari ini untuk sasaran itu: blok
     * terjadwal guru ini (tidak sedang digantikan) paling jauh
     * BATAS_HARI_TUKAR hari sebelum atau sesudah hari ini yang boleh
     * menjadi jam asli (bolehJadiJamAsli). Urut tanggal lalu jam.
     *
     * Jadwal, penunjukan pengganti, dan jurnal sasaran itu masing-masing
     * dibaca sekali untuk seluruh rentang, jadi jumlah query tidak
     * bertambah per tanggal.
     *
     * @return list<BlokPertemuan>
     */
    public function calonJamAsli(Ptk $ptk, string $sasaran): array
    {
        $hariIni = CarbonImmutable::parse($this->waktuSekolah->hariIni());
        $dari = $hariIni->subDays(self::BATAS_HARI_TUKAR)->toDateString();
        $sampai = $hariIni->addDays(self::BATAS_HARI_TUKAR)->toDateString();
        $perTanggal = [];

        foreach ($this->jadwalPelajaran->antara($dari, $sampai) as $kejadian) {
            $sasaranKejadian = $kejadian->kelompok !== null
                ? 'k'.$kejadian->kelompok->getKey()
                : 'r'.$kejadian->rombel?->getKey().'-m'.$kejadian->mataPelajaran->getKey();

            if ($sasaranKejadian === $sasaran) {
                $perTanggal[$kejadian->tanggal][] = $kejadian;
            }
        }

        if ($perTanggal === []) {
            return [];
        }

        $penggantian = PenggantianGuru::query()
            ->with(['ptkAsal.user', 'ptkPengganti.user'])
            ->whereBetween('tanggal', [$dari, $sampai])
            ->get()
            ->mapWithKeys(fn (PenggantianGuru $satu): array => [$satu->tanggal->toDateString().'|'.self::kunciPenggantian($satu) => $satu])
            ->all();
        $contoh = $perTanggal[array_key_first($perTanggal)][0];
        $jurnal = PertemuanKelas::query()
            ->with('ditukarKe')
            ->whereBetween('tanggal', [$dari, $sampai])
            ->where(fn (Builder $query): Builder => $contoh->kelompok !== null
                ? $query->where('kelompok_mapel_pilihan_id', $contoh->kelompok->getKey())
                : $query->where('rombel_id', $contoh->rombel?->getKey())->where('mata_pelajaran_id', $contoh->mataPelajaran->getKey()))
            ->get()
            ->mapWithKeys(fn (PertemuanKelas $satu): array => [$satu->tanggal->toDateString().'|'.self::kunciJurnal($satu) => $satu])
            ->all();
        ksort($perTanggal);
        $calon = [];

        foreach ($perTanggal as $tanggal => $kejadian) {
            foreach ($this->blok($kejadian) as $satu) {
                $kunci = $tanggal.'|'.$satu->kunci();
                $blok = $satu->denganPenggantian($penggantian[$kunci] ?? null)->denganJurnal($jurnal[$kunci] ?? null);

                if (self::bolehJadiJamAsli($blok, $ptk)) {
                    $calon[] = $blok;
                }
            }
        }

        return $calon;
    }

    /**
     * Jam asli bisa ditukar: blok terjadwal yang diajar guru ini sendiri
     * dan jurnalnya belum ada, tidak terlaksana, atau sudah ditutup tidak
     * terisi.
     */
    public static function bolehJadiJamAsli(BlokPertemuan $blok, Ptk $ptk): bool
    {
        return ! $blok->diLuarJadwal()
            && self::diajar($blok, (int) $ptk->getKey())
            && ! $blok->digantikanBagi($ptk)
            && ($blok->jurnal === null || in_array($blok->jurnal->status, [StatusPertemuan::TidakTerlaksana, StatusPertemuan::TidakTerisi], true));
    }

    /**
     * Kunci sasaran blok: "r12-m5" atau "k4" (kunci blok tanpa jam ke-).
     */
    public static function sasaranBlok(BlokPertemuan $blok): string
    {
        return $blok->kelompok !== null ? 'k'.$blok->kelompok->getKey() : 'r'.$blok->rombel?->getKey().'-m'.$blok->mataPelajaran->getKey();
    }

    /**
     * Blok mengajar di luar jadwal hari ini untuk sasaran guru ini
     * (pilihanSasaranTukar) di jam ke- $jamMulaiKe sampai $jamSelesaiKe,
     * atau null kalau sasarannya bukan miliknya atau jam itu bukan jam
     * pelajaran berurutan hari ini. Bentrokan tidak diperiksa di sini.
     */
    public function blokTukar(Ptk $ptk, string $sasaran, int $jamMulaiKe, int $jamSelesaiKe): ?BlokPertemuan
    {
        $hari = $this->jamPelajaran->hariIni();
        $slot = array_values(array_filter($hari->slot, fn (SlotJamPelajaran $satu): bool => $satu->jenis === JenisSlotJam::Pelajaran && $satu->jamKe >= $jamMulaiKe && $satu->jamKe <= $jamSelesaiKe));

        if ($jamMulaiKe > $jamSelesaiKe || count($slot) !== $jamSelesaiKe - $jamMulaiKe + 1) {
            return null;
        }

        $penugasan = $this->penugasanGuru->penugasanSemesterAktif($ptk)->first(fn (PenugasanMengajar $satu): bool => 'r'.$satu->rombel_id.'-m'.$satu->mata_pelajaran_id === $sasaran);
        $kelompok = $this->penugasanGuru->kelompokSemesterAktif($ptk)->first(fn (KelompokMapelPilihan $satu): bool => 'k'.$satu->getKey() === $sasaran);

        if ($penugasan === null && $kelompok === null) {
            return null;
        }

        $pertama = $slot[0];
        $terakhir = $slot[count($slot) - 1];

        return new BlokPertemuan(
            tanggal: $hari->tanggal,
            jamMulaiKe: $jamMulaiKe,
            jamSelesaiKe: $jamSelesaiKe,
            mulai: $pertama->mulai,
            selesai: $terakhir->selesai,
            mulaiPada: $pertama->mulaiPada,
            selesaiPada: $terakhir->selesaiPada,
            mataPelajaran: $kelompok !== null ? $kelompok->mataPelajaran : $penugasan->mataPelajaran,
            rombel: $kelompok !== null ? null : $penugasan->rombel,
            kelompok: $kelompok,
            guru: [$ptk],
            penugasan: $penugasan !== null ? [$penugasan] : [],
        );
    }

    /**
     * Jurnal tukar guru ini pada tanggal itu sebagai blok, masing-masing
     * dengan jurnalnya.
     *
     * @return list<BlokPertemuan>
     */
    private function blokDiLuarJadwal(Ptk $ptk, string $tanggal): array
    {
        return PertemuanKelas::query()
            ->with(['rombel', 'kelompokMapelPilihan', 'mataPelajaran', 'penugasanMengajar'])
            ->where('tanggal', $tanggal)
            ->where('jenis', JenisPertemuan::Tukar)
            ->where('ptk_id', $ptk->getKey())
            ->get()
            ->map(fn (PertemuanKelas $jurnal): BlokPertemuan => new BlokPertemuan(
                tanggal: $tanggal,
                jamMulaiKe: $jurnal->jam_mulai_ke,
                jamSelesaiKe: $jurnal->jam_selesai_ke,
                mulai: substr($jurnal->mulai, 0, 5),
                selesai: substr($jurnal->selesai, 0, 5),
                mulaiPada: $this->waktuSekolah->pada($tanggal, $jurnal->mulai),
                selesaiPada: $this->waktuSekolah->pada($tanggal, $jurnal->selesai),
                mataPelajaran: $jurnal->mataPelajaran,
                rombel: $jurnal->rombel,
                kelompok: $jurnal->kelompokMapelPilihan,
                guru: [$ptk],
                penugasan: $jurnal->penugasanMengajar !== null ? [$jurnal->penugasanMengajar] : [],
                jurnal: $jurnal,
            ))
            ->all();
    }

    /**
     * Penunjukan pengganti tanggal itu, per kunci blok.
     *
     * @return array<string, PenggantianGuru>
     */
    private function penggantian(string $tanggal): array
    {
        return PenggantianGuru::query()
            ->with(['ptkAsal.user', 'ptkPengganti.user'])
            ->where('tanggal', $tanggal)
            ->get()
            ->mapWithKeys(fn (PenggantianGuru $satu): array => [self::kunciPenggantian($satu) => $satu])
            ->all();
    }

    /**
     * Kunci blok sebuah penunjukan pengganti, sama dengan
     * BlokPertemuan::kunci.
     */
    private static function kunciPenggantian(PenggantianGuru $penggantian): string
    {
        return ($penggantian->kelompok_mapel_pilihan_id !== null
            ? 'k'.$penggantian->kelompok_mapel_pilihan_id
            : 'r'.$penggantian->rombel_id.'-m'.$penggantian->mata_pelajaran_id).'-j'.$penggantian->jam_mulai_ke;
    }

    private static function diajar(BlokPertemuan $blok, int $ptkId): bool
    {
        return in_array($ptkId, array_map(fn (Ptk $guru): int => (int) $guru->getKey(), $blok->guru), true);
    }

    /**
     * @param  list<Ptk>  $guru
     * @return list<Ptk>
     */
    private static function urutNama(array $guru): array
    {
        usort($guru, fn (Ptk $a, Ptk $b): int => strcasecmp($a->user->name, $b->user->name));

        return $guru;
    }

    /**
     * Peserta sebuah blok, dengan yang bertanda lebih dulu lalu urut nama:
     * - siswa yang sudah tercatat di jurnalnya, dengan rombel dan status yang
     *   tersimpan, juga kalau ia sudah pindah rombel atau keluar;
     * - ditambah siswa aktif yang sekarang menjadi anggota rombel
     *   (RombelSiswa) atau kelompoknya (PenugasanGuru), dengan rombelnya di
     *   tahun ajaran blok itu dan status awal dari penandanya (hadir kalau
     *   tanpa penanda). Anggota kelompok tanpa rombel di tahun ajaran itu
     *   dilewati.
     * Penanda dibaca dari presensi gerbang pada tanggal blok
     * (PresensiGerbang::statusSiswaPada): sakit, izin, atau dispensasi; belum masuk
     * gerbang kalau tidak ada catatan atau catatannya alpa; tanpa penanda
     * kalau hadir atau bolos (sudah sempat masuk). Siswa yang diskors pada
     * tanggal blok (SkorsingPresensi, dibaca dengan kunci bersama) selalu
     * bertanda skorsing dengan status skorsing, apa pun catatan gerbangnya;
     * baris tersimpan berstatus skorsing yang skorsingnya sudah dibatalkan
     * kembali ke status awal dari gerbang.
     *
     * Kehadiran yang tersimpan dibaca dari relasi kehadiran jurnalnya kalau
     * sudah dimuat (JurnalMengajarService memuatnya dengan kunci), kalau
     * belum dibaca polos.
     *
     * @return list<PesertaPertemuan>
     */
    public function peserta(BlokPertemuan $blok): array
    {
        $tersimpan = $blok->jurnal === null ? new EloquentCollection : $blok->jurnal->kehadiran;
        $tersimpan->loadMissing(['siswa.user', 'rombel']);
        $sudahAda = $tersimpan->pluck('siswa_id')->map(fn (mixed $id): int => (int) $id)->all();
        $baru = array_values(array_filter($this->anggota($blok), fn (array $satu): bool => ! in_array((int) $satu[0]->getKey(), $sudahAda, true)));
        $semuaId = [...$sudahAda, ...array_map(fn (array $satu): int => (int) $satu[0]->getKey(), $baru)];
        $gerbang = $this->presensiGerbang->statusSiswaPada($blok->tanggal, $semuaId);
        $diskors = $this->skorsingPresensi->siswaDiskorsPada($blok->tanggal, $semuaId);
        $adaGerbang = $this->jadwalPresensi->untuk(KelompokPresensi::Siswa, $blok->tanggal)->hariSekolah();
        $peserta = [];

        foreach ($tersimpan as $baris) {
            $penanda = in_array((int) $baris->siswa_id, $diskors, true) ? PenandaKehadiran::Skorsing : $this->penanda($gerbang[$baris->siswa_id] ?? null, $adaGerbang);
            $status = match (true) {
                $penanda === PenandaKehadiran::Skorsing => StatusKehadiranKelas::Skorsing,
                $baris->status === StatusKehadiranKelas::Skorsing => $penanda?->statusAwal() ?? StatusKehadiranKelas::Hadir,
                default => $baris->status,
            };
            $peserta[] = new PesertaPertemuan($baris->siswa, $baris->rombel, $status, $penanda);
        }

        foreach ($baru as [$siswa, $rombel]) {
            $penanda = in_array((int) $siswa->getKey(), $diskors, true) ? PenandaKehadiran::Skorsing : $this->penanda($gerbang[(int) $siswa->getKey()] ?? null, $adaGerbang);
            $peserta[] = new PesertaPertemuan($siswa, $rombel, $penanda?->statusAwal() ?? StatusKehadiranKelas::Hadir, $penanda);
        }

        usort($peserta, fn (PesertaPertemuan $a, PesertaPertemuan $b): int => [$a->penanda === null, mb_strtolower($a->siswa->user->name)] <=> [$b->penanda === null, mb_strtolower($b->siswa->user->name)]);

        return $peserta;
    }

    /**
     * Anggota aktif sasaran blok sekarang, dengan rombelnya.
     *
     * @return list<array{Siswa, Rombel}>
     */
    private function anggota(BlokPertemuan $blok): array
    {
        if ($blok->kelompok === null) {
            $rombel = $blok->rombel;

            return $rombel === null ? [] : $this->rombelSiswa->anggota($rombel)
                ->filter(fn (Siswa $siswa): bool => $siswa->status === StatusSiswa::Aktif)
                ->map(fn (Siswa $siswa): array => [$siswa, $rombel])
                ->values()
                ->all();
        }

        $id = $this->penugasanGuru->anggotaKelompok($blok->kelompok)
            ->filter(fn (Siswa $siswa): bool => $siswa->status === StatusSiswa::Aktif)
            ->modelKeys();
        $tahunAjaranId = (int) Semester::query()->whereKey($blok->kelompok->semester_id)->value('tahun_ajaran_id');
        $anggota = [];

        foreach ($this->rombelSiswa->denganRombelDi(Siswa::query()->with('user')->whereKey($id), $tahunAjaranId)->get() as $siswa) {
            $rombel = $this->rombelSiswa->rombelTermuatDi($siswa, $tahunAjaranId);

            if ($rombel !== null) {
                $anggota[] = [$siswa, $rombel];
            }
        }

        return $anggota;
    }

    /**
     * Penanda peserta dari status gerbangnya. Belum masuk gerbang hanya
     * pada hari yang punya jadwal gerbang siswa ($adaGerbang,
     * JadwalPresensi); hari tanpa jadwal gerbang (misalnya Sabtu yang tetap
     * belajar) tidak menandai siapa pun belum masuk.
     *
     * @param  array{status: StatusPresensi, jam_masuk: string|null}|null  $gerbang
     */
    private function penanda(?array $gerbang, bool $adaGerbang): ?PenandaKehadiran
    {
        return match ($gerbang['status'] ?? null) {
            StatusPresensi::Sakit => PenandaKehadiran::Sakit,
            StatusPresensi::Izin => PenandaKehadiran::Izin,
            StatusPresensi::Dispensasi => PenandaKehadiran::Dispensasi,
            StatusPresensi::Hadir, StatusPresensi::Bolos => null,
            default => $adaGerbang ? PenandaKehadiran::BelumMasukGerbang : null,
        };
    }

    /**
     * Jurnal tanggal itu untuk blok-blok ini, per kunci blok, dalam satu
     * query.
     *
     * @param  list<BlokPertemuan>  $blok
     * @return array<string, PertemuanKelas>
     */
    private function jurnal(string $tanggal, array $blok): array
    {
        if ($blok === []) {
            return [];
        }

        $rombelId = array_values(array_filter(array_map(fn (BlokPertemuan $satu): mixed => $satu->kelompok === null ? $satu->rombel?->getKey() : null, $blok)));
        $kelompokId = array_values(array_filter(array_map(fn (BlokPertemuan $satu): mixed => $satu->kelompok?->getKey(), $blok)));

        return PertemuanKelas::query()
            ->with('ditukarKe')
            ->where('tanggal', $tanggal)
            ->where(fn (Builder $query): Builder => $query->whereIn('rombel_id', $rombelId)->orWhereIn('kelompok_mapel_pilihan_id', $kelompokId))
            ->get()
            ->mapWithKeys(fn (PertemuanKelas $jurnal): array => [self::kunciJurnal($jurnal) => $jurnal])
            ->all();
    }

    /**
     * Kunci blok sebuah jurnal, sama dengan BlokPertemuan::kunci.
     */
    public static function kunciJurnal(PertemuanKelas $jurnal): string
    {
        return ($jurnal->kelompok_mapel_pilihan_id !== null
            ? 'k'.$jurnal->kelompok_mapel_pilihan_id
            : 'r'.$jurnal->rombel_id.'-m'.$jurnal->mata_pelajaran_id).'-j'.$jurnal->jam_mulai_ke;
    }

    /**
     * Semua blok dari pelajaran satu tanggal, urut jam ke- pertama lalu
     * labelnya.
     *
     * @param  list<KejadianPelajaran>  $kejadian
     * @return list<BlokPertemuan>
     */
    private function blok(array $kejadian): array
    {
        $perSasaran = [];

        foreach ($kejadian as $satu) {
            $sasaran = $satu->kelompok !== null
                ? 'k'.$satu->kelompok->getKey()
                : 'r'.$satu->rombel?->getKey().'-m'.$satu->mataPelajaran->getKey();
            $perSasaran[$sasaran][$satu->jamKe][] = $satu;
        }

        $hasil = [];

        foreach ($perSasaran as $perJam) {
            ksort($perJam);
            $deret = [];

            foreach ($perJam as $jamKe => $satuJam) {
                if ($deret !== [] && (array_key_last($deret) !== $jamKe - 1 || self::guruJam($deret[array_key_last($deret)]) !== self::guruJam($satuJam))) {
                    $hasil[] = $this->satuBlok($deret);
                    $deret = [];
                }

                $deret[$jamKe] = $satuJam;
            }

            $hasil[] = $this->satuBlok($deret);
        }

        usort($hasil, fn (BlokPertemuan $a, BlokPertemuan $b): int => [$a->jamMulaiKe, $a->label()] <=> [$b->jamMulaiKe, $b->label()]);

        return $hasil;
    }

    /**
     * Id guru satu jam ke-, urut, untuk membandingkan jam yang berurutan.
     *
     * @param  list<KejadianPelajaran>  $satuJam
     * @return list<int>
     */
    private static function guruJam(array $satuJam): array
    {
        $id = array_values(array_unique(array_map(fn (KejadianPelajaran $satu): int => (int) $satu->ptk?->getKey(), $satuJam)));
        sort($id);

        return $id;
    }

    /**
     * @param  non-empty-array<int, non-empty-list<KejadianPelajaran>>  $deret  jam ke- berurutan => pelajarannya
     */
    private function satuBlok(array $deret): BlokPertemuan
    {
        $semua = array_merge(...array_values($deret));
        $pertama = $deret[array_key_first($deret)][0];
        $terakhir = $deret[array_key_last($deret)][0];
        $guru = [];
        $penugasan = [];

        foreach ($semua as $satu) {
            if ($satu->ptk !== null) {
                $guru[$satu->ptk->getKey()] = $satu->ptk;
            }

            if ($satu->penugasan !== null) {
                $penugasan[$satu->penugasan->getKey()] = $satu->penugasan;
            }
        }

        usort($guru, fn (Ptk $a, Ptk $b): int => strcasecmp($a->user->name, $b->user->name));
        ksort($penugasan);

        return new BlokPertemuan(
            tanggal: $pertama->tanggal,
            jamMulaiKe: $pertama->jamKe,
            jamSelesaiKe: $terakhir->jamKe,
            mulai: $pertama->mulai,
            selesai: $terakhir->selesai,
            mulaiPada: $pertama->mulaiPada,
            selesaiPada: $terakhir->selesaiPada,
            mataPelajaran: $pertama->mataPelajaran,
            rombel: $pertama->kelompok === null ? $pertama->rombel : null,
            kelompok: $pertama->kelompok,
            guru: $guru,
            penugasan: array_values($penugasan),
        );
    }

    /**
     * @param  list<BlokPertemuan>  $blok
     */
    private function sekarang(array $blok): ?int
    {
        if ($blok === []) {
            return null;
        }

        $sekarang = $this->waktuSekolah->sekarang();

        foreach ($blok as $urutan => $satu) {
            if ($satu->mulaiPada <= $sekarang && $sekarang < $satu->selesaiPada) {
                return $urutan;
            }
        }

        foreach ($blok as $urutan => $satu) {
            if ($satu->mulaiPada > $sekarang) {
                return $urutan;
            }
        }

        return array_key_last($blok);
    }
}
