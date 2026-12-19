<?php

namespace App\Filament\Resources\KodeSurats\Schemas;

use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

/**
 * Aturan field di sini hanya untuk kenyamanan; KodeSuratService yang
 * memutuskan. Tidak ada field status: kode baru selalu aktif, dan status
 * hanya berubah lewat aksi Nonaktifkan dan Aktifkan.
 */
class KodeSuratForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('kode')
                    ->label('Kode')
                    ->placeholder('421.3')
                    ->helperText('Angka yang dipisah titik, tanpa garis miring. Kode ikut membentuk nomor surat.')
                    ->required()
                    ->maxLength(20),
                TextInput::make('nama')
                    ->label('Nama klasifikasi')
                    ->required()
                    ->maxLength(150),
            ]);
    }
}
