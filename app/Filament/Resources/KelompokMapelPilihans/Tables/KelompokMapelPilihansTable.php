<?php

namespace App\Filament\Resources\KelompokMapelPilihans\Tables;

use App\Domains\Academic\Enums\JenisMapel;
use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Services\AktivitasAkademik;
use App\Domains\Academic\Services\KelompokMapelPilihanService;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PenugasanMengajarService;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Foundation\Models\User;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The semester filter starts on the active semester. Deleting is offered
 * only for the active semester or a later one, and the service refuses a
 * group with members. No bulk actions.
 */
class KelompokMapelPilihansTable
{
    public static function configure(Table $table): Table
    {
        $terbuka = app(PenugasanMengajarService::class)->pemeriksaSemesterTerbuka();

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => app(KelompokMapelPilihanService::class)->denganJumlahAnggotaAktif($query->with(['semester.tahunAjaran', 'mataPelajaran', 'ptk.user'])))
            ->defaultSort(fn (Builder $query): Builder => $query->orderBy('tingkat')->orderBy('mata_pelajaran_id')->orderBy('nama'))
            ->columns([
                TextColumn::make('nama')
                    ->label('Kelompok'),
                TextColumn::make('nomor')
                    ->label('Nomor')
                    ->tooltip('Nomor kelompok di roster, misalnya BIO 2. Tetap sejak kelompok dibuat.'),
                TextColumn::make('mapel')
                    ->label('Mata pelajaran')
                    ->state(fn (KelompokMapelPilihan $record): string => "{$record->mataPelajaran->kode} {$record->mataPelajaran->nama}"),
                TextColumn::make('tingkat')
                    ->label('Tingkat')
                    ->formatStateUsing(fn (Tingkat $state): string => $state->label()),
                TextColumn::make('guru')
                    ->label('Guru')
                    ->state(fn (KelompokMapelPilihan $record): string => $record->ptk->nama_lengkap),
                TextColumn::make('jp')
                    ->label('JP'),
                TextColumn::make('anggota')
                    ->label('Anggota aktif')
                    ->state(function (KelompokMapelPilihan $record): string {
                        $jumlah = (int) $record->getAttribute('anggota_aktif');

                        return $record->kapasitas === null ? "{$jumlah}, tanpa batas" : "{$jumlah} dari {$record->kapasitas}";
                    }),
            ])
            ->filters([
                SelectFilter::make('semester_id')
                    ->label('Semester')
                    ->options(fn (): array => Semester::query()->with('tahunAjaran')->orderByDesc('tanggal_mulai')->get()
                        ->mapWithKeys(fn (Semester $semester): array => [(int) $semester->getKey() => AktivitasAkademik::label($semester)])->all())
                    ->default(fn (): ?int => app(PeriodeAkademik::class)->semesterAktif()?->id),
                SelectFilter::make('tingkat')
                    ->label('Tingkat')
                    ->options(fn (): array => KelompokMapelPilihan::query()->distinct()->orderBy('tingkat')->pluck('tingkat')
                        ->mapWithKeys(fn (Tingkat $tingkat): array => [$tingkat->value => $tingkat->label()])->all()),
                SelectFilter::make('mata_pelajaran_id')
                    ->label('Mata pelajaran')
                    ->options(fn (): array => MataPelajaran::query()->where('jenis', JenisMapel::Pilihan->value)->urutanTampilan()->get()
                        ->mapWithKeys(fn (MataPelajaran $mapel): array => [(int) $mapel->getKey() => "{$mapel->kode} {$mapel->nama}"])->all()),
                SelectFilter::make('ptk_id')
                    ->label('Guru')
                    ->options(fn (): array => app(PenugasanMengajarService::class)->opsiGuru())
                    ->searchable(),
            ])
            ->recordActions([
                EditAction::make(),
                Action::make('hapus')
                    ->label('Hapus')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(fn (KelompokMapelPilihan $record): string => 'Kelompok '.AktivitasAkademik::label($record).' akan dihapus.')
                    ->authorize('delete')
                    ->visible(fn (KelompokMapelPilihan $record): bool => $terbuka($record->semester))
                    ->action(function (KelompokMapelPilihan $record): void {
                        /** @var User $pelaku */
                        $pelaku = Filament::auth()->user();

                        try {
                            app(KelompokMapelPilihanService::class)->hapus($pelaku, $record);
                        } catch (PelanggaranAturanAkademik $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title("Kelompok {$record->nama} dihapus")->send();
                    }),
            ]);
    }
}
