<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Academic\Enums\SumberJamPelajaran;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Services\JadwalPelajaran;
use App\Domains\Academic\Services\JamPelajaran;
use App\Domains\Academic\Services\KejadianPelajaran;
use App\Domains\Academic\Services\PenugasanGuru;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Attendance\Enums\PenandaKehadiran;
use App\Domains\Attendance\Enums\StatusKehadiranKelas;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\PertemuanKelas;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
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
 * Hanya membaca, tanpa kunci.
 */
class PertemuanGuru
{
    public function __construct(
        private JadwalPelajaran $jadwalPelajaran,
        private JamPelajaran $jamPelajaran,
        private WaktuSekolah $waktuSekolah,
        private RombelSiswa $rombelSiswa,
        private PenugasanGuru $penugasanGuru,
        private PresensiGerbang $presensiGerbang,
    ) {}

    public function hariIni(Ptk $ptk): HariMengajar
    {
        return $this->pada($ptk, $this->waktuSekolah->hariIni());
    }

    public function pada(Ptk $ptk, string $tanggal): HariMengajar
    {
        $hari = $this->jamPelajaran->untuk($tanggal);
        $blok = array_values(array_filter(
            $this->blok($this->jadwalPelajaran->untuk($tanggal)),
            fn (BlokPertemuan $satu): bool => in_array($ptk->getKey(), array_map(fn (Ptk $guru): mixed => $guru->getKey(), $satu->guru), true),
        ));
        $jurnal = $this->jurnal($tanggal, $blok);
        $blok = array_map(fn (BlokPertemuan $satu): BlokPertemuan => $satu->denganJurnal($jurnal[$satu->kunci()] ?? null), $blok);

        return new HariMengajar(
            $tanggal,
            $hari->sumber === SumberJamPelajaran::Libur ? $hari->nama : null,
            $blok,
            $tanggal === $this->waktuSekolah->hariIni() ? $this->sekarang($blok) : null,
        );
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
     * (PresensiGerbang::statusSiswaPada): sakit atau izin; belum masuk
     * gerbang kalau tidak ada catatan atau catatannya alpa; tanpa penanda
     * kalau hadir atau bolos (sudah sempat masuk).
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
        $gerbang = $this->presensiGerbang->statusSiswaPada($blok->tanggal, [...$sudahAda, ...array_map(fn (array $satu): int => (int) $satu[0]->getKey(), $baru)]);
        $peserta = [];

        foreach ($tersimpan as $baris) {
            $peserta[] = new PesertaPertemuan($baris->siswa, $baris->rombel, $baris->status, $this->penanda($gerbang[$baris->siswa_id] ?? null));
        }

        foreach ($baru as [$siswa, $rombel]) {
            $penanda = $this->penanda($gerbang[(int) $siswa->getKey()] ?? null);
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
     * @param  array{status: StatusPresensi, jam_masuk: string|null}|null  $gerbang
     */
    private function penanda(?array $gerbang): ?PenandaKehadiran
    {
        return match ($gerbang['status'] ?? null) {
            StatusPresensi::Sakit => PenandaKehadiran::Sakit,
            StatusPresensi::Izin => PenandaKehadiran::Izin,
            StatusPresensi::Hadir, StatusPresensi::Bolos => null,
            default => PenandaKehadiran::BelumMasukGerbang,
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
