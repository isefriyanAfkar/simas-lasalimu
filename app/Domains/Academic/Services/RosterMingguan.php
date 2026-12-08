<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Foundation\Enums\Hari;

/**
 * Isi satu versi roster, draf maupun terbit, per hari dan jam ke-
 * (JadwalPelajaran::versi), untuk kisi penyusun, Lihat Jadwal, dan cetak.
 * Entri dimuat dengan sumber, rombel, mapel, dan gurunya; dalam satu jam
 * urut pelajaran rombel (urut rombel lalu mapel), lalu kelompok (urut
 * nama). Moving class: rombel yang siswanya, menurut keanggotaan sekarang,
 * ada di kelompok yang terjadwal pada jam itu, dengan label kelompoknya.
 * Label kelompok ("BIO 2 (25)") di kisi penyusun, Lihat Jadwal, dan cetak
 * hanya lewat labelKelompok.
 */
final readonly class RosterMingguan
{
    /**
     * @param  array<int, array<int, list<EntriRoster>>>  $entri  nilai hari => jam ke- => entri
     * @param  array<int, array<int, array<int, list<KelompokMapelPilihan>>>>  $movingClass  nilai hari => jam ke- => rombel_id => kelompok
     * @param  array<string, int>  $jumlahKelompok  JadwalPelajaran::kunciMapelKelompok => jumlah kelompok berbeda di versi ini
     */
    public function __construct(
        public VersiRoster $versi,
        private array $entri,
        private array $movingClass,
        private array $jumlahKelompok,
    ) {}

    /**
     * Semua entri versi itu, urut hari, jam ke-, lalu urutan dalam jam.
     *
     * @return list<EntriRoster>
     */
    public function semua(): array
    {
        $semua = [];

        foreach ($this->entri as $perJam) {
            foreach ($perJam as $daftar) {
                array_push($semua, ...$daftar);
            }
        }

        return $semua;
    }

    /**
     * Semua entri satu jam.
     *
     * @return list<EntriRoster>
     */
    public function di(Hari $hari, int $jamKe): array
    {
        return $this->entri[$hari->value][$jamKe] ?? [];
    }

    /**
     * Pelajaran rombel itu pada satu jam (lebih dari satu kalau team
     * teaching atau bentrok).
     *
     * @return list<EntriRoster>
     */
    public function rombelDi(Hari $hari, int $jamKe, int $rombelId): array
    {
        return array_values(array_filter($this->di($hari, $jamKe), fn (EntriRoster $satu): bool => $satu->penugasanMengajar?->rombel_id === $rombelId));
    }

    /**
     * Kelompok mapel pilihan tingkat itu pada satu jam; satu jam boleh
     * memuat beberapa kelompok.
     *
     * @return list<EntriRoster>
     */
    public function kelompokDi(Hari $hari, int $jamKe, Tingkat $tingkat): array
    {
        return array_values(array_filter($this->di($hari, $jamKe), fn (EntriRoster $satu): bool => $satu->kelompokMapelPilihan?->tingkat === $tingkat));
    }

    /**
     * Guru yang mengajar di versi ini, pelajaran rombel maupun kelompok,
     * urut nama.
     *
     * @return array<int, string> id ptk => nama lengkap
     */
    public function guru(): array
    {
        $guru = [];

        foreach ($this->semua() as $satu) {
            $ptk = ($satu->penugasanMengajar ?? $satu->kelompokMapelPilihan)?->ptk;

            if ($ptk !== null) {
                $guru[(int) $ptk->getKey()] = $ptk->nama_lengkap;
            }
        }

        uasort($guru, strnatcasecmp(...));

        return $guru;
    }

    /**
     * Pelajaran seorang guru pada satu jam (lebih dari satu kalau bentrok).
     *
     * @return list<EntriRoster>
     */
    public function guruDi(Hari $hari, int $jamKe, int $ptkId): array
    {
        return array_values(array_filter($this->di($hari, $jamKe), fn (EntriRoster $satu): bool => (int) ($satu->penugasanMengajar ?? $satu->kelompokMapelPilihan)?->ptk_id === $ptkId));
    }

    /**
     * Label kelompok yang memuat siswa rombel itu pada satu jam; kosong
     * berarti bukan moving class.
     *
     * @return list<string>
     */
    public function movingClass(Hari $hari, int $jamKe, int $rombelId): array
    {
        return array_map($this->labelKelompok(...), $this->movingClass[$hari->value][$jamKe][$rombelId] ?? []);
    }

    /**
     * Label kelompok di kisi, Lihat Jadwal, dan cetak
     * (JadwalPelajaran::labelKelompok): "BIO 2 (25)" dengan nomor yang
     * tersimpan, atau "FIS (14)" kalau di versi ini hanya ada satu kelompok
     * untuk tingkat dan mapelnya. Karena nomornya tersimpan dan isi versi
     * terbit tidak berubah, label di versi terbit tidak berubah walaupun
     * kelompok lain ditambah atau diganti namanya.
     */
    public function labelKelompok(KelompokMapelPilihan $kelompok): string
    {
        return JadwalPelajaran::labelKelompok($kelompok, ($this->jumlahKelompok[JadwalPelajaran::kunciMapelKelompok($kelompok)] ?? 0) > 1);
    }
}
