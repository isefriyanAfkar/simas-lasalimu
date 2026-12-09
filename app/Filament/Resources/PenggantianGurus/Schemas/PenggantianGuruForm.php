<?php

namespace App\Filament\Resources\PenggantianGurus\Schemas;

use App\Domains\Attendance\Enums\AlasanTidakTerlaksana;
use App\Domains\Attendance\Services\BlokPertemuan;
use App\Domains\Attendance\Services\PertemuanGuru;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Models\Ptk;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

/**
 * Form menunjuk guru pengganti. Pilihan guru asal, jam, dan pengganti
 * dibaca dari PertemuanGuru (guruBerjadwal, blokBisaDigantikan,
 * calonPengganti); aturan di sini hanya untuk kenyamanan, yang memutuskan
 * JurnalMengajarService::tunjukPengganti.
 */
class PenggantianGuruForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                DatePicker::make('tanggal')
                    ->label('Tanggal')
                    ->default(fn (): string => app(WaktuSekolah::class)->hariIni())
                    ->required()
                    ->live(),
                Select::make('ptk_asal_id')
                    ->label('Guru yang berhalangan')
                    ->options(fn (Get $get): array => self::guruBerjadwal($get('tanggal')))
                    ->required()
                    ->live(),
                Select::make('blok')
                    ->label('Jam mengajar')
                    ->options(fn (Get $get): array => collect(self::blokBisaDigantikan($get))
                        ->mapWithKeys(fn (BlokPertemuan $blok): array => [$blok->kunci() => "{$blok->jam()} · {$blok->pukul()} · {$blok->label()}"])
                        ->all())
                    ->required()
                    ->live(),
                Select::make('ptk_pengganti_id')
                    ->label('Guru pengganti')
                    ->options(function (Get $get): array {
                        $blok = collect(self::blokBisaDigantikan($get))->first(fn (BlokPertemuan $satu): bool => $satu->kunci() === $get('blok'));

                        return $blok === null ? [] : collect(app(PertemuanGuru::class)->calonPengganti($blok))
                            ->mapWithKeys(fn (Ptk $ptk): array => [$ptk->getKey() => $ptk->nama_lengkap])
                            ->all();
                    })
                    ->helperText('Guru yang sedang mengajar di jam itu tidak ditawarkan.')
                    ->required(),
                Select::make('alasan')
                    ->label('Alasan')
                    ->options(AlasanTidakTerlaksana::options())
                    ->required()
                    ->live(),
                Textarea::make('keterangan_alasan')
                    ->label('Keterangan alasan')
                    ->helperText('Wajib kalau alasannya lainnya.')
                    ->maxLength(500),
            ]);
    }

    /**
     * @return array<int, string>
     */
    private static function guruBerjadwal(mixed $tanggal): array
    {
        if (! is_string($tanggal) || $tanggal === '') {
            return [];
        }

        return collect(app(PertemuanGuru::class)->guruBerjadwal($tanggal))
            ->mapWithKeys(fn (Ptk $ptk): array => [$ptk->getKey() => $ptk->nama_lengkap])
            ->all();
    }

    /**
     * @return list<BlokPertemuan>
     */
    private static function blokBisaDigantikan(Get $get): array
    {
        $tanggal = $get('tanggal');
        $asal = Ptk::query()->find($get('ptk_asal_id'));

        if (! is_string($tanggal) || $tanggal === '' || $asal === null) {
            return [];
        }

        return app(PertemuanGuru::class)->blokBisaDigantikan($asal, $tanggal);
    }
}
