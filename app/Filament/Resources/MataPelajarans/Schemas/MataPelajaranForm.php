<?php

namespace App\Filament\Resources\MataPelajarans\Schemas;

use App\Domains\Academic\Enums\JenisMapel;
use App\Domains\Academic\Enums\LayananMapel;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

/**
 * Field rules here are only for convenience; MataPelajaranService decides.
 * There is no status field: a new subject is always active, and the status
 * changes only through the Nonaktifkan and Aktifkan actions.
 */
class MataPelajaranForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('kode')
                    ->label('Kode')
                    ->placeholder('MTK')
                    ->helperText('2 sampai 10 huruf atau angka. Disimpan dengan huruf besar.')
                    ->required()
                    ->maxLength(10),
                TextInput::make('nama')
                    ->label('Nama')
                    ->required()
                    ->maxLength(100),
                Select::make('jenis')
                    ->label('Jenis')
                    ->options(JenisMapel::options())
                    ->default(JenisMapel::Umum->value)
                    ->helperText('Mapel pilihan diajarkan per kelompok siswa yang memilihnya, bukan per rombel.')
                    ->selectablePlaceholder(false)
                    ->live()
                    ->required(),
                Select::make('layanan')
                    ->label('Layanan')
                    ->options(LayananMapel::options())
                    ->placeholder('Bukan BK atau perpustakaan')
                    ->helperText('Guru yang mengajar mapel berlayanan BK bisa melihat alpa dan bolos semua rombel.')
                    ->visible(fn (Get $get): bool => $get('jenis') === JenisMapel::Layanan->value || $get('jenis') === JenisMapel::Layanan),
                TextInput::make('urutan')
                    ->label('Urutan')
                    ->helperText('Boleh kosong. Daftar diurutkan menurut urutan, lalu nama.')
                    ->integer()
                    ->minValue(0)
                    ->maxValue(65535),
            ]);
    }
}
