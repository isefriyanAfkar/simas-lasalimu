<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusKehadiranKelas;
use App\Domains\Attendance\Enums\StatusPertemuan;
use App\Domains\Attendance\Models\KehadiranKelas;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Pembaca rekap presensi kelas dan jurnal mengajar untuk halaman Rekap
 * panel guru. Hanya membaca, tanpa kunci, dengan jumlah query yang tetap
 * berapa pun banyaknya rombel, siswa, atau tanggal. Siapa boleh melihat
 * apa diputuskan RekapPresensiKelasPolicy, bukan di sini.
 *
 * - Kehadiran dihitung untuk rombel yang tersimpan di baris kehadiran_kelas
 *   (rombel siswa saat pertemuan dicatat), jadi siswa yang pindah rombel
 *   tetap terhitung di rombel lama, dan pertemuan kelompok mapel pilihan
 *   terhitung di rombel asal setiap siswa. Peserta tidak dihitung ulang
 *   dari jadwal. Satu pertemuan (satu blok jam ke-, berapa pun panjangnya)
 *   dihitung satu.
 * - "Tidak hadir" adalah kehadiran yang tanggalnya belum ditutup; sesudah
 *   penutupan harian ia menjadi alpa atau bolos.
 * - Jam tidak terisi per guru dihitung dari jadwal (PertemuanGuru::
 *   blokTerjadwalAntara), bukan dari pertemuan_kelas.ptk_id: setiap blok
 *   tidak terisi dihitung untuk SEMUA guru blok itu menurut jadwal, jadi
 *   team teaching terhitung bagi setiap gurunya walaupun ptk_id hanya
 *   menyimpan guru pertama. Blok yang punya guru pengganti dihitung hanya
 *   untuk guru penggantinya.
 * - Rentang: ringkasan (per siswa, per rombel, jam tidak terisi per guru)
 *   paling panjang BATAS_HARI_RINGKASAN hari, cukup untuk satu semester;
 *   daftar rinci (pertemuan, alpa dan bolos per tanggal) paling panjang
 *   BATAS_HARI_RINCI hari.
 * - Kehadiran harian gerbang satu semester per siswa dibaca lewat
 *   PresensiGerbang::rekapPerOrang, untuk wali kelas mengisi rapor.
 */
class RekapPresensiKelas
{
    public const int BATAS_HARI_RINCI = 62;

    public const int BATAS_HARI_RINGKASAN = 186;

    private const string PESAN_RINCI = 'Daftar rinci paling panjang '.self::BATAS_HARI_RINCI.' hari. Persempit rentang tanggalnya.';

    public function __construct(
        private PertemuanGuru $pertemuanGuru,
        private PresensiGerbang $presensiGerbang,
        private PeriodeAkademik $periodeAkademik,
        private WaktuSekolah $waktuSekolah,
    ) {}

    /**
     * Jumlah kehadiran per siswa rombel itu, urut nama.
     *
     * @return list<array{siswa_id: int, nama: string, hadir: int, sakit: int, izin: int, dispensasi: int, tidak_hadir: int, alpa: int, bolos: int, skorsing: int}>
     *
     * @throws ValidationException
     */
    public function perSiswa(Rombel $rombel, string $dari, string $sampai): array
    {
        $this->periksaRentang($dari, $sampai, self::BATAS_HARI_RINGKASAN, 'Ringkasan paling panjang '.self::BATAS_HARI_RINGKASAN.' hari (satu semester). Persempit rentang tanggalnya.');
        $jumlah = $this->jumlah($this->kehadiranAntara($dari, $sampai)->where('kehadiran_kelas.rombel_id', $rombel->getKey()), 'kehadiran_kelas.siswa_id');
        $nama = Siswa::query()->with('user')->whereKey($jumlah->keys()->all())->get()->mapWithKeys(fn (Siswa $siswa): array => [(int) $siswa->getKey() => $siswa->user->name]);

        return $jumlah
            ->map(fn (array $baris, int $id): array => ['siswa_id' => $id, 'nama' => (string) ($nama[$id] ?? '—'), ...$baris])
            ->sortBy('nama', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    /**
     * Jumlah kehadiran per rombel, urut tampilan rombel. Rombel tanpa
     * kehadiran di rentang itu tidak muncul.
     *
     * @return list<array{rombel_id: int, rombel: string, hadir: int, sakit: int, izin: int, dispensasi: int, tidak_hadir: int, alpa: int, bolos: int, skorsing: int}>
     *
     * @throws ValidationException
     */
    public function perRombel(string $dari, string $sampai): array
    {
        $this->periksaRentang($dari, $sampai, self::BATAS_HARI_RINGKASAN, 'Ringkasan paling panjang '.self::BATAS_HARI_RINGKASAN.' hari (satu semester). Persempit rentang tanggalnya.');
        $jumlah = $this->jumlah($this->kehadiranAntara($dari, $sampai), 'kehadiran_kelas.rombel_id');

        return Rombel::query()
            ->whereKey($jumlah->keys()->all())
            ->urutanTampilan()
            ->get()
            ->map(fn (Rombel $rombel): array => ['rombel_id' => (int) $rombel->getKey(), 'rombel' => $rombel->nama, ...$jumlah[(int) $rombel->getKey()]])
            ->values()
            ->all();
    }

    /**
     * Pertemuan yang menyangkut rombel itu (pelajaran rombelnya, dan
     * pertemuan kelompok yang kehadirannya memuat siswa rombel itu), urut
     * tanggal lalu jam. Jam kelompok yang tidak terisi tidak punya
     * kehadiran, jadi tidak muncul di daftar rombel.
     * keterangan berisi tujuan tukar untuk jam asli yang ditukar, dan alasan
     * untuk yang tidak terlaksana atau tidak terisi.
     *
     * @return list<array{tanggal: string, jam: string, mapel: string, guru: string, status: string, keterangan: ?string}>
     *
     * @throws ValidationException
     */
    public function pertemuanRombel(Rombel $rombel, string $dari, string $sampai): array
    {
        $this->periksaRentang($dari, $sampai, self::BATAS_HARI_RINCI, self::PESAN_RINCI);
        $rombelId = $rombel->getKey();

        return PertemuanKelas::query()
            ->with(['mataPelajaran', 'ptk.user', 'ditukarKe'])
            ->whereBetween('tanggal', [$dari, $sampai])
            ->where(fn (Builder $query): Builder => $query
                ->where('rombel_id', $rombelId)
                ->orWhere(fn (Builder $kelompok): Builder => $kelompok
                    ->whereNotNull('kelompok_mapel_pilihan_id')
                    ->whereHas('kehadiran', fn (Builder $kehadiran): Builder => $kehadiran->where('rombel_id', $rombelId))))
            ->orderBy('tanggal')
            ->orderBy('jam_mulai_ke')
            ->orderBy('id')
            ->get()
            ->map(fn (PertemuanKelas $jurnal): array => [
                'tanggal' => $jurnal->tanggal->toDateString(),
                'jam' => $jurnal->jam(),
                'mapel' => $jurnal->mataPelajaran->nama,
                'guru' => $jurnal->ptk->nama_lengkap,
                'status' => $jurnal->status->label(),
                'keterangan' => self::keterangan($jurnal),
            ])
            ->all();
    }

    /**
     * Setiap alpa dan bolos, untuk satu rombel atau semua, urut tanggal,
     * jam, lalu nama.
     *
     * @return list<array{tanggal: string, jam: string, nama: string, rombel: string, mapel: string, status: string}>
     *
     * @throws ValidationException
     */
    public function alpaBolos(string $dari, string $sampai, ?Rombel $rombel = null): array
    {
        $this->periksaRentang($dari, $sampai, self::BATAS_HARI_RINCI, self::PESAN_RINCI);

        $baris = $this->kehadiranAntara($dari, $sampai)
            ->with(['siswa.user', 'rombel', 'pertemuan.mataPelajaran'])
            ->whereIn('kehadiran_kelas.status', [StatusKehadiranKelas::Alpa->value, StatusKehadiranKelas::Bolos->value])
            ->when($rombel !== null, fn (Builder $query): Builder => $query->where('kehadiran_kelas.rombel_id', $rombel?->getKey()))
            ->select('kehadiran_kelas.*')
            ->get()
            ->map(fn (KehadiranKelas $kehadiran): array => [
                'tanggal' => $kehadiran->pertemuan->tanggal->toDateString(),
                'jam' => $kehadiran->pertemuan->jam(),
                'nama' => $kehadiran->siswa->user->name,
                'rombel' => $kehadiran->rombel->nama,
                'mapel' => $kehadiran->pertemuan->mataPelajaran->nama,
                'status' => $kehadiran->status->label(),
                'urutan' => [$kehadiran->pertemuan->tanggal->toDateString(), $kehadiran->pertemuan->jam_mulai_ke, mb_strtolower($kehadiran->siswa->user->name)],
            ])
            ->all();

        usort($baris, fn (array $a, array $b): int => $a['urutan'] <=> $b['urutan']);

        return array_map(function (array $satu): array {
            unset($satu['urutan']);

            return $satu;
        }, $baris);
    }

    /**
     * Jumlah blok dan jam tidak terisi per guru menurut jadwal, urut nama.
     *
     * @return list<array{ptk_id: int, nama: string, blok: int, jam: int}>
     *
     * @throws ValidationException
     */
    public function jamTidakTerisiPerGuru(string $dari, string $sampai): array
    {
        $this->periksaRentang($dari, $sampai, self::BATAS_HARI_RINGKASAN, 'Ringkasan paling panjang '.self::BATAS_HARI_RINGKASAN.' hari (satu semester). Persempit rentang tanggalnya.');
        $perGuru = [];

        foreach ($this->pertemuanGuru->blokTerjadwalAntara($dari, $sampai) as $blok) {
            if ($blok->jurnal?->status !== StatusPertemuan::TidakTerisi) {
                continue;
            }

            $guru = $blok->penggantian !== null ? [$blok->penggantian->ptkPengganti] : $blok->guru;

            foreach ($guru as $ptk) {
                $id = (int) $ptk->getKey();
                $perGuru[$id] ??= ['ptk_id' => $id, 'nama' => $ptk->nama_lengkap, 'blok' => 0, 'jam' => 0];
                $perGuru[$id]['blok']++;
                $perGuru[$id]['jam'] += $blok->jamSelesaiKe - $blok->jamMulaiKe + 1;
            }
        }

        $hasil = array_values($perGuru);
        usort($hasil, fn (array $a, array $b): int => strcasecmp($a['nama'], $b['nama']));

        return $hasil;
    }

    /**
     * Kehadiran harian gerbang per siswa rombel itu selama semester aktif
     * sampai hari ini: sakit, izin, alpa, dan bolos (masuk lalu pergi),
     * untuk rapor; wali kelas yang memutuskan bagaimana bolos dihitung di
     * rapor, serta hari skorsingnya (kolom skorsing; hari itu tidak ikut
     * kolom lain). Kosong tanpa semester aktif. Siswa tanpa catatan gerbang
     * dan tanpa hari skorsing tidak muncul.
     *
     * @return list<array{siswa_id: int, nama: string, sakit: int, izin: int, alpa: int, bolos: int, skorsing: int}>
     */
    public function gerbangSemester(Rombel $rombel): array
    {
        $semester = $this->periodeAkademik->semesterAktif();

        if ($semester === null) {
            return [];
        }

        $dari = $semester->tanggal_mulai->toDateString();
        $sampai = min($this->waktuSekolah->hariIni(), $semester->tanggal_selesai->toDateString());

        if ($sampai < $dari) {
            return [];
        }

        return array_map(fn (array $baris): array => [
            'siswa_id' => $baris['id'],
            'nama' => $baris['nama'],
            'sakit' => $baris['sakit'],
            'izin' => $baris['izin'],
            'alpa' => $baris['alpa'],
            'bolos' => $baris['bolos'],
            'skorsing' => $baris['skorsing'],
        ], $this->presensiGerbang->rekapPerOrang(KelompokPresensi::Siswa, $dari, $sampai, (int) $rombel->getKey()));
    }

    /**
     * Bolos seorang siswa pada satu tanggal: jumlah pertemuan (baris
     * kehadiran_kelas) yang berstatus bolos, dan rombel yang tersimpan di
     * baris itu (rombel saat kejadian). Jumlah 0 dan rombel_id null kalau
     * tidak ada. Baca polos, tanpa kunci.
     *
     * @return array{jumlah_blok: int, rombel_id: int|null}
     */
    public function bolosSiswaPada(string $tanggal, int $siswaId): array
    {
        $baris = $this->kehadiranAntara($tanggal, $tanggal)
            ->where('kehadiran_kelas.siswa_id', $siswaId)
            ->where('kehadiran_kelas.status', StatusKehadiranKelas::Bolos->value)
            ->selectRaw('count(*) as jumlah, min(kehadiran_kelas.rombel_id) as rombel_id')
            ->toBase()
            ->first();

        $jumlah = (int) ($baris->jumlah ?? 0);

        return ['jumlah_blok' => $jumlah, 'rombel_id' => $jumlah === 0 ? null : (int) $baris->rombel_id];
    }

    /**
     * Siswa yang punya kehadiran kelas berstatus bolos pada satu tanggal,
     * urut siswa_id. Baca polos, tanpa kunci.
     *
     * @return list<int>
     */
    public function siswaBolosPada(string $tanggal): array
    {
        return $this->kehadiranAntara($tanggal, $tanggal)
            ->where('kehadiran_kelas.status', StatusKehadiranKelas::Bolos->value)
            ->distinct()
            ->orderBy('kehadiran_kelas.siswa_id')
            ->pluck('kehadiran_kelas.siswa_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * Rombel seorang siswa pada satu tanggal menurut kehadiran kelas
     * (status apa pun), atau null kalau tidak ada baris hari itu. Baca polos.
     */
    public function rombelSiswaPada(string $tanggal, int $siswaId): ?int
    {
        $rombelId = $this->kehadiranAntara($tanggal, $tanggal)
            ->where('kehadiran_kelas.siswa_id', $siswaId)
            ->min('kehadiran_kelas.rombel_id');

        return $rombelId === null ? null : (int) $rombelId;
    }

    /**
     * Keterangan sebuah pertemuan di daftar: tujuan tukar untuk jam asli
     * yang ditukar, alasan (dengan keterangannya) untuk yang tidak
     * terlaksana atau tidak terisi, atau "Belum ada alasan" untuk jam tidak
     * terisi yang alasannya belum diisi piket.
     */
    private static function keterangan(PertemuanKelas $jurnal): ?string
    {
        if ($jurnal->status === StatusPertemuan::Ditukar) {
            $ke = $jurnal->ditukarKe;

            return $ke === null ? null : 'Ditukar ke '.$ke->tanggal->locale('id')->translatedFormat('l, j F Y').' jam ke-'.$ke->jam_mulai_ke;
        }

        if ($jurnal->alasan !== null) {
            return $jurnal->alasan->label().($jurnal->keterangan_alasan !== null && $jurnal->keterangan_alasan !== '' ? ': '.$jurnal->keterangan_alasan : '');
        }

        return $jurnal->status === StatusPertemuan::TidakTerisi ? 'Belum ada alasan' : null;
    }

    /**
     * Kehadiran yang pertemuannya bertanggal $dari sampai $sampai.
     *
     * @return Builder<KehadiranKelas>
     */
    private function kehadiranAntara(string $dari, string $sampai): Builder
    {
        return KehadiranKelas::query()
            ->join('pertemuan_kelas', 'pertemuan_kelas.id', '=', 'kehadiran_kelas.pertemuan_kelas_id')
            ->whereBetween('pertemuan_kelas.tanggal', [$dari, $sampai]);
    }

    /**
     * Jumlah kehadiran per status, dikelompokkan menurut $kolom, dalam satu
     * query.
     *
     * @param  Builder<KehadiranKelas>  $query
     * @return Collection<int, array{hadir: int, sakit: int, izin: int, dispensasi: int, tidak_hadir: int, alpa: int, bolos: int, skorsing: int}>
     */
    private function jumlah(Builder $query, string $kolom): Collection
    {
        $status = [
            'hadir' => StatusKehadiranKelas::Hadir,
            'sakit' => StatusKehadiranKelas::Sakit,
            'izin' => StatusKehadiranKelas::Izin,
            'dispensasi' => StatusKehadiranKelas::Dispensasi,
            'tidak_hadir' => StatusKehadiranKelas::TidakHadir,
            'alpa' => StatusKehadiranKelas::Alpa,
            'bolos' => StatusKehadiranKelas::Bolos,
            'skorsing' => StatusKehadiranKelas::Skorsing,
        ];
        $query->selectRaw("{$kolom} as kunci")->groupBy($kolom);

        foreach ($status as $nama => $satu) {
            $query->selectRaw("sum(kehadiran_kelas.status = ?) as {$nama}", [$satu->value]);
        }

        return $query
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $baris): array => [(int) $baris->kunci => array_map(fn (string $nama): int => (int) $baris->{$nama}, array_combine(array_keys($status), array_keys($status)))]);
    }

    /**
     * Rentang tanggal sah (Y-m-d, akhir tidak sebelum awal) dan paling
     * panjang $batasHari hari, keduanya termasuk.
     *
     * @throws ValidationException
     */
    private function periksaRentang(string $dari, string $sampai, int $batasHari, string $pesanBatas): void
    {
        Validator::make(['dari' => $dari, 'sampai' => $sampai], [
            'dari' => ['required', 'date_format:Y-m-d'],
            'sampai' => ['required', 'date_format:Y-m-d'],
        ], [
            'date_format' => 'Tanggal tidak valid.',
            'required' => 'Tanggal tidak valid.',
        ])->validate();

        if ($sampai < $dari) {
            throw ValidationException::withMessages(['sampai' => 'Tanggal akhir tidak boleh sebelum tanggal awal.']);
        }

        if (CarbonImmutable::parse($dari)->diffInDays(CarbonImmutable::parse($sampai)) + 1 > $batasHari) {
            throw ValidationException::withMessages(['sampai' => $pesanBatas]);
        }
    }
}
