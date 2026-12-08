<?php

namespace App\Filament\Pages;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\AktivitasAkademik;
use App\Domains\Academic\Services\JadwalPelajaran;
use App\Domains\Academic\Services\JamPelajaran;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PilihanSel;
use App\Domains\Academic\Services\RosterMingguan;
use App\Domains\Academic\Services\RosterService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Filament\Support\GalatValidasi;
use App\Filament\Support\PesanPilihan;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use UnitEnum;

/**
 * Kisi penyusun draf roster sebuah semester (semester aktif atau
 * sesudahnya, bawaan semester aktif). Baris: hari yang punya pola di jadwal
 * mingguan yang berlaku pada tanggal jadwal jam acuan
 * (JamPelajaran::mingguanPada; bawaannya tanggal terbit paling awal), lalu
 * slotnya, dengan upacara, apel, dan istirahat sebagai baris pemisah.
 * Kolom: rombel per tingkat, ditambah kolom "Pilihan" untuk tingkat yang
 * punya kelompok mapel pilihan; satu sel Pilihan boleh memuat beberapa
 * kelompok, masing-masing satu baris.
 *
 * Isi dibaca lewat JadwalPelajaran::versi; kolom, sel bentrok, dan panel
 * Belum terjadwal lewat RosterService (kolomKisi, bentrokSel,
 * belumTerjadwal). Isi sel lewat RosterService::pilihanSel dan aturBlok,
 * Kosongkan lewat hapusEntri; setiap simpan diperiksa ulang di Service di
 * bawah kunci draf, lalu kisi dimuat ulang. wire:poll 60 detik menampilkan
 * perubahan pengguna lain. Tautan "Lihat jadwal draf ini" membuka Lihat
 * Jadwal pada draf itu. Akses mengikuti VersiRosterPolicy (lihat:
 * viewAny, mengisi: update); dikecualikan dari izin halaman Shield.
 */
class SusunRoster extends Page
{
    protected string $view = 'filament.pages.susun-roster';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPencilSquare;

    protected static string|UnitEnum|null $navigationGroup = 'Jadwal';

    protected static ?int $navigationSort = 50;

    protected static ?string $navigationLabel = 'Susun Roster';

    protected static ?string $title = 'Susun Roster';

    protected static ?string $slug = 'susun-roster';

    /**
     * Id semester pilihan, dari URL.
     */
    #[Url]
    public ?string $semester = null;

    /**
     * Tanggal jadwal jam acuan (Y-m-d), dari URL.
     */
    #[Url]
    public ?string $acuan = null;

    /**
     * Isi draf, dibaca sekali per permintaan dan lagi sesudah perubahan.
     */
    private ?RosterMingguan $roster = null;

    /**
     * @var array<int, string>|null
     */
    private ?array $opsiSemester = null;

    /**
     * Semester pilihan per id, dibaca sekali per permintaan.
     *
     * @var array<int, Semester|null>
     */
    private array $semesterDimuat = [];

    /**
     * Draf semester pilihan per permintaan; false berarti belum dibaca.
     */
    private VersiRoster|false|null $draf = false;

    /**
     * Kolom kisi semester pilihan, dibaca sekali per permintaan.
     *
     * @var list<array{tingkat: Tingkat, rombel: list<Rombel>, pilihan: bool}>|null
     */
    private ?array $kolom = null;

    /**
     * Pilihan sel per "hari-jam-kolom", dibaca sekali per permintaan.
     *
     * @var array<string, array<string, PilihanSel>>
     */
    private array $pilihan = [];

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('viewAny', VersiRoster::class);
    }

    /**
     * Semester baru memakai tanggal terbit paling awal semester itu sebagai
     * tanggal jadwal jam acuan.
     */
    public function updatedSemester(): void
    {
        $this->acuan = null;
        $this->acuan = $this->tanggalAcuan();
    }

    public function mount(): void
    {
        $this->semester = (string) ($this->semesterDipilih()?->getKey() ?? '');
        $this->acuan = $this->tanggalAcuan();
    }

    /**
     * Tautan ke Lihat Jadwal pada versi draf yang sedang disusun; tidak ada
     * kalau semester itu belum punya draf.
     *
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('lihatJadwalDraf')
                ->label('Lihat jadwal draf ini')
                ->icon(Heroicon::OutlinedCalendarDays)
                ->color('gray')
                ->visible(fn (): bool => $this->drafDipilih() !== null)
                ->url(fn (): ?string => ($draf = $this->drafDipilih()) === null ? null : LihatJadwal::getUrl(['semester' => $draf->semester_id, 'versi' => $draf->getKey()])),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $semester = $this->semesterDipilih();
        $draf = $this->drafDipilih();
        $dasar = ['opsiSemester' => $this->opsiSemester(), 'draf' => $draf];

        if ($semester === null) {
            return [...$dasar, 'pesanKosong' => 'Belum ada semester aktif. Aktifkan tahun ajaran dulu.'];
        }

        if ($draf === null) {
            return [...$dasar, 'pesanKosong' => 'Belum ada draf roster '.AktivitasAkademik::label($semester).'. Buat draf di halaman Roster Pelajaran.'];
        }

        $roster = $this->roster ??= app(JadwalPelajaran::class)->versi($draf);
        $belum = [];

        foreach (app(RosterService::class)->belumTerjadwal($draf) as $kurang) {
            $belum[$kurang->kelompok][] = $kurang;
        }

        return [
            ...$dasar,
            'pesanKosong' => null,
            'judul' => 'Draf roster '.AktivitasAkademik::label($semester),
            'roster' => $roster,
            'hari' => app(JamPelajaran::class)->mingguanPada($this->tanggalAcuan()),
            'kolom' => $this->kolomKisi($semester),
            'bentrok' => app(RosterService::class)->bentrokSel($roster),
            'belum' => $belum,
            'bolehMengisi' => $this->bolehMengisi(),
        ];
    }

    public function isiSelAction(): Action
    {
        return Action::make('isiSel')
            ->label('Isi jam')
            ->authorize(fn (): bool => $this->bolehMengisi())
            ->modalHeading(fn (array $arguments): string => $this->judulSel($arguments))
            ->modalSubmitActionLabel('Simpan')
            ->fillForm(['jumlah' => 1])
            ->schema(fn (array $arguments): array => [
                Radio::make('sumber')
                    ->label('Isi')
                    ->options(fn (): array => array_map(fn (PilihanSel $pilihan): string => "{$pilihan->label} · {$pilihan->terisi} dari {$pilihan->jp} jam", $this->pilihanSel($arguments)))
                    ->descriptions(fn (): array => array_filter(array_map(fn (PilihanSel $pilihan): string => implode(' ', $pilihan->alasan), $this->pilihanSel($arguments))))
                    ->disableOptionWhen(fn (string $value): bool => ! ($this->pilihanSel($arguments)[$value] ?? null)?->tersedia())
                    ->validationMessages(['in' => PesanPilihan::BAWAAN])
                    ->required(),
                Select::make('jumlah')
                    ->label('Jumlah jam berurutan')
                    ->options([1 => '1 jam', 2 => '2 jam', 3 => '3 jam', 4 => '4 jam'])
                    ->selectablePlaceholder(false)
                    ->required(),
            ])
            ->action(function (array $data, array $arguments, Action $action): void {
                $sel = $this->sel($arguments);
                $draf = $this->drafDipilih();
                $statePath = 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data';
                $pilihan = $this->pilihanSel($arguments)[(string) ($data['sumber'] ?? '')] ?? null;

                if ($sel === null || $draf === null || $pilihan === null) {
                    throw ValidationException::withMessages(["{$statePath}.sumber" => PesanPilihan::BAWAAN]);
                }

                try {
                    $entri = app(RosterService::class)->aturBlok($this->pelaku(), $draf, $sel['hari'], $sel['jam'], $data['jumlah'] ?? null, $pilihan->sumber, $this->tanggalAcuan());
                } catch (ValidationException $exception) {
                    $galat = $exception->errors();

                    if (array_key_exists('jam_ke', $galat)) {
                        $galat['jumlah'] = [...($galat['jumlah'] ?? []), ...$galat['jam_ke']];
                        unset($galat['jam_ke']);
                    }

                    throw GalatValidasi::prefix(ValidationException::withMessages($galat), $statePath);
                } catch (PelanggaranAturanAkademik $exception) {
                    $this->muatUlang();
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return;
                }

                $jamKe = array_map(fn (EntriRoster $satu): int => $satu->jam_ke, $entri);
                $rentang = min($jamKe) === max($jamKe) ? (string) min($jamKe) : min($jamKe).' sampai '.max($jamKe);
                $this->muatUlang();
                Notification::make()->success()->title("{$sel['hari']->label()} jam ke-{$rentang} diisi")->send();
            });
    }

    public function kosongkanSelAction(): Action
    {
        return Action::make('kosongkanSel')
            ->label('Kosongkan')
            ->color('danger')
            ->requiresConfirmation()
            ->authorize(fn (): bool => $this->bolehMengisi())
            ->modalHeading('Kosongkan jam ini?')
            ->modalDescription(function (array $arguments): ?string {
                $entri = $this->entriSel($arguments);

                return $entri === null ? null : app(RosterService::class)->labelSumber($entri->penugasanMengajar ?? $entri->kelompokMapelPilihan).' dikeluarkan dari jam ini.';
            })
            ->modalSubmitActionLabel('Kosongkan')
            ->action(function (array $arguments): void {
                $entri = $this->entriSel($arguments);

                try {
                    app(RosterService::class)->hapusEntri($this->pelaku(), $entri ?? throw PelanggaranAturanAkademik::isiJamSudahBerubah());
                } catch (PelanggaranAturanAkademik $exception) {
                    $this->muatUlang();
                    Notification::make()->danger()->title($exception->getMessage())->send();

                    return;
                }

                $this->muatUlang();
                Notification::make()->success()->title("{$entri->hari->label()} jam ke-{$entri->jam_ke} dikosongkan")->send();
            });
    }

    /**
     * Isi singkat sebuah sel: "MTK 3" (kode mapel dan nomor guru) atau label
     * kelompok yang sama dengan Lihat Jadwal dan cetakan, "BIO 2 (25)"
     * (RosterMingguan::labelKelompok). Guru tanpa kode tampil "–".
     */
    public function labelSel(EntriRoster $entri): string
    {
        $penugasan = $entri->penugasanMengajar;

        if ($penugasan !== null) {
            return $penugasan->mataPelajaran->kode.' '.self::nomorGuru($penugasan->ptk->kode);
        }

        $kelompok = $entri->kelompokMapelPilihan;

        return $kelompok === null ? '' : (string) $this->roster()?->labelKelompok($kelompok);
    }

    /**
     * Kode guru, atau "–" kalau kosong (null, "", atau hanya spasi), sama
     * dengan aturan DokumenRoster.
     */
    private static function nomorGuru(?string $kode): string
    {
        $kode = trim((string) $kode);

        return $kode === '' ? '–' : $kode;
    }

    /**
     * Label lengkap sebuah isi untuk tooltip: "X-A Matematika (Hafida)".
     */
    public function labelLengkap(EntriRoster $entri): string
    {
        $sumber = $entri->penugasanMengajar ?? $entri->kelompokMapelPilihan;

        return $sumber === null ? '' : app(RosterService::class)->labelSumber($sumber);
    }

    /**
     * "07:00" menjadi "07.00".
     */
    public static function jam(string $waktu): string
    {
        return str_replace(':', '.', $waktu);
    }

    private function bolehMengisi(): bool
    {
        $draf = $this->drafDipilih();

        return $draf !== null && $this->pelaku()->can('update', $draf);
    }

    private function roster(): ?RosterMingguan
    {
        $draf = $this->drafDipilih();

        if ($draf === null) {
            return null;
        }

        return $this->roster ??= app(JadwalPelajaran::class)->versi($draf);
    }

    private function muatUlang(): void
    {
        $this->roster = null;
        $this->draf = false;
        $this->pilihan = [];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, PilihanSel> "p5" (penugasan id 5) atau "k2" (kelompok id 2) => pilihan
     */
    private function pilihanSel(array $arguments): array
    {
        $sel = $this->sel($arguments);
        $draf = $this->drafDipilih();

        if ($sel === null || $draf === null) {
            return [];
        }

        $kunci = RosterService::kunciSel($sel['hari'], $sel['jam'], $sel['kolom']);

        if (! array_key_exists($kunci, $this->pilihan)) {
            $daftar = app(RosterService::class)->pilihanSel($draf, $sel['hari'], $sel['jam'], $sel['kolom']);
            usort($daftar, fn (PilihanSel $a, PilihanSel $b): int => [! $a->tersedia(), $a->label] <=> [! $b->tersedia(), $b->label]);
            $this->pilihan[$kunci] = [];

            foreach ($daftar as $pilihan) {
                $this->pilihan[$kunci][($pilihan->sumber instanceof PenugasanMengajar ? 'p' : 'k').$pilihan->sumber->getKey()] = $pilihan;
            }
        }

        return $this->pilihan[$kunci];
    }

    /**
     * Hari, jam ke-, dan kolom dari argumen aksi; null kalau tidak sah.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{hari: Hari, jam: int, kolom: Rombel|Tingkat}|null
     */
    private function sel(array $arguments): ?array
    {
        $hari = Hari::tryFrom((int) ($arguments['hari'] ?? 0));
        $jamKe = (int) ($arguments['jam'] ?? 0);
        $kolom = (string) ($arguments['kolom'] ?? '');
        $semester = $this->semesterDipilih();

        if ($hari === null || $jamKe < 1 || $semester === null) {
            return null;
        }

        if (str_starts_with($kolom, 't')) {
            $tingkat = Tingkat::tryFrom((int) substr($kolom, 1));

            return $tingkat === null ? null : ['hari' => $hari, 'jam' => $jamKe, 'kolom' => $tingkat];
        }

        foreach ($this->kolomKisi($semester) as $satuTingkat) {
            foreach ($satuTingkat['rombel'] as $rombel) {
                if ($kolom === "r{$rombel->getKey()}") {
                    return ['hari' => $hari, 'jam' => $jamKe, 'kolom' => $rombel];
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function judulSel(array $arguments): string
    {
        $sel = $this->sel($arguments);

        if ($sel === null) {
            return 'Isi jam';
        }

        $kolom = $sel['kolom'] instanceof Rombel ? $sel['kolom']->nama : 'Pilihan '.$sel['kolom']->label();

        return "{$sel['hari']->label()} jam ke-{$sel['jam']} · {$kolom}";
    }

    /**
     * Entri yang akan dikosongkan, dicari di isi draf sekarang; null kalau
     * sudah tidak ada.
     *
     * @param  array<string, mixed>  $arguments
     */
    private function entriSel(array $arguments): ?EntriRoster
    {
        $hari = Hari::tryFrom((int) ($arguments['hari'] ?? 0));

        if ($hari === null) {
            return null;
        }

        foreach ($this->roster()?->di($hari, (int) ($arguments['jam'] ?? 0)) ?? [] as $entri) {
            if ((int) $entri->getKey() === (int) ($arguments['entri'] ?? 0)) {
                return $entri;
            }
        }

        return null;
    }

    /**
     * @return list<array{tingkat: Tingkat, rombel: list<Rombel>, pilihan: bool}>
     */
    private function kolomKisi(Semester $semester): array
    {
        return $this->kolom ??= app(RosterService::class)->kolomKisi($semester);
    }

    private function drafDipilih(): ?VersiRoster
    {
        if ($this->draf === false) {
            $semester = $this->semesterDipilih();
            $this->draf = $semester === null ? null : app(RosterService::class)->draf($semester);
        }

        return $this->draf;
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
     * Tanggal jadwal jam acuan yang sah, atau tanggal terbit paling awal
     * semester pilihan (hari ini kalau belum ada semester).
     */
    private function tanggalAcuan(): string
    {
        if (Validator::make(['acuan' => $this->acuan], ['acuan' => ['required', 'date_format:Y-m-d']])->passes()) {
            return (string) $this->acuan;
        }

        $semester = $this->semesterDipilih();

        return $semester === null ? app(WaktuSekolah::class)->hariIni() : app(RosterService::class)->tanggalTerbitTerawal($semester);
    }

    /**
     * @return array<int, string>
     */
    public function opsiSemester(): array
    {
        return $this->opsiSemester ??= app(RosterService::class)->opsiSemester();
    }

    private function pelaku(): User
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            abort(403);
        }

        return $user;
    }
}
