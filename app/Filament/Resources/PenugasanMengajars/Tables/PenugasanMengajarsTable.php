<?php

namespace App\Filament\Resources\PenugasanMengajars\Tables;

use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Services\AktivitasAkademik;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PenugasanMengajarService;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\JenisPtk;
use App\Domains\People\Models\Ptk;
use App\Filament\Support\GalatValidasi;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Text;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Saringan semester dimulai dari semester aktif. Ubah JP, Akhiri, dan Hapus
 * hanya ditawarkan untuk semester aktif atau sesudahnya (semester
 * sebelumnya hanya dibaca); PenugasanMengajarService tetap menolaknya.
 * Akhiri untuk penugasan yang dipakai roster menampilkan peringatannya
 * (PenugasanMengajarService::peringatanAkhiri) dengan kotak konfirmasi.
 * Tanpa aksi massal.
 */
class PenugasanMengajarsTable
{
    public static function configure(Table $table): Table
    {
        $terbuka = app(PenugasanMengajarService::class)->pemeriksaSemesterTerbuka();

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['semester.tahunAjaran', 'rombel', 'mataPelajaran', 'ptk.user']))
            ->defaultSort('id')
            ->columns([
                TextColumn::make('semester')
                    ->label('Semester')
                    ->state(fn (PenugasanMengajar $record): string => AktivitasAkademik::label($record->semester)),
                TextColumn::make('rombel.nama')
                    ->label('Rombel'),
                TextColumn::make('mapel')
                    ->label('Mata pelajaran')
                    ->state(fn (PenugasanMengajar $record): string => "{$record->mataPelajaran->kode} {$record->mataPelajaran->nama}"),
                TextColumn::make('guru')
                    ->label('Guru')
                    ->state(fn (PenugasanMengajar $record): string => $record->ptk->nama_lengkap),
                TextColumn::make('jp')
                    ->label('JP'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->state(fn (PenugasanMengajar $record): string => $record->tanggal_selesai === null ? 'Berjalan' : 'Selesai '.$record->tanggal_selesai->toDateString())
                    ->color(fn (PenugasanMengajar $record): string => $record->tanggal_selesai === null ? 'success' : 'gray')
                    ->description(fn (PenugasanMengajar $record): ?string => $record->catatan_selesai),
            ])
            ->filters([
                SelectFilter::make('semester_id')
                    ->label('Semester')
                    ->options(fn (): array => Semester::query()->with('tahunAjaran')->orderByDesc('tanggal_mulai')->get()
                        ->mapWithKeys(fn (Semester $semester): array => [(int) $semester->getKey() => AktivitasAkademik::label($semester)])->all())
                    ->default(fn (): ?int => app(PeriodeAkademik::class)->semesterAktif()?->id),
                SelectFilter::make('rombel_id')
                    ->label('Rombel')
                    ->options(fn (): array => Rombel::query()->with('tahunAjaran')->join('tahun_ajaran', 'tahun_ajaran.id', '=', 'rombel.tahun_ajaran_id')
                        ->orderByDesc('tahun_ajaran.tanggal_mulai')->urutanTampilan()->select('rombel.*')->get()
                        ->mapWithKeys(fn (Rombel $rombel): array => [(int) $rombel->getKey() => AktivitasAkademik::label($rombel)])->all())
                    ->searchable(),
                SelectFilter::make('ptk_id')
                    ->label('Guru')
                    ->options(fn (): array => Ptk::query()->with('user')->where('jenis_ptk', JenisPtk::Guru->value)->get()
                        ->sortBy(fn (Ptk $ptk): string => $ptk->user->name)
                        ->mapWithKeys(fn (Ptk $ptk): array => [(int) $ptk->getKey() => $ptk->nama_lengkap])->all())
                    ->searchable(),
                SelectFilter::make('mata_pelajaran_id')
                    ->label('Mata pelajaran')
                    ->options(fn (): array => MataPelajaran::query()->urutanTampilan()->get()
                        ->mapWithKeys(fn (MataPelajaran $mapel): array => [(int) $mapel->getKey() => "{$mapel->kode} {$mapel->nama}"])->all())
                    ->searchable(),
            ])
            ->recordActions([
                Action::make('ubahJp')
                    ->label('Ubah JP')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->authorize('update')
                    ->visible(fn (PenugasanMengajar $record): bool => $terbuka($record->semester) && $record->tanggal_selesai === null)
                    ->fillForm(fn (PenugasanMengajar $record): array => ['jp' => $record->jp])
                    ->schema([
                        TextInput::make('jp')->label('JP rencana per minggu')->integer()->minValue(1)->maxValue(60)->required(),
                    ])
                    ->action(function (PenugasanMengajar $record, array $data, Action $action): void {
                        try {
                            app(PenugasanMengajarService::class)->ubahJp(self::pelaku(), $record, $data['jp'] ?? null);
                        } catch (ValidationException $exception) {
                            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                        } catch (PelanggaranAturanAkademik $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title('JP diubah')->send();
                    }),
                Action::make('akhiri')
                    ->label('Akhiri')
                    ->icon(Heroicon::OutlinedStopCircle)
                    ->color('warning')
                    ->authorize('update')
                    ->visible(fn (PenugasanMengajar $record): bool => $terbuka($record->semester) && $record->tanggal_selesai === null)
                    ->modalDescription('Penugasan tetap tercatat sebagai riwayat. Guru pengganti ditambahkan sebagai penugasan baru.')
                    ->schema(function (PenugasanMengajar $record): array {
                        $peringatan = app(PenugasanMengajarService::class)->peringatanAkhiri($record);

                        return [
                            DatePicker::make('tanggal_selesai')->label('Tanggal selesai')->required(),
                            Textarea::make('catatan_selesai')->label('Catatan')->helperText('Misalnya: mutasi, cuti panjang.')->maxLength(500)->required(),
                            ...array_map(fn (string $baris): Text => Text::make($baris), $peringatan),
                            Checkbox::make('konfirmasi')
                                ->label('Saya paham, akhiri penugasan ini')
                                ->accepted()
                                ->visible($peringatan !== []),
                        ];
                    })
                    ->action(function (PenugasanMengajar $record, array $data, Action $action): void {
                        try {
                            app(PenugasanMengajarService::class)->akhiri(self::pelaku(), $record, $data);
                        } catch (ValidationException $exception) {
                            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                        } catch (PelanggaranAturanAkademik $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title('Penugasan diakhiri')->send();
                    }),
                Action::make('hapus')
                    ->label('Hapus')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription(fn (PenugasanMengajar $record): string => 'Penugasan '.AktivitasAkademik::label($record).' akan dihapus. Kalau guru berhenti mengajar, pakai Akhiri supaya riwayatnya tetap ada.')
                    ->authorize('delete')
                    ->visible(fn (PenugasanMengajar $record): bool => $terbuka($record->semester))
                    ->action(function (PenugasanMengajar $record): void {
                        try {
                            app(PenugasanMengajarService::class)->hapus(self::pelaku(), $record);
                        } catch (PelanggaranAturanAkademik $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title('Penugasan dihapus')->send();
                    }),
            ]);
    }

    private static function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
