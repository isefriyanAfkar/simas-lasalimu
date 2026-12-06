<?php

namespace App\Filament\Resources\Rombels\RelationManagers;

use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Academic\Services\PenugasanMengajarService;
use App\Domains\Academic\Services\WaliKelasService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Filament\Support\GalatValidasi;
use App\Filament\Support\PesanPilihan;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * The rombel's homeroom teacher and its history, through WaliKelasService.
 * Whoever may change the rombel may set, change and end it, while the
 * rombel's school year is the active one or later. A homeroom teacher who
 * is no longer active is never released by itself; the heading warns.
 */
class WaliKelasRelationManager extends RelationManager
{
    protected static string $relationship = 'waliKelas';

    protected static ?string $title = 'Wali kelas';

    protected static ?string $modelLabel = 'wali kelas';

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('view', $ownerRecord);
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->heading(fn (): string => $this->judul())
            ->description(fn (): ?string => app(WaliKelasService::class)->peringatan($this->rombel()))
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('ptk.user')->orderByDesc('tanggal_mulai')->orderByDesc('id'))
            ->paginated(false)
            ->columns([
                TextColumn::make('guru')
                    ->label('Guru')
                    ->state(fn (WaliKelas $record): string => $record->ptk->nama_lengkap),
                TextColumn::make('tanggal_mulai')
                    ->label('Mulai')
                    ->date('Y-m-d'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->state(fn (WaliKelas $record): string => $record->tanggal_selesai === null ? 'Aktif' : 'Selesai '.$record->tanggal_selesai->toDateString())
                    ->color(fn (WaliKelas $record): string => $record->tanggal_selesai === null ? 'success' : 'gray'),
                TextColumn::make('catatan')
                    ->label('Catatan')
                    ->placeholder('—'),
            ])
            ->headerActions([
                Action::make('tetapkan')
                    ->label('Tetapkan wali kelas')
                    ->icon(Heroicon::OutlinedUserPlus)
                    ->authorize(fn (): bool => $this->bolehUbah())
                    ->visible(fn (): bool => $this->bolehUbah() && app(WaliKelasService::class)->waliAktif($this->rombel()) === null)
                    ->fillForm(fn (): array => ['tanggal_mulai' => $this->rombel()->tahunAjaran->tanggal_mulai->toDateString()])
                    ->schema([
                        Select::make('ptk_id')->label('Guru')->options(fn (): array => app(PenugasanMengajarService::class)->opsiGuru())->validationMessages(['in' => PesanPilihan::GURU])->searchable()->required(),
                        DatePicker::make('tanggal_mulai')->label('Mulai')->required(),
                    ])
                    ->action(function (array $data, Action $action): void {
                        try {
                            app(WaliKelasService::class)->tetapkan($this->pelaku(), $this->rombel(), $data);
                        } catch (ValidationException $exception) {
                            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                        } catch (PelanggaranAturanAkademik $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title('Wali kelas ditetapkan')->send();
                    }),
                Action::make('ganti')
                    ->label('Ganti wali kelas')
                    ->icon(Heroicon::OutlinedArrowsRightLeft)
                    ->authorize(fn (): bool => $this->bolehUbah())
                    ->visible(fn (): bool => $this->bolehUbah() && app(WaliKelasService::class)->waliAktif($this->rombel()) !== null)
                    ->modalDescription('Wali kelas sekarang diakhiri dan wali kelas baru dimulai pada tanggal yang sama. Riwayatnya tetap tercatat.')
                    ->fillForm(fn (): array => ['tanggal' => app(WaktuSekolah::class)->hariIni()])
                    ->schema([
                        Select::make('ptk_id')->label('Wali kelas baru')->options(fn (): array => app(PenugasanMengajarService::class)->opsiGuru())->validationMessages(['in' => PesanPilihan::GURU])->searchable()->required(),
                        DatePicker::make('tanggal')->label('Tanggal ganti')->required(),
                        Textarea::make('catatan')->label('Alasan')->helperText('Misalnya: wali lama mutasi.')->maxLength(500)->required(),
                    ])
                    ->action(function (array $data, Action $action): void {
                        try {
                            app(WaliKelasService::class)->ganti($this->pelaku(), $this->rombel(), $data);
                        } catch (ValidationException $exception) {
                            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                        } catch (PelanggaranAturanAkademik $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title('Wali kelas diganti')->send();
                    }),
            ])
            ->recordActions([
                Action::make('akhiri')
                    ->label('Akhiri')
                    ->icon(Heroicon::OutlinedStopCircle)
                    ->color('warning')
                    ->authorize(fn (): bool => $this->bolehUbah())
                    ->visible(fn (WaliKelas $record): bool => $this->bolehUbah() && $record->tanggal_selesai === null)
                    ->fillForm(fn (): array => ['tanggal_selesai' => app(WaktuSekolah::class)->hariIni()])
                    ->schema([
                        DatePicker::make('tanggal_selesai')->label('Tanggal selesai')->required(),
                        Textarea::make('catatan')->label('Alasan')->maxLength(500)->required(),
                    ])
                    ->action(function (WaliKelas $record, array $data, Action $action): void {
                        try {
                            app(WaliKelasService::class)->akhiri($this->pelaku(), $record, $data);
                        } catch (ValidationException $exception) {
                            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                        } catch (PelanggaranAturanAkademik $exception) {
                            Notification::make()->danger()->title($exception->getMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title('Wali kelas diakhiri')->send();
                    }),
            ])
            ->toolbarActions([]);
    }

    /**
     * "Wali kelas: Hafida, S.Pd.", or "Wali kelas: belum ada".
     */
    private function judul(): string
    {
        $wali = app(WaliKelasService::class)->waliAktif($this->rombel());

        return 'Wali kelas: '.($wali === null ? 'belum ada' : $wali->ptk->nama_lengkap);
    }

    private function bolehUbah(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('update', $this->rombel()) && app(WaliKelasService::class)->terbuka($this->rombel());
    }

    private function rombel(): Rombel
    {
        /** @var Rombel $rombel */
        $rombel = $this->getOwnerRecord();

        return $rombel;
    }

    private function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
