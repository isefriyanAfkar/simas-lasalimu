<?php

namespace App\Filament\Resources\KartuPresensis\Pages;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Services\KartuPresensiService;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\KartuPresensis\KartuPresensiResource;
use App\Filament\Support\GalatValidasi;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;

class ListKartuPresensis extends ListRecords
{
    protected static string $resource = KartuPresensiResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('tambahRfid')
                ->label('Tambah kartu RFID')
                ->icon(Heroicon::OutlinedIdentification)
                ->authorize(fn (): bool => self::pelaku()->can('create', KartuPresensi::class))
                ->schema([
                    ...self::isianPemegang(),
                    TextInput::make('kode')
                        ->label('Kode kartu')
                        ->helperText('Klik kolom ini, lalu tempelkan kartu ke pembaca RFID.')
                        ->required()
                        ->maxLength(100),
                ])
                ->action(function (array $data, Action $action): void {
                    $this->simpan($action, fn (): KartuPresensi => app(KartuPresensiService::class)->tambah(self::pelaku(), [...$data, 'jenis' => 'rfid']), 'Kartu RFID ditambahkan');
                }),
            Action::make('buatQr')
                ->label('Buat kartu QR')
                ->icon(Heroicon::OutlinedQrCode)
                ->authorize(fn (): bool => self::pelaku()->can('create', KartuPresensi::class))
                ->schema(self::isianPemegang())
                ->action(function (array $data, Action $action): void {
                    $this->simpan($action, fn (): KartuPresensi => app(KartuPresensiService::class)->tambah(self::pelaku(), [...$data, 'jenis' => 'qr']), 'Kartu QR dibuat. Buka "Lihat QR" untuk mencetaknya.');
                }),
        ];
    }

    /**
     * The group, then a searchable holder (active students by name or NIS,
     * active staff by name or NIP).
     *
     * @return list<Select>
     */
    public static function isianPemegang(): array
    {
        return [
            Select::make('kelompok')
                ->label('Pemegang')
                ->options(KelompokPresensi::options())
                ->default(KelompokPresensi::Siswa->value)
                ->selectablePlaceholder(false)
                ->required()
                ->live(),
            Select::make('pemegang_id')
                ->label('Nama')
                ->searchable()
                ->getSearchResultsUsing(fn (string $search, Get $get): array => app(KartuPresensiService::class)->cariPemegang(self::kelompokDari($get), $search))
                ->getOptionLabelUsing(fn (mixed $value, Get $get): ?string => is_numeric($value) ? app(KartuPresensiService::class)->labelPemegang(self::kelompokDari($get), (int) $value) : null)
                ->helperText('Ketik nama atau NIS/NIP.')
                ->required(),
        ];
    }

    /**
     * @param  callable(): KartuPresensi  $operasi
     */
    private function simpan(Action $action, callable $operasi, string $pesan): void
    {
        try {
            $operasi();
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
        }

        Notification::make()->success()->title($pesan)->send();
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
