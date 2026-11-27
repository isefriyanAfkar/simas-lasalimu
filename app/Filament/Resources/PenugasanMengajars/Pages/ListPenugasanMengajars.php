<?php

namespace App\Filament\Resources\PenugasanMengajars\Pages;

use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PenugasanMengajarService;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\PenugasanMengajars\PenugasanMengajarResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;

/**
 * "Salin dari semester sebelumnya" shows the summary of
 * PenugasanMengajarService::pratinjauSalin() for the chosen semester and
 * keeps its sidik; saving passes the sidik back, so a copy whose result
 * changed since the summary is refused.
 */
class ListPenugasanMengajars extends ListRecords
{
    protected static string $resource = PenugasanMengajarResource::class;

    /**
     * @var array<int, array<string, mixed>|string|null>
     */
    private array $pratinjauTerhitung = [];

    /**
     * @var array<string, string>
     */
    private const array KELOMPOK = [
        'disalin' => 'Disalin',
        'sudah_ada' => 'Sudah ada, dilewati',
        'rombel_tidak_ada' => 'Rombel tidak ada di tahun ajaran tujuan, dilewati',
        'guru_tidak_aktif' => 'Guru tidak aktif lagi, tidak disalin',
        'mapel_tidak_aktif' => 'Mata pelajaran tidak aktif atau berjenis pilihan, tidak disalin',
    ];

    protected function getHeaderActions(): array
    {
        return [
            Action::make('salin')
                ->label('Salin dari semester sebelumnya')
                ->icon(Heroicon::OutlinedDocumentDuplicate)
                ->color('gray')
                ->authorize('create', PenugasanMengajar::class)
                ->modalSubmitActionLabel('Salin')
                ->fillForm(function (): array {
                    $semesterId = app(PeriodeAkademik::class)->semesterAktif()?->id;

                    return ['semester_id' => $semesterId, 'sidik' => $this->sidik($semesterId)];
                })
                ->schema([
                    Select::make('semester_id')
                        ->label('Salin ke semester')
                        ->options(fn (): array => app(PenugasanMengajarService::class)->opsiSemester())
                        ->live()
                        ->afterStateUpdated(fn (mixed $state, Set $set) => $set('sidik', $this->sidik($state)))
                        ->required(),
                    Hidden::make('sidik'),
                    Html::make(fn (Get $get): HtmlString => self::ringkasan($get('semester_id'), $this->pratinjau($get('semester_id')))),
                ])
                ->action(function (array $data): void {
                    /** @var User $pelaku */
                    $pelaku = Filament::auth()->user();
                    $semester = Semester::query()->findOrFail($data['semester_id']);

                    try {
                        $jumlah = app(PenugasanMengajarService::class)->salin($pelaku, $semester, (string) ($data['sidik'] ?? ''));
                    } catch (PelanggaranAturanAkademik $exception) {
                        Notification::make()->danger()->title($exception->getMessage())->send();

                        return;
                    }

                    Notification::make()->success()->title("{$jumlah} penugasan disalin")->send();
                }),
            CreateAction::make(),
        ];
    }

    private function sidik(mixed $semesterId): string
    {
        $pratinjau = $this->pratinjau($semesterId);

        return is_array($pratinjau) ? $pratinjau['sidik'] : '';
    }

    /**
     * pratinjauSalin() for the semester, worked out once per request: the
     * form fill and the summary of one request share it. Not public, so
     * Livewire never carries it to the next request and a summary is never
     * stale. A refusal is kept as its message.
     *
     * @return array<string, mixed>|string|null
     */
    private function pratinjau(mixed $semesterId): array|string|null
    {
        if (! is_numeric($semesterId)) {
            return null;
        }

        if (array_key_exists((int) $semesterId, $this->pratinjauTerhitung)) {
            return $this->pratinjauTerhitung[(int) $semesterId];
        }

        $semester = Semester::query()->find((int) $semesterId);

        try {
            $hasil = $semester === null ? null : app(PenugasanMengajarService::class)->pratinjauSalin($semester);
        } catch (PelanggaranAturanAkademik $exception) {
            $hasil = $exception->getMessage();
        }

        return $this->pratinjauTerhitung[(int) $semesterId] = $hasil;
    }

    /**
     * The summary shown in the Salin modal, grouped as KELOMPOK. $pratinjau
     * is what pratinjauSalin() gave (or the message it refused with); it is
     * worked out here when not given.
     *
     * @param  array<string, mixed>|string|null  $pratinjau
     */
    public static function ringkasan(mixed $semesterId, array|string|null $pratinjau = null): HtmlString
    {
        $semester = is_numeric($semesterId) ? Semester::query()->find((int) $semesterId) : null;

        if ($semester === null) {
            return new HtmlString('');
        }

        if ($pratinjau === null) {
            try {
                $pratinjau = app(PenugasanMengajarService::class)->pratinjauSalin($semester);
            } catch (PelanggaranAturanAkademik $exception) {
                $pratinjau = $exception->getMessage();
            }
        }

        if (is_string($pratinjau)) {
            return new HtmlString('<p>'.e($pratinjau).'</p>');
        }

        if ($pratinjau['sumber'] === null) {
            return new HtmlString('<p>Tidak ada semester sebelumnya.</p>');
        }

        $html = '<p>Dari semester '.e($pratinjau['sumber']).'. Hanya penugasan yang belum diakhiri.</p>';

        foreach (self::KELOMPOK as $kunci => $judul) {
            $daftar = $pratinjau[$kunci];
            $html .= '<p class="mt-3 font-medium">'.e($judul).' ('.count($daftar).')</p>';

            if ($daftar !== []) {
                $html .= '<ul class="list-disc ps-5">'.implode('', array_map(fn (array $satu): string => '<li>'.e($satu['label']).'</li>', $daftar)).'</ul>';
            }
        }

        return new HtmlString($html);
    }
}
