<?php

namespace App\Filament\Pages;

use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\AktivitasAkademik;
use App\Domains\Academic\Services\JadwalPelajaran;
use App\Domains\Academic\Services\JamPelajaran;
use App\Domains\Academic\Services\RosterMingguan;
use App\Domains\Academic\Services\RosterService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Models\User;
use App\Filament\Support\AksiCetakRoster;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Isi satu versi roster (semester aktif atau sesudahnya), hanya baca, per
 * rombel atau per guru. Versi bawaan RosterService::versiBawaan (yang
 * berlaku, lalu terjadwal, lalu draf); pilihan versi menyebut keadaannya.
 * Kolom: hari yang punya pola di jadwal mingguan pada
 * RosterService::tanggalAcuanVersi; baris: jam ke-. Isi dibaca lewat
 * JadwalPelajaran::versi; per rombel dengan tanda moving class, per guru
 * termasuk kelompok yang diampunya. Kalau versi yang dilihat bukan draf
 * dan semester itu punya draf (RosterService::draf), keterangan bahwa
 * perubahan draf belum tampil diberi tautan ke draf. Cetak PDF versi yang
 * sedang dilihat lewat AksiCetakRoster. Akses mengikuti VersiRosterPolicy
 * (viewAny); dikecualikan dari izin halaman Shield.
 */
class LihatJadwal extends Page
{
    protected string $view = 'filament.pages.lihat-jadwal';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static string|UnitEnum|null $navigationGroup = 'Jadwal';

    protected static ?int $navigationSort = 60;

    protected static ?string $navigationLabel = 'Lihat Jadwal';

    protected static ?string $title = 'Lihat Jadwal';

    protected static ?string $slug = 'lihat-jadwal';

    /**
     * Id semester pilihan, dari URL.
     */
    #[Url]
    public ?string $semester = null;

    /**
     * Id versi pilihan, dari URL.
     */
    #[Url]
    public ?string $versi = null;

    /**
     * "rombel" atau "guru", dari URL.
     */
    #[Url]
    public string $tampilan = 'rombel';

    /**
     * Id rombel atau id PTK pilihan, dari URL.
     */
    #[Url]
    public ?string $pilihan = null;

    /**
     * @var array<int, string>|null
     */
    private ?array $opsiSemester = null;

    /**
     * Pilihan versi per id semester, dibaca sekali per permintaan.
     *
     * @var array<int, array<int, string>>
     */
    private array $opsiVersi = [];

    /**
     * Semester pilihan per id, dibaca sekali per permintaan.
     *
     * @var array<int, Semester|null>
     */
    private array $semesterDimuat = [];

    /**
     * Isi versi pilihan per id versi, dibaca sekali per permintaan.
     *
     * @var array<int, RosterMingguan>
     */
    private array $roster = [];

    /**
     * Rombel semester pilihan per id semester, dibaca sekali per permintaan.
     *
     * @var array<int, array<int, string>>
     */
    private array $opsiRombel = [];

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('viewAny', VersiRoster::class);
    }

    public function mount(): void
    {
        $this->rapikan();
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [AksiCetakRoster::make(fn (): ?VersiRoster => $this->versiDipilih())];
    }

    public function updatedSemester(): void
    {
        $this->versi = null;
        $this->pilihan = null;
        $this->rapikan();
    }

    public function updatedVersi(): void
    {
        $this->rapikan();
    }

    public function updatedTampilan(): void
    {
        $this->pilihan = null;
        $this->rapikan();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $semester = $this->semesterDipilih();
        $dasar = ['opsiSemester' => $this->opsiSemester(), 'opsiVersi' => [], 'opsiPilihan' => [], 'roster' => null, 'tautanRoster' => false, 'tautanDraf' => null, 'pemberitahuanDraf' => null];

        if ($semester === null) {
            return [...$dasar, 'pesanKosong' => 'Belum ada semester aktif. Aktifkan tahun ajaran dulu.'];
        }

        $versi = $this->versiDipilih();
        $dasar['opsiVersi'] = $this->opsiVersi($semester);

        if ($versi === null) {
            return [...$dasar, 'pesanKosong' => 'Belum ada roster '.AktivitasAkademik::label($semester).'. Buat draf di halaman Roster Pelajaran.', 'tautanRoster' => true];
        }

        $draf = $versi->draf() ? null : app(RosterService::class)->draf($semester);
        $dasar['tautanDraf'] = $draf === null ? null : self::getUrl(['semester' => $semester->getKey(), 'versi' => $draf->getKey()]);
        $dasar['pemberitahuanDraf'] = $draf === null ? null : $this->pemberitahuanDraf($semester, $versi);

        $opsiPilihan = $this->opsiPilihan();

        if ($opsiPilihan === []) {
            return [...$dasar, 'pesanKosong' => $this->tampilan === 'guru' ? 'Versi ini belum berisi jam pelajaran.' : 'Semester ini belum punya rombel.'];
        }

        $hari = app(JamPelajaran::class)->mingguanPada(app(RosterService::class)->tanggalAcuanVersi($versi));
        $jamKe = [];

        foreach ($hari as $hariPelajaran) {
            foreach ($hariPelajaran->slot as $slot) {
                if ($slot->jamKe !== null) {
                    $jamKe[$slot->jamKe] = true;
                }
            }
        }

        ksort($jamKe);

        return [
            ...$dasar,
            'opsiPilihan' => $opsiPilihan,
            'pesanKosong' => null,
            'judul' => $opsiPilihan[(int) $this->pilihan] ?? '',
            'roster' => $this->rosterDipilih(),
            'hari' => $hari,
            'jamKe' => array_keys($jamKe),
        ];
    }

    /**
     * Baris isi satu sel untuk rombel atau guru pilihan: per rombel
     * "Matematika (Hafida)" dan "Moving class: PJOK 1 (7)", per guru
     * "X-A Matematika" atau "kelompok PJOK 1 (7)"; label kelompok sama
     * dengan kisi dan cetakan (RosterMingguan::labelKelompok).
     *
     * @return list<string>
     */
    public function isiSel(Hari $hari, int $jamKe): array
    {
        $roster = $this->rosterDipilih();
        $id = (int) $this->pilihan;

        if ($roster === null) {
            return [];
        }

        if ($this->tampilan === 'guru') {
            return array_map(
                fn (EntriRoster $satu): string => $satu->kelompokMapelPilihan === null ? JadwalPelajaran::labelEntri($satu) : 'kelompok '.$roster->labelKelompok($satu->kelompokMapelPilihan),
                $roster->guruDi($hari, $jamKe, $id),
            );
        }

        $isi = array_map(fn (EntriRoster $satu): string => "{$satu->penugasanMengajar?->mataPelajaran->nama} ({$satu->penugasanMengajar?->ptk->nama_lengkap})", $roster->rombelDi($hari, $jamKe, $id));
        $movingClass = $roster->movingClass($hari, $jamKe, $id);

        if ($movingClass !== []) {
            $isi[] = 'Moving class: '.JadwalPelajaran::gabung($movingClass);
        }

        return $isi;
    }

    /**
     * "07:00" menjadi "07.00".
     */
    public static function jam(string $waktu): string
    {
        return str_replace(':', '.', $waktu);
    }

    /**
     * Menyamakan semester, versi, tampilan, dan pilihan dengan yang sah;
     * yang tidak sah diganti bawaannya.
     */
    private function rapikan(): void
    {
        $semester = $this->semesterDipilih();
        $this->semester = $semester === null ? null : (string) $semester->getKey();
        $versi = $this->versiDipilih();
        $this->versi = $versi === null ? null : (string) $versi->getKey();

        if (! in_array($this->tampilan, ['rombel', 'guru'], true)) {
            $this->tampilan = 'rombel';
        }

        $opsi = $this->opsiPilihan();
        $this->pilihan = array_key_exists((int) $this->pilihan, $opsi) ? (string) (int) $this->pilihan : (array_key_first($opsi) === null ? null : (string) array_key_first($opsi));
    }

    /**
     * Rombel semester pilihan, atau guru yang mengajar di versi pilihan.
     *
     * @return array<int, string>
     */
    private function opsiPilihan(): array
    {
        $semester = $this->semesterDipilih();

        if ($semester === null || $this->versiDipilih() === null) {
            return [];
        }

        if ($this->tampilan === 'guru') {
            return $this->rosterDipilih()?->guru() ?? [];
        }

        if (! array_key_exists((int) $semester->getKey(), $this->opsiRombel)) {
            $rombel = [];

            foreach (app(RosterService::class)->kolomKisi($semester) as $satuTingkat) {
                foreach ($satuTingkat['rombel'] as $satu) {
                    $rombel[(int) $satu->getKey()] = $satu->nama;
                }
            }

            $this->opsiRombel[(int) $semester->getKey()] = $rombel;
        }

        return $this->opsiRombel[(int) $semester->getKey()];
    }

    private function rosterDipilih(): ?RosterMingguan
    {
        $versi = $this->versiDipilih();

        return $versi === null ? null : $this->rosterDimuat((int) $versi->getKey());
    }

    private function versiDipilih(): ?VersiRoster
    {
        $semester = $this->semesterDipilih();

        if ($semester === null) {
            return null;
        }

        $opsi = $this->opsiVersi($semester);
        $id = array_key_exists((int) $this->versi, $opsi) ? (int) $this->versi : app(RosterService::class)->versiBawaan($semester);

        if ($id === null) {
            return null;
        }

        $this->versi = (string) $id;

        return $this->rosterDimuat($id)?->versi;
    }

    /**
     * Versi pilihan dimuat sekali per permintaan bersama isinya; versi itu
     * sudah pasti milik semester pilihan (ada di opsiVersi).
     */
    private function rosterDimuat(int $id): ?RosterMingguan
    {
        if (! array_key_exists($id, $this->roster)) {
            $versi = VersiRoster::query()->with('semester')->find($id);

            if ($versi === null) {
                return null;
            }

            $this->roster[$id] = app(JadwalPelajaran::class)->versi($versi);
        }

        return $this->roster[$id];
    }

    /**
     * Kalimat pemberitahuan saat versi yang dibuka bukan draf sementara
     * semesternya punya draf, menurut keadaan versi dari
     * RosterService::statusVersi: berlaku, terjadwal (dengan tanggal
     * mulainya), atau lama.
     */
    private function pemberitahuanDraf(Semester $semester, VersiRoster $versi): string
    {
        $keadaan = match (app(RosterService::class)->statusVersi($semester)[(int) $versi->getKey()] ?? null) {
            RosterService::STATUS_BERLAKU => 'roster yang berlaku',
            RosterService::STATUS_TERJADWAL => 'roster terjadwal mulai '.$versi->berlaku_mulai?->locale('id')->translatedFormat('j M Y'),
            default => 'roster lama',
        };

        return "Anda melihat {$keadaan}. Perubahan di draf belum tampil di sini.";
    }

    /**
     * @return array<int, string>
     */
    private function opsiVersi(Semester $semester): array
    {
        return $this->opsiVersi[(int) $semester->getKey()] ??= app(RosterService::class)->opsiVersi($semester);
    }

    private function semesterDipilih(): ?Semester
    {
        $opsi = $this->opsiSemester();
        $id = array_key_exists((int) $this->semester, $opsi) ? (int) $this->semester : array_key_first($opsi);

        if ($id === null) {
            return null;
        }

        if (! array_key_exists($id, $this->semesterDimuat)) {
            $this->semesterDimuat[$id] = Semester::query()->with('tahunAjaran')->find($id);
        }

        return $this->semesterDimuat[$id];
    }

    /**
     * @return array<int, string>
     */
    public function opsiSemester(): array
    {
        return $this->opsiSemester ??= app(RosterService::class)->opsiSemester();
    }
}
