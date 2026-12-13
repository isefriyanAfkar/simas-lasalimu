<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\PenutupanPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;

/**
 * The one way to read gate attendance for reports: the daily report per
 * rombel and for staff, and the totals over a range of dates per person and
 * per rombel. Reads only, without locks, in a fixed number of queries
 * whatever the number of rombel or people.
 *
 * A record counts for the rombel stored on it (the student's rombel on that
 * day), so a student who moved keeps their past days in the old rombel.
 * Terlambat menghitung hari hadir yang punya menit terlambat. persen_hadir
 * adalah catatan yang dihitung hadir (StatusPresensi::dihitungHadir: hadir,
 * dinas luar, dispensasi) dibagi semua catatan, satu desimal; null (tampil
 * "—") bila tidak ada hari yang dihitung, misalnya siswa yang semua harinya
 * skorsing.
 *
 * Skorsing (kontrak SkorsingPresensi) dibaca tanpa kunci dan tidak pernah
 * disimpan sebagai status di presensi_harian. Catatan seorang siswa pada
 * hari skorsingnya (status apa pun, termasuk hadir dari kios) dikeluarkan
 * dari semua kolom status, dari pembilang, dan dari penyebut persen hadir;
 * hari itu muncul di kolom skorsing. Di rekap, kolom skorsing adalah banyak
 * hari sekolah (JadwalPresensi) skorsing aktif di dalam rentang rekap,
 * paling jauh sampai hari ini, dan siswa yang semua harinya diskors tanpa
 * catatan tetap muncul. Skorsing dihitung ke rombel yang tersimpan pada
 * skorsingnya (rombel_id dari kontrak, yaitu rombel saat dijatuhkan), bukan
 * penempatan sekarang.
 */
class PresensiGerbang
{
    public function __construct(
        private RombelSiswa $rombelSiswa,
        private WaktuSekolah $waktuSekolah,
        private SkorsingPresensi $skorsingPresensi,
        private JadwalPresensi $jadwalPresensi,
    ) {}

    /**
     * Each rombel on one date, with its students, the records per status,
     * those suspended (skorsing), and those without a record yet (belum).
     * - today (or later): the rombel of the active school year and their
     *   active students now (RombelSiswa), so belum shows who has not come
     * - a past date: only what was recorded, each record in the rombel
     *   stored on it; the students are those records and belum is 0. So a
     *   past day does not change with today's placements, and a day without
     *   school shows no rombel at all. Pengecualian: siswa yang diskors
     *   pada hari sekolah itu ikut dihitung, tanpa catatan pun
     * Siswa yang diskors dihitung di rombel yang tersimpan pada skorsingnya
     * (rombel saat dijatuhkan, untuk hari ini maupun hari lampau), tidak
     * masuk belum, dan catatannya hari itu tidak dihitung di kolom status
     * lain.
     *
     * @return list<array{rombel_id: int, rombel: string, siswa: int, hadir: int, terlambat: int, dispensasi: int, izin: int, sakit: int, alpa: int, bolos: int, skorsing: int, belum: int}>
     */
    public function harianPerRombel(string $tanggal): array
    {
        $lampau = $tanggal < $this->waktuSekolah->hariIni();
        $rombel = $lampau ? [] : $this->rombelSiswa->opsiRombelTahunAjaranAktif();
        $hariIniSekolah = ! $lampau || $this->jadwalPresensi->untuk(KelompokPresensi::Siswa, $tanggal)->hariSekolah();
        $skorsingAktif = collect($this->skorsingPresensi->rentang(null, $tanggal, $tanggal));
        $diskors = $skorsingAktif->pluck('siswa_id')->map(fn (mixed $id): int => (int) $id)->unique()->sort()->values()->all();
        $skorsing = $hariIniSekolah ? $skorsingAktif->countBy('rombel_id') : collect();
        $catatan = PresensiHarian::query()
            ->where('tanggal', $tanggal)
            ->where('kelompok', KelompokPresensi::Siswa->value)
            ->when($lampau, fn (Builder $query): Builder => $query->whereNotNull('rombel_id'), fn (Builder $query): Builder => $query->whereIn('rombel_id', array_keys($rombel)))
            ->when($diskors !== [], fn (Builder $query): Builder => $query->whereNotIn('siswa_id', $diskors))
            ->select('rombel_id', 'status')
            ->selectRaw('count(*) as jumlah, sum(menit_terlambat > 0) as terlambat')
            ->groupBy('rombel_id', 'status')
            ->toBase()
            ->get()
            ->groupBy('rombel_id');

        if ($lampau) {
            $rombel = Rombel::query()->whereKey($catatan->keys()->merge($skorsing->keys())->unique()->all())->urutanTampilan()->get()
                ->mapWithKeys(fn (Rombel $satu): array => [(int) $satu->getKey() => $satu->nama])
                ->all();
            $siswa = $catatan->map(fn (Collection $baris): int => (int) $baris->sum('jumlah'))->all();

            foreach ($skorsing as $id => $jumlahDiskors) {
                $siswa[$id] = ($siswa[$id] ?? 0) + $jumlahDiskors;
            }
        } else {
            $siswa = $this->rombelSiswa->penempatanSiswaAktifTahunAjaranAktif()
                ->when($diskors !== [], fn (Builder $query): Builder => $query->whereNotIn('penempatan_rombel.siswa_id', $diskors))
                ->toBase()
                ->pluck('rombel_id')
                ->countBy()
                ->all();

            foreach ($skorsing as $id => $jumlahDiskors) {
                $siswa[$id] = ($siswa[$id] ?? 0) + $jumlahDiskors;
            }
        }

        $hasil = [];

        foreach ($rombel as $id => $nama) {
            $perStatus = ($catatan[$id] ?? collect())->keyBy('status');
            $baris = ['rombel_id' => (int) $id, 'rombel' => $nama, 'siswa' => (int) ($siswa[$id] ?? 0)];
            $tercatat = 0;

            foreach (StatusPresensi::cases() as $status) {
                $baris[$status->value] = (int) ($perStatus[$status->value]->jumlah ?? 0);
                $tercatat += $baris[$status->value];

                if ($status === StatusPresensi::Hadir) {
                    $baris['terlambat'] = (int) ($perStatus[$status->value]->terlambat ?? 0);
                }
            }

            $baris['skorsing'] = (int) ($skorsing[$id] ?? 0);
            $baris['belum'] = max(0, $baris['siswa'] - $tercatat - $baris['skorsing']);
            $hasil[] = [
                'rombel_id' => $baris['rombel_id'], 'rombel' => $baris['rombel'], 'siswa' => $baris['siswa'],
                'hadir' => $baris['hadir'], 'terlambat' => $baris['terlambat'], 'dispensasi' => $baris['dispensasi'], 'izin' => $baris['izin'], 'sakit' => $baris['sakit'],
                'alpa' => $baris['alpa'], 'bolos' => $baris['bolos'], 'skorsing' => $baris['skorsing'], 'belum' => $baris['belum'],
            ];
        }

        return $hasil;
    }

    /**
     * Every active staff member on one date, by name, with their record
     * (status null while they have none).
     *
     * @return list<array{ptk_id: int, nama: string, status: string|null, jam_masuk: string|null, jam_pulang: string|null, menit_terlambat: int|null}>
     */
    public function harianPtk(string $tanggal): array
    {
        return Ptk::query()
            ->with('user')
            ->select('ptk.*', 'catatan.status as catatan_status', 'catatan.jam_masuk as catatan_masuk', 'catatan.jam_pulang as catatan_pulang', 'catatan.menit_terlambat as catatan_menit')
            ->join('users', 'users.id', '=', 'ptk.user_id')
            ->leftJoin('presensi_harian as catatan', fn (JoinClause $join): JoinClause => $join->on('catatan.ptk_id', '=', 'ptk.id')->where('catatan.tanggal', '=', $tanggal))
            ->where('ptk.status', StatusPtk::Aktif->value)
            ->orderBy('users.name')
            ->get()
            ->map(fn (Ptk $ptk): array => [
                'ptk_id' => (int) $ptk->getKey(),
                'nama' => $ptk->nama_lengkap,
                'status' => $ptk->getAttribute('catatan_status'),
                'jam_masuk' => $ptk->getAttribute('catatan_masuk'),
                'jam_pulang' => $ptk->getAttribute('catatan_pulang'),
                'menit_terlambat' => $ptk->getAttribute('catatan_menit') === null ? null : (int) $ptk->getAttribute('catatan_menit'),
            ])
            ->values()
            ->all();
    }

    /**
     * Rentang rekap yang hanya memuat hari yang sudah ditutup bagi kelompok
     * itu (penutupan_presensi, ditulis PenutupanPresensiService): $sampai
     * dipotong sampai hari terakhir yang sudah ditutup, karena hari yang
     * belum ditutup belum punya alpa. Tanpa hari tertutup sama sekali,
     * sampai menjadi sehari sebelum $dari, jadi rekapnya kosong. dipotong
     * true kalau $sampai berubah.
     *
     * @return array{dari: string, sampai: string, dipotong: bool}
     */
    public function rentangDitutup(KelompokPresensi $kelompok, string $dari, string $sampai): array
    {
        $terakhir = PenutupanPresensi::query()->where('kelompok', $kelompok->value)->max('tanggal');
        $batas = $terakhir === null
            ? CarbonImmutable::parse($dari)->subDay()->toDateString()
            : CarbonImmutable::parse((string) $terakhir)->toDateString();

        return $sampai > $batas
            ? ['dari' => $dari, 'sampai' => $batas, 'dipotong' => true]
            : ['dari' => $dari, 'sampai' => $sampai, 'dipotong' => false];
    }

    /**
     * Totals per person of a group from $dari to $sampai (both included),
     * for one rombel or all; only people with a record in the range, by
     * name, ditambah siswa yang punya hari skorsing di rentang itu
     * (kolom skorsing; untuk PTK selalu 0).
     *
     * @return list<array{id: int, nama: string, hadir: int, terlambat: int, menit_terlambat: int, dinas_luar: int, dispensasi: int, izin: int, sakit: int, alpa: int, bolos: int, skorsing: int, persen_hadir: float|null}>
     */
    public function rekapPerOrang(KelompokPresensi $kelompok, string $dari, string $sampai, ?int $rombelId): array
    {
        $kolom = $kelompok === KelompokPresensi::Siswa ? 'siswa_id' : 'ptk_id';
        $query = PresensiHarian::query()
            ->where('kelompok', $kelompok->value)
            ->whereBetween('tanggal', [$dari, $sampai])
            ->when($rombelId !== null, fn (Builder $query): Builder => $query->where('rombel_id', $rombelId));
        $skorsing = $kelompok === KelompokPresensi::Siswa
            ? $this->skorsingRekap($dari, $sampai, $rombelId)
            : ['pengecualian' => [], 'perSiswa' => [], 'perRombel' => []];
        $jumlah = $this->jumlah($query, $kolom, $skorsing['pengecualian'], $skorsing['perSiswa']);

        $nama = $kelompok === KelompokPresensi::Siswa
            ? Siswa::query()->with('user')->whereKey($jumlah->keys()->all())->get()->mapWithKeys(fn (Siswa $siswa): array => [(int) $siswa->getKey() => "{$siswa->user->name} (NIS {$siswa->nis})"])
            : Ptk::query()->with('user')->whereKey($jumlah->keys()->all())->get()->mapWithKeys(fn (Ptk $ptk): array => [(int) $ptk->getKey() => $ptk->nama_lengkap]);

        return $jumlah
            ->map(fn (array $baris, int $id): array => ['id' => $id, 'nama' => (string) ($nama[$id] ?? '—'), ...$baris])
            ->sortBy('nama')
            ->values()
            ->all();
    }

    /**
     * Totals per rombel of student records from $dari to $sampai (both
     * included), in the rombel display order, termasuk hari skorsing
     * siswanya (kolom skorsing).
     *
     * @return list<array{rombel_id: int, rombel: string, hadir: int, terlambat: int, menit_terlambat: int, dinas_luar: int, dispensasi: int, izin: int, sakit: int, alpa: int, bolos: int, skorsing: int, persen_hadir: float|null}>
     */
    public function rekapPerRombel(string $dari, string $sampai): array
    {
        $query = PresensiHarian::query()
            ->where('kelompok', KelompokPresensi::Siswa->value)
            ->whereBetween('tanggal', [$dari, $sampai])
            ->whereNotNull('rombel_id');
        $skorsing = $this->skorsingRekap($dari, $sampai, null);
        $jumlah = $this->jumlah($query, 'rombel_id', $skorsing['pengecualian'], $skorsing['perRombel']);

        return Rombel::query()
            ->whereKey($jumlah->keys()->all())
            ->urutanTampilan()
            ->get()
            ->map(fn (Rombel $rombel): array => ['rombel_id' => (int) $rombel->getKey(), 'rombel' => $rombel->nama, ...$jumlah[(int) $rombel->getKey()]])
            ->values()
            ->all();
    }

    /**
     * Status gerbang siswa-siswa ini pada satu tanggal, dalam satu query,
     * untuk penanda di presensi kelas dan poin otomatis. Siswa tanpa catatan
     * tidak muncul. Baca polos, tanpa kunci. Selain status dan jam masuk,
     * tiap catatan memuat menit_terlambat dan rombel_id (rombel siswa pada
     * hari itu, tersimpan di catatan).
     *
     * @param  list<int>  $siswaId
     * @return array<int, array{status: StatusPresensi, jam_masuk: string|null, menit_terlambat: int|null, rombel_id: int|null}> siswa_id => status, jam masuk, menit terlambat, dan rombel
     */
    public function statusSiswaPada(string $tanggal, array $siswaId): array
    {
        if ($siswaId === []) {
            return [];
        }

        return PresensiHarian::query()
            ->where('tanggal', $tanggal)
            ->whereIn('siswa_id', $siswaId)
            ->get(['siswa_id', 'status', 'jam_masuk', 'menit_terlambat', 'rombel_id'])
            ->mapWithKeys(fn (PresensiHarian $catatan): array => [(int) $catatan->siswa_id => [
                'status' => $catatan->status,
                'jam_masuk' => $catatan->jam_masuk,
                'menit_terlambat' => $catatan->menit_terlambat,
                'rombel_id' => $catatan->rombel_id,
            ]])
            ->all();
    }

    /**
     * Siswa yang punya catatan presensi gerbang berstatus alpa atau
     * menit_terlambat lebih dari 0 pada satu tanggal, urut siswa_id.
     *
     * @return list<int>
     */
    public function siswaAlpaAtauTerlambatPada(string $tanggal): array
    {
        return PresensiHarian::query()
            ->where('tanggal', $tanggal)
            ->whereNotNull('siswa_id')
            ->where(function (Builder $query): void {
                $query->where('status', StatusPresensi::Alpa->value)->orWhere('menit_terlambat', '>', 0);
            })
            ->orderBy('siswa_id')
            ->pluck('siswa_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * Siswa dan tanggal sebuah catatan presensi harian, untuk pendengar poin
     * otomatis yang hanya menerima id catatan dari PresensiTercatat. Null
     * untuk catatan PTK dan catatan yang tidak ada (sudah dihapus). Baca
     * polos, tanpa kunci.
     *
     * @return array{siswa_id: int, tanggal: string}|null
     */
    public function siswaDanTanggal(int $presensiHarianId): ?array
    {
        $catatan = PresensiHarian::query()->whereKey($presensiHarianId)->first(['siswa_id', 'tanggal']);

        if ($catatan === null || $catatan->siswa_id === null) {
            return null;
        }

        return ['siswa_id' => (int) $catatan->siswa_id, 'tanggal' => $catatan->tanggal->toDateString()];
    }

    /**
     * Status gerbang PTK-PTK ini pada satu tanggal beserta keterangannya,
     * dalam satu query, urut ptk_id, untuk alasan jam tidak terisi. PTK
     * tanpa catatan tidak muncul. Baca polos, tanpa kunci.
     *
     * @param  list<int>  $ptkId
     * @return array<int, array{status: StatusPresensi, keterangan: string|null}> ptk_id => status dan keterangan
     */
    public function statusPtkPada(string $tanggal, array $ptkId): array
    {
        if ($ptkId === []) {
            return [];
        }

        return PresensiHarian::query()
            ->where('tanggal', $tanggal)
            ->whereIn('ptk_id', $ptkId)
            ->orderBy('ptk_id')
            ->get(['ptk_id', 'status', 'keterangan'])
            ->mapWithKeys(fn (PresensiHarian $catatan): array => [(int) $catatan->ptk_id => ['status' => $catatan->status, 'keterangan' => $catatan->keterangan]])
            ->all();
    }

    /**
     * Total $query per $kolom dalam satu query. Catatan siswa pada hari
     * skorsingnya ($pengecualian) dikeluarkan lebih dulu, jadi tidak ikut
     * kolom status, pembilang, maupun penyebut persen hadir. $skorsing
     * adalah banyak hari skorsing per nilai $kolom; yang tidak punya
     * catatan sama sekali tetap dimunculkan dengan angka nol.
     *
     * @param  Builder<PresensiHarian>  $query
     * @param  list<array{siswa_id: int, mulai: string, selesai: string}>  $pengecualian
     * @param  array<int, int>  $skorsing
     * @return Collection<int, array{hadir: int, terlambat: int, menit_terlambat: int, dinas_luar: int, dispensasi: int, izin: int, sakit: int, alpa: int, bolos: int, skorsing: int, persen_hadir: float|null}>
     */
    private function jumlah(Builder $query, string $kolom, array $pengecualian = [], array $skorsing = []): Collection
    {
        $dihitungHadir = array_values(array_map(fn (StatusPresensi $status): string => $status->value, array_filter(StatusPresensi::cases(), fn (StatusPresensi $status): bool => $status->dihitungHadir())));

        foreach ($pengecualian as $hariSkorsing) {
            $query->whereNot(fn (Builder $hari): Builder => $hari->where('siswa_id', $hariSkorsing['siswa_id'])->whereBetween('tanggal', [$hariSkorsing['mulai'], $hariSkorsing['selesai']]));
        }

        $jumlah = $query
            ->select($kolom)
            ->selectRaw("sum(status = 'hadir') as hadir")
            ->selectRaw("sum(status = 'hadir' and menit_terlambat > 0) as terlambat")
            ->selectRaw("coalesce(sum(case when status = 'hadir' then menit_terlambat end), 0) as menit_terlambat")
            ->selectRaw("sum(status = 'dinas_luar') as dinas_luar, sum(status = 'dispensasi') as dispensasi")
            ->selectRaw("sum(status = 'izin') as izin, sum(status = 'sakit') as sakit, sum(status = 'alpa') as alpa, sum(status = 'bolos') as bolos")
            ->selectRaw('sum(status in ('.implode(', ', array_fill(0, count($dihitungHadir), '?')).')) as dihitung_hadir', $dihitungHadir)
            ->selectRaw('count(*) as total')
            ->groupBy($kolom)
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $baris): array => [(int) $baris->{$kolom} => [
                'hadir' => (int) $baris->hadir,
                'terlambat' => (int) $baris->terlambat,
                'menit_terlambat' => (int) $baris->menit_terlambat,
                'dinas_luar' => (int) $baris->dinas_luar,
                'dispensasi' => (int) $baris->dispensasi,
                'izin' => (int) $baris->izin,
                'sakit' => (int) $baris->sakit,
                'alpa' => (int) $baris->alpa,
                'bolos' => (int) $baris->bolos,
                'skorsing' => (int) ($skorsing[(int) $baris->{$kolom}] ?? 0),
                'persen_hadir' => (int) $baris->total === 0 ? null : round((int) $baris->dihitung_hadir / (int) $baris->total * 100, 1),
            ]]);

        foreach ($skorsing as $id => $hari) {
            if ($hari > 0 && ! $jumlah->has($id)) {
                $jumlah[$id] = [
                    'hadir' => 0, 'terlambat' => 0, 'menit_terlambat' => 0, 'dinas_luar' => 0, 'dispensasi' => 0,
                    'izin' => 0, 'sakit' => 0, 'alpa' => 0, 'bolos' => 0, 'skorsing' => $hari, 'persen_hadir' => null,
                ];
            }
        }

        return $jumlah;
    }

    /**
     * Skorsing aktif untuk rekap rentang $dari sampai $sampai, semua siswa
     * (kontrak SkorsingPresensi::rentang, tanpa kunci), dengan rombel
     * tersimpan pada skorsingnya (rombel saat dijatuhkan).
     * - pengecualian: rentang skorsing yang dipotong rentang rekap, untuk
     *   mengeluarkan catatan hari skorsing (termasuk hari libur)
     * - perSiswa dan perRombel: banyak hari sekolah (JadwalPresensi) di
     *   rentang itu, paling jauh sampai hari ini; dengan $rombelId hanya
     *   skorsing yang rombelnya itu
     *
     * @return array{pengecualian: list<array{siswa_id: int, mulai: string, selesai: string}>, perSiswa: array<int, int>, perRombel: array<int, int>}
     */
    private function skorsingRekap(string $dari, string $sampai, ?int $rombelId): array
    {
        $batas = min($sampai, $this->waktuSekolah->hariIni());
        $hariSekolah = [];
        $hasil = ['pengecualian' => [], 'perSiswa' => [], 'perRombel' => []];

        foreach ($this->skorsingPresensi->rentang(null, $dari, $sampai) as $skorsing) {
            $mulai = max($skorsing['mulai'], $dari);
            $selesai = min($skorsing['selesai'], $sampai);
            $hasil['pengecualian'][] = ['siswa_id' => $skorsing['siswa_id'], 'mulai' => $mulai, 'selesai' => $selesai];

            if ($rombelId !== null && $skorsing['rombel_id'] !== $rombelId) {
                continue;
            }

            for ($hari = CarbonImmutable::parse($mulai); $hari->toDateString() <= min($selesai, $batas); $hari = $hari->addDay()) {
                $tanggal = $hari->toDateString();
                $hariSekolah[$tanggal] ??= $this->jadwalPresensi->untuk(KelompokPresensi::Siswa, $tanggal)->hariSekolah();

                if ($hariSekolah[$tanggal]) {
                    $hasil['perSiswa'][$skorsing['siswa_id']] = ($hasil['perSiswa'][$skorsing['siswa_id']] ?? 0) + 1;
                    $hasil['perRombel'][$skorsing['rombel_id']] = ($hasil['perRombel'][$skorsing['rombel_id']] ?? 0) + 1;
                }
            }
        }

        return $hasil;
    }
}
