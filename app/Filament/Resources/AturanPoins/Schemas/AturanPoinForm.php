<?php

namespace App\Filament\Resources\AturanPoins\Schemas;

use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Services\AturanPoinService;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Schema;

/**
 * Aturan isian di sini hanya kemudahan; AturanPoinService yang memutuskan.
 * Saat membuat: kategori, kode, uraian, poin. Saat mengubah: hanya uraian
 * dan poin; kode dan kategori tampil sebagai keterangan. Pemicu otomatis dan
 * urutan tidak pernah ada di form: urutan diisi otomatis di akhir kategori.
 */
class AturanPoinForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('kategori_poin_id')
                    ->label('Kategori')
                    ->options(fn (): array => app(AturanPoinService::class)->pilihanKategori())
                    ->searchable()
                    ->placeholder('Pilih kategori')
                    ->helperText('Butir baru ditaruh di akhir kategori ini. Kategori saldo awal tidak tersedia.')
                    ->required()
                    ->visibleOn('create'),
                TextInput::make('kode')
                    ->label('Kode')
                    ->placeholder('I.A.9')
                    ->helperText('Huruf, angka, titik, atau strip, paling banyak 20 karakter. Disimpan dengan huruf besar. Kode tidak bisa diubah sesudah disimpan.')
                    ->required()
                    ->maxLength(20)
                    ->visibleOn('create'),
                TextEntry::make('kode_tampil')
                    ->label('Kode')
                    ->state(fn (?AturanPoin $record): ?string => $record?->kode)
                    ->visibleOn('edit'),
                TextEntry::make('kategori_tampil')
                    ->label('Kategori')
                    ->state(fn (?AturanPoin $record): ?string => $record?->kategori->label())
                    ->visibleOn('edit'),
                Textarea::make('uraian')
                    ->label('Uraian')
                    ->required()
                    ->rows(3)
                    ->maxLength(500),
                TextInput::make('poin')
                    ->label('Poin')
                    ->helperText('Bilangan bulat 1 sampai 100. Perubahan bobot tidak mengubah catatan yang sudah ada: catatan lama menyimpan salinan poinnya. Hanya catatan berikutnya yang memakai bobot baru.')
                    ->required()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(100),
            ]);
    }
}
