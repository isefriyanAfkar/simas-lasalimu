<?php

namespace App\Filament\Support;

use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Models\SuratKeluar;
use App\Domains\Persuratan\Services\RegisterSuratKeluar;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Definisi tabel register surat keluar yang dipakai dua halaman: Register
 * Surat Keluar di panel guru (petugas dan kepala sekolah) dan di panel admin
 * (operator dan super admin). Barisnya dibaca lewat
 * RegisterSuratKeluar::queryRegister (hanya yang bernomor; hak melihat
 * register dijaga di sana). Tanpa aksi tulis, tanpa ekspor. Surat Ditolak
 * dan Dicabut tetap tampil dan diberi label "tidak terpakai", karena nomor
 * yang sudah diberikan tidak pernah dipakai ulang.
 */
final class TabelRegisterSuratKeluar
{
    public static function atur(Table $table): Table
    {
        $register = app(RegisterSuratKeluar::class);

        return $table
            ->query(fn (): Builder => $register->queryRegister(self::pelaku()))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('tahun')->orderByDesc('urut'))
            ->columns([
                TextColumn::make('urut')
                    ->label('No. urut')
                    ->sortable(),
                TextColumn::make('tanggal_nomor')
                    ->label('Tanggal')
                    ->date('d M Y')
                    ->sortable(),
                TextColumn::make('nomor')
                    ->label('Nomor surat')
                    ->searchable(),
                TextColumn::make('alamat_penerima')
                    ->label('Penerima')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('hal')
                    ->label('Hal')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('status_label')
                    ->label('Status')
                    ->badge()
                    ->state(fn (SuratKeluar $record): string => $register->statusLabel($record))
                    ->color(fn (SuratKeluar $record): string => $register->warnaStatus($record)),
            ])
            ->filters([
                SelectFilter::make('tahun')
                    ->label('Tahun')
                    ->options(fn (): array => $register->pilihanTahun()),
                SelectFilter::make('kode_surat_id')
                    ->label('Kode surat')
                    ->options(fn (): array => $register->pilihanKode()),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(fn (): array => $register->pilihanStatus())
                    ->query(fn (Builder $query, array $data): Builder => $register->saringStatus($query, $data['value'] ?? null)),
            ])
            ->emptyStateHeading('Belum ada surat bernomor')
            ->emptyStateDescription('Surat keluar masuk ke register begitu diajukan dan mendapat nomor.');
    }

    private static function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
