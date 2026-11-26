<?php

namespace App\Filament\Resources\PenugasanMengajars\Schemas;

use App\Domains\Academic\Enums\JenisMapel;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Services\PenugasanMengajarService;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\People\Enums\JenisPtk;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

/**
 * Field rules here are only for convenience; PenugasanMengajarService
 * decides. One rombel and several subjects at once, so a rombel's first
 * timetable is not entered one subject at a time.
 */
class PenugasanMengajarForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                Select::make('semester_id')
                    ->label('Semester')
                    ->options(fn (): array => app(PenugasanMengajarService::class)->opsiSemester())
                    ->default(fn (): ?int => app(PeriodeAkademik::class)->semesterAktif()?->id)
                    ->live()
                    ->afterStateUpdated(fn (callable $set) => $set('rombel_id', null))
                    ->required(),
                Select::make('rombel_id')
                    ->label('Rombel')
                    ->options(fn (Get $get): array => self::opsiRombel($get('semester_id')))
                    ->required(),
                Repeater::make('baris')
                    ->label('Mata pelajaran')
                    ->columnSpanFull()
                    ->columns(3)
                    ->minItems(1)
                    ->defaultItems(1)
                    ->addActionLabel('Tambah mata pelajaran')
                    ->schema([
                        Select::make('mata_pelajaran_id')
                            ->label('Mata pelajaran')
                            ->options(fn (): array => self::opsiMapel())
                            ->searchable()
                            ->required(),
                        Select::make('ptk_id')
                            ->label('Guru')
                            ->options(fn (): array => self::opsiGuru())
                            ->searchable()
                            ->required(),
                        TextInput::make('jp')
                            ->label('JP rencana per minggu')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(60)
                            ->required(),
                    ]),
            ]);
    }

    /**
     * The rombel of the chosen semester's school year, in display order.
     *
     * @return array<int, string>
     */
    public static function opsiRombel(mixed $semesterId): array
    {
        $semester = is_numeric($semesterId) ? Semester::query()->find((int) $semesterId) : null;

        if ($semester === null) {
            return [];
        }

        return Rombel::query()
            ->where('tahun_ajaran_id', $semester->tahun_ajaran_id)
            ->urutanTampilan()
            ->get()
            ->mapWithKeys(fn (Rombel $rombel): array => [(int) $rombel->getKey() => $rombel->nama])
            ->all();
    }

    /**
     * Active subjects taught per rombel (every kind but pilihan), as
     * "MTK Matematika".
     *
     * @return array<int, string>
     */
    public static function opsiMapel(): array
    {
        return MataPelajaran::query()
            ->where('status_aktif', true)
            ->where('jenis', '!=', JenisMapel::Pilihan->value)
            ->urutanTampilan()
            ->get()
            ->mapWithKeys(fn (MataPelajaran $mapel): array => [(int) $mapel->getKey() => "{$mapel->kode} {$mapel->nama}"])
            ->all();
    }

    /**
     * Active teachers, by name, with their titles.
     *
     * @return array<int, string>
     */
    public static function opsiGuru(): array
    {
        return Ptk::query()
            ->with('user')
            ->where('jenis_ptk', JenisPtk::Guru->value)
            ->where('status', StatusPtk::Aktif->value)
            ->get()
            ->sortBy(fn (Ptk $ptk): string => $ptk->user->name)
            ->mapWithKeys(fn (Ptk $ptk): array => [(int) $ptk->getKey() => $ptk->nama_lengkap])
            ->all();
    }
}
