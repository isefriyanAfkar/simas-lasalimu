<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\StatusVersiRoster;
use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonPeriod;
use Closure;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Satu-satunya cara membaca roster: pada tanggal X, jam ke-N, siapa
 * mengajar apa kepada siapa. Jurnal kelas, presensi kelas, rekap jam
 * mengajar, dan portal memakai ini; tidak ada modul yang membaca
 * versi_roster atau entri_roster sendiri.
 *
 * Untuk setiap tanggal:
 * 1. jam pelajarannya dari JamPelajaran::antara (hari libur, periode khusus,
 *    lalu jadwal mingguan); tanggal tanpa pelajaran tidak punya jadwal;
 * 2. tanggal di luar rentang semester mana pun tidak punya jadwal;
 * 3. versi yang berlaku adalah versi terbit semester itu yang berlaku_mulai-
 *    nya paling akhir tetapi tidak sesudah tanggal itu; draf tidak pernah
 *    dibaca;
 * 4. entri hari itu yang jam ke-nya tidak ada pada tanggal itu (misalnya
 *    periode khusus dengan jam lebih sedikit) dibaca sebagai tidak ada
 *    jadwal, bukan galat;
 * 5. penugasan yang sudah berakhir sebelum tanggal itu dibaca sebagai
 *    penggantinya kalau penggantinya tepat satu: penugasan semester, rombel,
 *    dan mapel yang sama, berjalan pada tanggal itu, dan tidak dipakai versi
 *    itu (jadi rekan team teaching bukan pengganti). Selain itu pelajarannya
 *    tetap tampil tanpa guru.
 *
 * Peserta yang dihasilkan adalah siswa yang DIHARAPKAN hadir menurut
 * keanggotaan rombel dan kelompok sekarang (keanggotaan tidak bertanggal).
 * Modul yang mencatat kejadian tentang siswa menyimpan siswa_id dan
 * rombel_id saat mencatat, dan tidak menghitung ulang peserta masa lalu dari
 * sini. Jumlah query tetap, berapa pun panjang rentangnya. Hanya membaca,
 * tidak pernah mengunci.
 *
 * Untuk peringatan di Service lain tersedia entriBerlakuDanTerjadwal (versi
 * yang berlaku hari ini dan yang terjadwal) dan jamHilang (jam roster yang
 * tidak punya jam pelajaran dalam suatu rentang). Untuk kisi penyusun,
 * Lihat Jadwal, dan cetak tersedia versi: isi satu versi apa adanya, draf
 * maupun terbit, per hari dan jam ke-, tanpa tanggal; aturan 1 sampai 5 di
 * atas tidak berlaku di sana.
 */
class JadwalPelajaran
{
    private const int BATAS_LABEL = 5;

    /**
     * Relasi yang dimuat bersama setiap entri.
     *
     * @var list<string>
     */
    private const array MUATAN = [
        'penugasanMengajar.rombel', 'penugasanMengajar.mataPelajaran', 'penugasanMengajar.ptk.user',
        'kelompokMapelPilihan.mataPelajaran', 'kelompokMapelPilihan.ptk.user',
    ];

    public function __construct(
        private JamPelajaran $jamPelajaran,
        private RombelSiswa $rombelSiswa,
        private PenugasanGuru $penugasanGuru,
        private WaktuSekolah $waktuSekolah,
    ) {}

    /**
     * @return list<KejadianPelajaran>
     */
    public function untuk(string $tanggal): array
    {
        return $this->antara($tanggal, $tanggal);
    }

    /**
     * Semua pelajaran dari $dari sampai $sampai (Y-m-d, keduanya termasuk),
     * urut tanggal, jam ke-, lalu urutan entri.
     *
     * @return list<KejadianPelajaran>
     */
    public function antara(string $dari, string $sampai): array
    {
        return $this->baca($dari, $sampai, null);
    }

    /**
     * Pelajaran yang diajar $ptk: pelajaran rombel dan kelompok, termasuk
     * yang ia terima sebagai guru pengganti.
     *
     * @return list<KejadianPelajaran>
     */
    public function guruAntara(Ptk $ptk, string $dari, string $sampai): array
    {
        return $this->baca($dari, $sampai, fn (KejadianPelajaran $kejadian): bool => $kejadian->ptk?->getKey() === $ptk->getKey());
    }

    /**
     * Pelajaran rombel $rombel sendiri; pelajaran kelompok (lintas rombel)
     * tidak termasuk.
     *
     * @return list<KejadianPelajaran>
     */
    public function rombelAntara(Rombel $rombel, string $dari, string $sampai): array
    {
        return $this->baca($dari, $sampai, fn (KejadianPelajaran $kejadian): bool => $kejadian->rombel?->getKey() === $rombel->getKey());
    }

    /**
     * Pelajaran seorang siswa: pelajaran rombelnya di tahun ajaran semester
     * itu, ditambah pelajaran kelompok yang ia ikuti.
     *
     * @return list<KejadianPelajaran>
     */
    public function siswaAntara(Siswa $siswa, string $dari, string $sampai): array
    {
        $kelompok = array_flip($this->penugasanGuru->idKelompokSiswa($siswa));
        $rombel = [];

        return $this->baca($dari, $sampai, function (KejadianPelajaran $kejadian, Semester $semester) use ($siswa, $kelompok, &$rombel): bool {
            if ($kejadian->kelompok !== null) {
                return isset($kelompok[(int) $kejadian->kelompok->getKey()]);
            }

            $tahunAjaranId = $semester->tahun_ajaran_id;

            if (! array_key_exists($tahunAjaranId, $rombel)) {
                $rombel[$tahunAjaranId] = $this->rombelSiswa->rombelDi($siswa, $tahunAjaranId)?->getKey();
            }

            return $kejadian->rombel !== null && $kejadian->rombel->getKey() === $rombel[$tahunAjaranId];
        });
    }

    /**
     * Entri versi terbit $semester yang berlaku hari ini atau terjadwal
     * sesudahnya (untuk semester yang belum mulai: yang berlaku pada hari
     * pertamanya dan sesudahnya), dengan versi, sumber, rombel, mapel, dan
     * guru termuat, urut hari, jam ke-, lalu id. Versi yang sudah digantikan
     * dan draf tidak termasuk; semester yang sudah selesai tidak punya. Untuk
     * peringatan di Service lain (anggota kelompok, penugasan pengganti,
     * penugasan yang diakhiri).
     *
     * @return EloquentCollection<int, EntriRoster>
     */
    public function entriBerlakuDanTerjadwal(Semester $semester): EloquentCollection
    {
        $hariIni = $this->waktuSekolah->hariIni();
        $selesai = $semester->tanggal_selesai->toDateString();

        if ($selesai < $hariIni) {
            return new EloquentCollection;
        }

        $versi = $this->versiDipakai(new EloquentCollection([$semester]), max($hariIni, $semester->tanggal_mulai->toDateString()), $selesai);

        return EntriRoster::query()
            ->with([...self::MUATAN, 'versiRoster'])
            ->whereIn('versi_roster_id', $versi->modelKeys())
            ->orderBy('hari')
            ->orderBy('jam_ke')
            ->orderBy('id')
            ->get();
    }

    /**
     * Isi satu versi apa adanya, draf maupun terbit, tanpa melihat tanggal:
     * untuk kisi penyusun, Lihat Jadwal, dan cetak. Jumlah query tetap,
     * berapa pun banyak rombel dan entrinya.
     */
    public function versi(VersiRoster $versi): RosterMingguan
    {
        $entri = EntriRoster::query()
            ->with(self::MUATAN)
            ->where('versi_roster_id', $versi->getKey())
            ->get()
            ->sortBy(fn (EntriRoster $satu): array => [$satu->hari->value, $satu->jam_ke, ...self::urutanDalamJam($satu), $satu->getKey()])
            ->values();

        $perJam = [];

        foreach ($entri as $satu) {
            $perJam[$satu->hari->value][$satu->jam_ke][] = $satu;
        }

        $kelompokPerMapel = [];

        foreach ($entri as $satu) {
            $kelompok = $satu->kelompokMapelPilihan;

            if ($kelompok !== null) {
                $kelompokPerMapel[self::kunciMapelKelompok($kelompok)][(int) $kelompok->getKey()] = true;
            }
        }

        return new RosterMingguan(
            $versi,
            $perJam,
            $this->movingClass($versi, $entri),
            array_map(count(...), $kelompokPerMapel),
        );
    }

    /**
     * Label kelompok yang dibentuk otomatis, bukan dari nama bebas: kode
     * mapel, nomor kelompok yang tersimpan, dan nomor guru (ptk.kode),
     * "BIO 2 (25)"; tanpa nomor "BIO (25)". Guru tanpa kode tampil "–".
     * Satu-satunya tempat label ini dirakit: roster (RosterMingguan::
     * labelKelompok) dan pesan (labelKelompokBernama) memakainya. Kelompok
     * harus dimuat dengan mapel dan gurunya.
     */
    public static function labelKelompok(KelompokMapelPilihan $kelompok, bool $denganNomor = true): string
    {
        $kodeGuru = trim((string) $kelompok->ptk->kode);

        return $kelompok->mataPelajaran->kode.($denganNomor ? " {$kelompok->nomor}" : '').' ('.($kodeGuru === '' ? '–' : $kodeGuru).')';
    }

    /**
     * Label kelompok untuk pilihan, pesan, dan peringatan di luar roster:
     * selalu dengan nomor, diikuti nama bebasnya, "BIO 2 (25) · Biologi
     * Reguler".
     */
    public static function labelKelompokBernama(KelompokMapelPilihan $kelompok): string
    {
        return self::labelKelompok($kelompok).' · '.$kelompok->nama;
    }

    /**
     * "tingkat-mapel": kelompok dengan kunci yang sama bernomor dalam satu
     * urutan.
     */
    public static function kunciMapelKelompok(KelompokMapelPilihan $kelompok): string
    {
        return "{$kelompok->tingkat->value}-{$kelompok->mata_pelajaran_id}";
    }

    /**
     * Rombel yang siswanya ada di kelompok terjadwal, per hari dan jam:
     * anggota aktif kelompok dan rombel setingkat di tahun ajaran versi itu
     * dibaca sekali.
     *
     * @param  Collection<int, EntriRoster>  $entri
     * @return array<int, array<int, array<int, list<KelompokMapelPilihan>>>>
     */
    private function movingClass(VersiRoster $versi, Collection $entri): array
    {
        $kelompok = $entri->map(fn (EntriRoster $satu): ?KelompokMapelPilihan => $satu->kelompokMapelPilihan)->filter();

        if ($kelompok->isEmpty()) {
            return [];
        }

        $tahunAjaranId = Semester::query()->whereKey($versi->semester_id)->value('tahun_ajaran_id');
        $rombel = Rombel::query()
            ->where('tahun_ajaran_id', $tahunAjaranId)
            ->whereIn('tingkat', $kelompok->map(fn (KelompokMapelPilihan $satu): int => $satu->tingkat->value)->unique()->values()->all())
            ->urutanTampilan()
            ->get(['id', 'tingkat']);
        $pesertaRombel = $this->rombelSiswa->siswaAktifPerRombel($rombel->map(fn (Rombel $satu): int => (int) $satu->getKey())->all());
        $pesertaKelompok = $this->penugasanGuru->siswaAktifPerKelompok($kelompok->map(fn (KelompokMapelPilihan $satu): int => (int) $satu->getKey())->unique()->values()->all());
        $hasil = [];

        foreach ($entri as $satu) {
            $kelompokIni = $satu->kelompokMapelPilihan;

            if ($kelompokIni === null) {
                continue;
            }

            $anggota = array_flip($pesertaKelompok[(int) $kelompokIni->getKey()] ?? []);

            foreach ($rombel as $satuRombel) {
                if ($satuRombel->tingkat !== $kelompokIni->tingkat) {
                    continue;
                }

                foreach ($pesertaRombel[(int) $satuRombel->getKey()] ?? [] as $siswaId) {
                    if (isset($anggota[$siswaId])) {
                        $hasil[$satu->hari->value][$satu->jam_ke][(int) $satuRombel->getKey()][] = $kelompokIni;

                        break;
                    }
                }
            }
        }

        return $hasil;
    }

    /**
     * Urutan entri dalam satu jam: pelajaran rombel (urut tingkat, rombel,
     * lalu mapel), lalu kelompok (urut nomor, lalu nama), sehingga BIO 2
     * sebelum BIO 10.
     *
     * @return array{int, int, int, string, string}
     */
    private static function urutanDalamJam(EntriRoster $entri): array
    {
        $penugasan = $entri->penugasanMengajar;

        if ($penugasan !== null) {
            return [0, $penugasan->rombel->tingkat->value, strlen($penugasan->rombel->penanda), $penugasan->rombel->penanda, $penugasan->mataPelajaran->nama];
        }

        return [1, (int) $entri->kelompokMapelPilihan?->nomor, 0, '', (string) $entri->kelompokMapelPilihan?->nama];
    }

    /**
     * Tanggal terakhir yang mungkin punya roster: hari terakhir semester yang
     * paling akhir (Y-m-d), atau '' kalau belum ada semester.
     */
    public function akhirRoster(): string
    {
        return substr((string) Semester::query()->max('tanggal_selesai'), 0, 10);
    }

    /**
     * Jam roster yang tidak punya jam pelajaran: untuk setiap tanggal dari
     * $dari sampai $sampai (null: sampai hari terakhir semester yang paling
     * akhir), entri hari itu dari versi yang berlaku pada tanggal itu yang
     * jam ke-nya lebih besar dari $jumlahJam(tanggal). Libur tidak dihitung.
     * Satu baris per hari dalam seminggu, mulai Senin: "Senin jam ke-5 dan
     * ke-6 (X-A Matematika dan X-B Bahasa Inggris)".
     *
     * @param  Closure(string): int  $jumlahJam
     * @return list<string>
     */
    public function jamHilang(string $dari, ?string $sampai, Closure $jumlahJam): array
    {
        $sampai ??= $this->akhirRoster();

        if ($sampai === '' || $dari > $sampai) {
            return [];
        }

        [$semester, $versiPerSemester, $entri] = $this->muatRoster($dari, $sampai);
        $hilang = [];

        foreach (CarbonPeriod::create($dari, $sampai) as $hari) {
            $tanggal = $hari->toDateString();
            [, $versi] = self::versiPada($semester, $versiPerSemester, $tanggal);

            if ($versi === null) {
                continue;
            }

            $hariKe = Hari::dari($tanggal);
            $batas = $jumlahJam($tanggal);

            foreach ($entri->get($versi->getKey()) ?? [] as $satu) {
                if ($satu->hari === $hariKe && $satu->jam_ke > $batas) {
                    $hilang[$hariKe->value]['jam'][$satu->jam_ke] = true;
                    $hilang[$hariKe->value]['label'][self::labelEntri($satu)] = true;
                }
            }
        }

        ksort($hilang);
        $baris = [];

        foreach ($hilang as $nomor => $isi) {
            $jam = array_keys($isi['jam']);
            sort($jam);
            $baris[] = Hari::from($nomor)->label().' jam '.self::gabung(array_map(fn (int $jamKe): string => "ke-{$jamKe}", $jam))
                .' ('.self::gabung(self::batasi(array_keys($isi['label']))).')';
        }

        return $baris;
    }

    /**
     * Nama pelajaran sebuah entri dalam bahasa sekolah: "X-A Matematika" atau
     * "kelompok PJOK 1 (7) · Olahraga" (labelKelompokBernama). Entri harus
     * dimuat dengan sumbernya, termasuk mapel dan guru kelompoknya.
     */
    public static function labelEntri(EntriRoster $entri): string
    {
        $penugasan = $entri->penugasanMengajar;
        $kelompok = $entri->kelompokMapelPilihan;

        if ($penugasan !== null) {
            return "{$penugasan->rombel->nama} {$penugasan->mataPelajaran->nama}";
        }

        return $kelompok === null ? 'kelompok' : 'kelompok '.self::labelKelompokBernama($kelompok);
    }

    /**
     * "A", "A dan B", "A, B, dan C".
     *
     * @param  list<string>  $bagian
     */
    public static function gabung(array $bagian): string
    {
        if (count($bagian) <= 2) {
            return implode(' dan ', $bagian);
        }

        $akhir = array_pop($bagian);

        return implode(', ', $bagian).", dan {$akhir}";
    }

    /**
     * Paling banyak BATAS_LABEL nama, sisanya "N lainnya".
     *
     * @param  list<string>  $label
     * @return list<string>
     */
    private static function batasi(array $label): array
    {
        if (count($label) <= self::BATAS_LABEL) {
            return $label;
        }

        return [...array_slice($label, 0, self::BATAS_LABEL), (count($label) - self::BATAS_LABEL).' lainnya'];
    }

    /**
     * Semester yang beririsan dengan rentang (urut tanggal mulai), versi
     * terbit yang dipakai per semester (urut berlaku_mulai dari yang paling
     * akhir), dan entri versi itu per versi, dalam tiga query.
     *
     * @return array{EloquentCollection<int, Semester>, Collection<int|string, EloquentCollection<int, VersiRoster>>, Collection<int|string, EloquentCollection<int, EntriRoster>>}
     */
    private function muatRoster(string $dari, string $sampai): array
    {
        $semester = Semester::query()
            ->whereDate('tanggal_mulai', '<=', $sampai)
            ->whereDate('tanggal_selesai', '>=', $dari)
            ->orderBy('tanggal_mulai')
            ->get();

        if ($semester->isEmpty()) {
            return [$semester, new Collection, new Collection];
        }

        $versi = $this->versiDipakai($semester, $dari, $sampai);
        $entri = EntriRoster::query()
            ->with(self::MUATAN)
            ->whereIn('versi_roster_id', $versi->modelKeys())
            ->orderBy('hari')
            ->orderBy('jam_ke')
            ->orderBy('id')
            ->get()
            ->groupBy('versi_roster_id');

        return [$semester, $versi->groupBy('semester_id'), $entri];
    }

    /**
     * Semester yang mencakup $tanggal dan versi yang berlaku pada tanggal itu
     * (null kalau tidak ada).
     *
     * @param  EloquentCollection<int, Semester>  $semester
     * @param  Collection<int|string, EloquentCollection<int, VersiRoster>>  $versiPerSemester
     * @return array{Semester|null, VersiRoster|null}
     */
    private static function versiPada(EloquentCollection $semester, Collection $versiPerSemester, string $tanggal): array
    {
        $semesterTanggal = $semester->first(fn (Semester $satu): bool => $satu->tanggal_mulai->toDateString() <= $tanggal && $satu->tanggal_selesai->toDateString() >= $tanggal);

        if ($semesterTanggal === null) {
            return [null, null];
        }

        return [$semesterTanggal, $versiPerSemester->get($semesterTanggal->getKey())
            ?->first(fn (VersiRoster $satu): bool => (string) $satu->berlaku_mulai?->toDateString() <= $tanggal)];
    }

    /**
     * @param  (Closure(KejadianPelajaran, Semester): bool)|null  $saring
     * @return list<KejadianPelajaran>
     */
    private function baca(string $dari, string $sampai, ?Closure $saring): array
    {
        if ($dari > $sampai) {
            return [];
        }

        $hariPelajaran = $this->jamPelajaran->antara($dari, $sampai);
        [$semester, $versiPerSemester, $entri] = $this->muatRoster($dari, $sampai);

        if ($semester->isEmpty()) {
            return [];
        }

        $calonPengganti = $this->calonPengganti($entri->flatten(1), $sampai);
        $perHari = [];
        $dipakai = [];

        foreach ($entri as $versiId => $entriVersi) {
            $dipakai[$versiId] = array_flip($entriVersi->pluck('penugasan_mengajar_id')->filter()->map(fn (mixed $id): int => (int) $id)->all());

            foreach ($entriVersi as $satu) {
                $perHari[$versiId][$satu->hari->value][] = $satu;
            }
        }

        $hasil = [];

        foreach ($hariPelajaran as $tanggal => $hari) {
            [$semesterTanggal, $versiTanggal] = self::versiPada($semester, $versiPerSemester, $tanggal);

            if ($semesterTanggal === null || $versiTanggal === null || ! $hari->adaPelajaran()) {
                continue;
            }

            $slot = [];

            foreach ($hari->slot as $satu) {
                if ($satu->jamKe !== null) {
                    $slot[$satu->jamKe] = $satu;
                }
            }

            $versiId = $versiTanggal->getKey();
            $dipakaiVersi = $dipakai[$versiId] ?? [];

            foreach ($perHari[$versiId][Hari::dari($tanggal)->value] ?? [] as $satu) {
                $jam = $slot[$satu->jam_ke] ?? null;

                if ($jam === null) {
                    continue;
                }

                $kelompok = $satu->kelompokMapelPilihan;
                $penugasan = $satu->penugasanMengajar === null ? null : $this->penugasanPada($satu->penugasanMengajar, $tanggal, $dipakaiVersi, $calonPengganti);
                $ptk = $kelompok->ptk ?? ($penugasan === null ? null : $penugasan[1]);
                $berlaku = $penugasan[0] ?? null;
                $mapel = $berlaku->mataPelajaran ?? $kelompok?->mataPelajaran;

                if ($mapel === null) {
                    continue;
                }

                $kejadian = new KejadianPelajaran(
                    $tanggal, $satu->jam_ke, $jam->mulai, $jam->selesai, $jam->mulaiPada, $jam->selesaiPada,
                    $satu, $berlaku, $kelompok, $ptk, $mapel, $berlaku?->rombel,
                );

                if ($saring === null || $saring($kejadian, $semesterTanggal)) {
                    $hasil[] = $kejadian;
                }
            }
        }

        return $hasil;
    }

    /**
     * Versi terbit yang berlaku pada paling sedikit satu tanggal rentang itu,
     * urut berlaku_mulai dari yang paling akhir: per semester, semua yang
     * mulai di dalam rentang ditambah yang berlaku pada $dari.
     *
     * @param  EloquentCollection<int, Semester>  $semester
     * @return EloquentCollection<int, VersiRoster>
     */
    private function versiDipakai(EloquentCollection $semester, string $dari, string $sampai): EloquentCollection
    {
        $semua = VersiRoster::query()
            ->whereIn('semester_id', $semester->modelKeys())
            ->where('status', StatusVersiRoster::Terbit->value)
            ->whereDate('berlaku_mulai', '<=', $sampai)
            ->orderByDesc('berlaku_mulai')
            ->get();

        $dipakai = new EloquentCollection;

        foreach ($semua->groupBy('semester_id') as $daftar) {
            foreach ($daftar as $satu) {
                $dipakai->push($satu);

                if ((string) $satu->berlaku_mulai?->toDateString() <= $dari) {
                    break;
                }
            }
        }

        return $dipakai;
    }

    /**
     * Calon pengganti untuk penugasan entri yang berakhir sebelum $sampai:
     * semua penugasan dengan semester, rombel, dan mapel yang sama, dalam satu
     * query. Dipakai bersama penggantiTunggal, juga oleh salinan draf di
     * RosterService. Entri harus dimuat dengan penugasanMengajar.
     *
     * @param  Collection<int, EntriRoster>  $entri
     * @return EloquentCollection<int, PenugasanMengajar>
     */
    public function calonPengganti(Collection $entri, string $sampai): EloquentCollection
    {
        $berakhir = $entri->map(fn (EntriRoster $satu): ?PenugasanMengajar => $satu->penugasanMengajar)
            ->filter(fn (?PenugasanMengajar $satu): bool => $satu?->tanggal_selesai !== null && $satu->tanggal_selesai->toDateString() < $sampai);

        if ($berakhir->isEmpty()) {
            return new EloquentCollection;
        }

        return PenugasanMengajar::query()
            ->with(['rombel', 'mataPelajaran', 'ptk.user'])
            ->whereIn('semester_id', $berakhir->pluck('semester_id')->unique()->values()->all())
            ->whereIn('rombel_id', $berakhir->pluck('rombel_id')->unique()->values()->all())
            ->whereIn('mata_pelajaran_id', $berakhir->pluck('mata_pelajaran_id')->unique()->values()->all())
            ->orderBy('id')
            ->get();
    }

    /**
     * Penugasan yang berlaku pada $tanggal untuk sebuah entri, dan gurunya
     * (null kalau tanpa guru).
     *
     * @param  array<int, int>  $dipakaiVersi  id penugasan yang dipakai versi itu (sebagai kunci)
     * @param  EloquentCollection<int, PenugasanMengajar>  $calonPengganti
     * @return array{PenugasanMengajar, Ptk|null}
     */
    private function penugasanPada(PenugasanMengajar $penugasan, string $tanggal, array $dipakaiVersi, EloquentCollection $calonPengganti): array
    {
        if ($penugasan->tanggal_selesai === null || $penugasan->tanggal_selesai->toDateString() >= $tanggal) {
            return [$penugasan, $penugasan->ptk];
        }

        $pengganti = self::penggantiTunggal($penugasan, $calonPengganti, $dipakaiVersi, $tanggal);

        return $pengganti === null ? [$penugasan, null] : [$pengganti, $pengganti->ptk];
    }

    /**
     * Aturan "pengganti tepat satu", satu-satunya tempat aturan ini ditulis
     * (dipakai pembaca ini dan salinan draf RosterService): dari $calon,
     * penugasan dengan semester, rombel, dan mapel yang sama dengan
     * $berakhir, berjalan pada $tanggal, dan tidak dipakai versi itu (jadi
     * rekan team teaching bukan pengganti). Hasilnya penugasan itu kalau
     * tepat satu, selain itu null (pelajarannya tanpa guru). Tidak memeriksa
     * apakah $berakhir sudah berakhir.
     *
     * @param  Collection<int, PenugasanMengajar>  $calon
     * @param  array<int, mixed>  $dipakaiVersi  id penugasan yang dipakai versi itu (sebagai kunci)
     */
    public static function penggantiTunggal(PenugasanMengajar $berakhir, Collection $calon, array $dipakaiVersi, string $tanggal): ?PenugasanMengajar
    {
        $pengganti = $calon->filter(fn (PenugasanMengajar $satu): bool => $satu->getKey() !== $berakhir->getKey()
            && $satu->semester_id === $berakhir->semester_id
            && $satu->rombel_id === $berakhir->rombel_id
            && $satu->mata_pelajaran_id === $berakhir->mata_pelajaran_id
            && ! isset($dipakaiVersi[(int) $satu->getKey()])
            && ($satu->tanggal_selesai === null || $satu->tanggal_selesai->toDateString() >= $tanggal));

        return $pengganti->count() === 1 ? $pengganti->first() : null;
    }
}
