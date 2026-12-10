<?php

namespace App\Filament\Resources\Ptks\Pages;

use App\Domains\Foundation\Enums\KertasKartuAkun;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Enums\PilihanAkunPtk;
use App\Domains\People\Services\AkunPtkService;
use App\Domains\People\Services\RencanaKartuAkun;
use App\Filament\Resources\Ptks\PtkResource;
use App\Filament\Support\UnduhKartuAkun;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListPtks extends ListRecords
{
    protected static string $resource = PtkResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            $this->aksiCetakKartuAkun(),
        ];
    }

    /**
     * "Cetak kartu akun": kartu massal guru dan staf aktif lewat
     * AkunPtkService. Dialognya menampilkan ringkasan dari
     * AkunPtkService::rencana untuk pilihan saat itu: jumlah akun, peringatan
     * terpisah kalau ada akun yang sudah aktif dipakai atau yang kartunya
     * masih berlaku, dan akun yang dilewati beserta alasannya. Hanya untuk
     * pemegang izin
     * AturUlangMassal:User.
     */
    private function aksiCetakKartuAkun(): Action
    {
        /** @var array<string, RencanaKartuAkun> $rencanaPerPilihan */
        $rencanaPerPilihan = [];
        $rencana = function (Get $get) use (&$rencanaPerPilihan): RencanaKartuAkun {
            $pilihan = PilihanAkunPtk::tryFrom((string) $get('pilihan')) ?? PilihanAkunPtk::BelumPernahMasuk;
            $ptkIds = array_values(array_map(intval(...), (array) $get('ptk')));
            $kunci = $pilihan->value.':'.implode(',', $ptkIds);

            return $rencanaPerPilihan[$kunci] ??= app(AkunPtkService::class)->rencana($this->pelaku(), $pilihan, $ptkIds);
        };

        return Action::make('cetakKartuAkun')
            ->label('Cetak kartu akun')
            ->icon(Heroicon::OutlinedIdentification)
            ->color('gray')
            ->authorize(fn (): bool => $this->pelaku()->can('AturUlangMassal:User'))
            ->modalHeading('Cetak kartu akun guru dan staf')
            ->modalDescription(UnduhKartuAkun::KETERANGAN)
            ->modalSubmitActionLabel('Buat kartu dan unduh PDF')
            ->schema([
                Radio::make('pilihan')
                    ->label('Siapa yang diberi kartu')
                    ->options(PilihanAkunPtk::options())
                    ->default(PilihanAkunPtk::BelumPernahMasuk->value)
                    ->required()
                    ->live(),
                Select::make('ptk')
                    ->label('Guru dan staf')
                    ->multiple()
                    ->searchable()
                    ->options(fn (): array => app(AkunPtkService::class)->pilihanPtk())
                    ->visible(fn (Get $get): bool => $get('pilihan') === PilihanAkunPtk::PerOrang->value)
                    ->required()
                    ->live(),
                UnduhKartuAkun::pilihanKertas(),
                Text::make(fn (Get $get): string => count($rencana($get)->akun).' akun akan diberi kartu.')
                    ->key('jumlah'),
                Text::make(fn (Get $get): ?string => $rencana($get)->peringatan())
                    ->key('peringatan')
                    ->color('danger')
                    ->visible(fn (Get $get): bool => $rencana($get)->peringatan() !== null),
                Text::make(fn (Get $get): ?string => $rencana($get)->peringatanKartuMasihBerlaku())
                    ->key('kartuMasihBerlaku')
                    ->color('warning')
                    ->visible(fn (Get $get): bool => $rencana($get)->peringatanKartuMasihBerlaku() !== null),
                Text::make(fn (Get $get): HtmlString => self::daftarDilewati($rencana($get)))
                    ->key('dilewati')
                    ->visible(fn (Get $get): bool => $rencana($get)->dilewati !== []),
            ])
            ->action(function (array $data): ?StreamedResponse {
                $pilihan = PilihanAkunPtk::from($data['pilihan']);
                $ptkIds = array_values(array_map(intval(...), (array) ($data['ptk'] ?? [])));

                return UnduhKartuAkun::unduh(
                    fn (): string => app(AkunPtkService::class)->cetak($this->pelaku(), $pilihan, $ptkIds, KertasKartuAkun::from($data['kertas'])),
                    'kartu-akun-'.app(WaktuSekolah::class)->sekarang()->format('Y-m-d-Hi').'.pdf',
                );
            });
    }

    private static function daftarDilewati(RencanaKartuAkun $rencana): HtmlString
    {
        $baris = array_map(fn (array $satu): string => e("{$satu['nama']}: {$satu['alasan']}"), $rencana->dilewati);

        return new HtmlString('Dilewati:<br>'.implode('<br>', $baris));
    }

    private function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
