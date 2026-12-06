<?php

namespace App\Filament\Pages;

use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Services\AktivitasAkademik;
use App\Domains\Academic\Services\PenugasanGuru;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Models\Ptk;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * The teaching load per teacher for one semester (the active one by
 * default), read through PenugasanGuru::queryBebanMengajar(): JP of running
 * assignments and of groups, their total, and a flag for certified teachers
 * below PenugasanGuru::BATAS_JP_SERTIFIKASI. Read only. Open to whoever may
 * see teaching assignments; excluded from Shield's page permissions.
 */
class RekapBebanMengajar extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static string|UnitEnum|null $navigationGroup = 'Kurikulum';

    protected static ?int $navigationSort = 50;

    protected static ?string $navigationLabel = 'Rekap Beban Mengajar';

    protected static ?string $title = 'Rekap Beban Mengajar';

    protected static ?string $slug = 'rekap-beban-mengajar';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('viewAny', PenugasanMengajar::class);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->queryBeban())
            ->paginated(false)
            ->columns([
                TextColumn::make('guru')
                    ->label('Guru')
                    ->state(fn (Ptk $record): string => $record->nama_lengkap),
                TextColumn::make('sertifikasi')
                    ->label('Sertifikasi')
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Ya' : 'Belum'),
                TextColumn::make('jp_penugasan')
                    ->label('JP rombel')
                    ->state(fn (Ptk $record): int => PenugasanGuru::baris($record)['jp_penugasan']),
                TextColumn::make('jp_kelompok')
                    ->label('JP kelompok pilihan')
                    ->state(fn (Ptk $record): int => PenugasanGuru::baris($record)['jp_kelompok']),
                TextColumn::make('total')
                    ->label('Total JP')
                    ->weight('bold')
                    ->state(fn (Ptk $record): int => PenugasanGuru::baris($record)['total']),
                TextColumn::make('keterangan')
                    ->label('Keterangan')
                    ->badge()
                    ->color('warning')
                    ->state(fn (Ptk $record): ?string => PenugasanGuru::baris($record)['di_bawah_24'] ? 'Di bawah '.PenugasanGuru::BATAS_JP_SERTIFIKASI.' JP' : null),
            ])
            ->filters([
                SelectFilter::make('semester_id')
                    ->label('Semester')
                    ->options(fn (): array => Semester::query()->with('tahunAjaran')->orderByDesc('tanggal_mulai')->get()
                        ->mapWithKeys(fn (Semester $semester): array => [(int) $semester->getKey() => AktivitasAkademik::label($semester)])->all())
                    ->default(fn (): ?int => app(PeriodeAkademik::class)->semesterAktif()?->id)
                    ->query(fn (Builder $query): Builder => $query),
            ]);
    }

    /**
     * @return Builder<Ptk>
     */
    private function queryBeban(): Builder
    {
        $pilihan = $this->tableFilters['semester_id']['value'] ?? null;
        $semester = is_numeric($pilihan)
            ? Semester::query()->find((int) $pilihan)
            : app(PeriodeAkademik::class)->semesterAktif();

        return $semester === null
            ? Ptk::query()->whereRaw('1 = 0')
            : app(PenugasanGuru::class)->queryBebanMengajar($semester);
    }
}
