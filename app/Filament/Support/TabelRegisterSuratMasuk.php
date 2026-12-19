<?php

namespace App\Filament\Support;

use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Enums\SifatSurat;
use App\Domains\Persuratan\Models\SuratMasuk;
use App\Domains\Persuratan\Services\RegisterSuratMasuk;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Definisi tabel register surat masuk yang dipakai dua halaman: Surat Masuk
 * di panel guru (petugas menulis lewat aksi tambahan; kepala sekolah
 * membaca) dan Register Surat Masuk di panel admin (operator dan super
 * admin, hanya membaca). Barisnya dibaca lewat
 * RegisterSuratMasuk::queryRegister (hak melihat dijaga di sana). Tanpa
 * ekspor; nilai HP dan nama pengantar tidak masuk tabel selain nama
 * pengantar. Pindaian dibuka lewat rute berizin, tidak pernah URL publik.
 */
final class TabelRegisterSuratMasuk
{
    /**
     * @param  array<Action>  $aksiTambahan  aksi baris sesudah "Lihat pindaian"
     *                                       (aksi tulis petugas, hanya di panel guru)
     */
    public static function atur(Table $table, array $aksiTambahan = []): Table
    {
        $register = app(RegisterSuratMasuk::class);

        return $table
            ->query(fn (): Builder => $register->queryRegister(self::pelaku()))
            ->defaultSort(fn (Builder $query): Builder => $query->orderByDesc('tahun')->orderByDesc('urut'))
            ->columns([
                TextColumn::make('urut')
                    ->label('No. agenda')
                    ->state(fn (SuratMasuk $record): string => $register->nomorAgenda($record))
                    ->sortable(),
                TextColumn::make('tanggal_terima')
                    ->label('Diterima')
                    ->date('d M Y')
                    ->sortable(),
                TextColumn::make('nomor_surat')
                    ->label('Nomor surat')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('tanggal_surat')
                    ->label('Tanggal surat')
                    ->date('d M Y')
                    ->sortable(),
                TextColumn::make('instansi_pengirim')
                    ->label('Instansi pengirim')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('hal')
                    ->label('Hal')
                    ->searchable()
                    ->wrap(),
                TextColumn::make('sifat')
                    ->label('Sifat')
                    ->formatStateUsing(fn (SifatSurat $state): string => $state->label()),
                TextColumn::make('pengantar_nama')
                    ->label('Pengantar')
                    ->placeholder('—'),
                TextColumn::make('pindaian_ada')
                    ->label('Pindaian')
                    ->state(fn (SuratMasuk $record): string => $register->adaPindaian($record) ? 'Ada' : 'Belum ada')
                    ->badge()
                    ->color(fn (SuratMasuk $record): string => $register->adaPindaian($record) ? 'success' : 'gray'),
                TextColumn::make('status_label')
                    ->label('Status')
                    ->state(fn (SuratMasuk $record): string => $register->statusLabel($record))
                    ->badge()
                    ->color(fn (SuratMasuk $record): string => $register->warnaStatus($record))
                    ->description(fn (SuratMasuk $record): ?string => $register->keterangan($record)),
            ])
            ->filters([
                SelectFilter::make('tahun')
                    ->label('Tahun')
                    ->options(fn (): array => $register->pilihanTahun()),
                SelectFilter::make('sifat')
                    ->label('Sifat')
                    ->options(fn (): array => $register->pilihanSifat()),
                SelectFilter::make('status')
                    ->label('Status')
                    ->options(fn (): array => $register->pilihanStatus())
                    ->query(fn (Builder $query, array $data): Builder => $register->saringStatus($query, $data['value'] ?? null)),
                Filter::make('belum_ada_pindaian')
                    ->label('Belum ada pindaian')
                    ->toggle()
                    ->query(fn (Builder $query): Builder => $register->saringTanpaPindaian($query)),
            ])
            ->recordActions([
                Action::make('lihatPindaian')
                    ->label('Lihat pindaian')
                    ->icon(Heroicon::OutlinedEye)
                    ->color('gray')
                    ->visible(fn (SuratMasuk $record): bool => $register->adaPindaian($record))
                    ->url(fn (SuratMasuk $record): string => route('surat-masuk.pindaian', $record))
                    ->openUrlInNewTab(),
                ...$aksiTambahan,
            ])
            ->emptyStateHeading('Belum ada surat masuk')
            ->emptyStateDescription('Surat masuk yang dicatat petugas muncul di sini.');
    }

    private static function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
