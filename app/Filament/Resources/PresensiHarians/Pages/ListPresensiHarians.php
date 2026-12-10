<?php

namespace App\Filament\Resources\PresensiHarians\Pages;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Services\KartuPresensiService;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Filament\Resources\PresensiHarians\PresensiHarianResource;
use App\Filament\Support\GalatValidasi;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

class ListPresensiHarians extends ListRecords
{
    protected static string $resource = PresensiHarianResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('manual')
                ->label('Presensi manual')
                ->icon(Heroicon::OutlinedPencilSquare)
                ->authorize(fn (): bool => self::pelaku()->can('create', PresensiHarian::class))
                ->modalDescription('Untuk yang belum punya catatan pada tanggal itu. Catatan yang sudah ada diubah lewat Koreksi.')
                ->fillForm(fn (): array => [
                    'tanggal' => app(WaktuSekolah::class)->hariIni(),
                    'kelompok' => KelompokPresensi::Siswa->value,
                    'status' => StatusPresensi::Hadir->value,
                    'jam_masuk' => app(WaktuSekolah::class)->sekarang()->format('H:i'),
                ])
                ->schema([
                    DatePicker::make('tanggal')
                        ->label('Tanggal')
                        ->required(),
                    Select::make('kelompok')
                        ->label('Kelompok')
                        ->options(KelompokPresensi::options())
                        ->selectablePlaceholder(false)
                        ->required()
                        ->live(),
                    Select::make('orang_id')
                        ->label('Nama')
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $search, Get $get): array => app(KartuPresensiService::class)->cariPemegang(self::kelompokDari($get), $search, termasukSiswaTidakAktif: true))
                        ->getOptionLabelUsing(fn (mixed $value, Get $get): ?string => is_numeric($value) ? app(KartuPresensiService::class)->labelPemegang(self::kelompokDari($get), (int) $value) : null)
                        ->helperText('Ketik nama atau NIS/NIP.')
                        ->required(),
                    Select::make('status')
                        ->label('Status')
                        ->options([
                            StatusPresensi::Hadir->value => StatusPresensi::Hadir->label(),
                            StatusPresensi::Izin->value => StatusPresensi::Izin->label(),
                            StatusPresensi::Sakit->value => StatusPresensi::Sakit->label(),
                        ])
                        ->selectablePlaceholder(false)
                        ->required()
                        ->live(),
                    TimePicker::make('jam_masuk')
                        ->label('Jam masuk')
                        ->seconds(false)
                        ->helperText('Bawaannya jam saat ini. Ubah kalau siswa datang lebih awal.')
                        ->visible(fn (Get $get): bool => $get('status') === StatusPresensi::Hadir->value),
                    TextInput::make('keterangan')
                        ->label('Keterangan')
                        ->maxLength(500),
                ])
                ->action(function (array $data, Action $action): void {
                    try {
                        app(PresensiGerbangService::class)->catatManual(self::pelaku(), $data);
                    } catch (ValidationException $exception) {
                        throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                    }

                    Notification::make()->success()->title('Presensi dicatat')->send();
                }),
        ];
    }

    private static function kelompokDari(Get $get): KelompokPresensi
    {
        return KelompokPresensi::tryFrom((string) $get('kelompok')) ?? KelompokPresensi::Siswa;
    }

    private static function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
