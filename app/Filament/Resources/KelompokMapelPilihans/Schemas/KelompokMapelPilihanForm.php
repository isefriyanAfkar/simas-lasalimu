<?php

namespace App\Filament\Resources\KelompokMapelPilihans\Schemas;

use App\Domains\Academic\Enums\JenisMapel;
use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Services\PenugasanMengajarService;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Filament\Resources\PenugasanMengajars\Schemas\PenugasanMengajarForm;
use App\Filament\Support\PesanPilihan;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

/**
 * Field rules here are only for convenience; KelompokMapelPilihanService
 * decides. Semester, tingkat and subject are chosen once, when the group is
 * created.
 */
class KelompokMapelPilihanForm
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
                    ->disabledOn('edit')
                    ->required(),
                Select::make('tingkat')
                    ->label('Tingkat')
                    ->options(fn (): array => Tingkat::optionsUntukJenjang(app(PengaturanSekolah::class)->jenjang))
                    ->disabledOn('edit')
                    ->required(),
                Select::make('mata_pelajaran_id')
                    ->label('Mata pelajaran pilihan')
                    ->options(fn (): array => MataPelajaran::query()->where('status_aktif', true)->where('jenis', JenisMapel::Pilihan->value)->urutanTampilan()->get()
                        ->mapWithKeys(fn (MataPelajaran $mapel): array => [(int) $mapel->getKey() => "{$mapel->kode} {$mapel->nama}"])->all())
                    ->getOptionLabelUsing(fn (mixed $value): ?string => ($mapel = MataPelajaran::query()->find($value)) === null ? null : "{$mapel->kode} {$mapel->nama}")
                    ->searchable()
                    ->disabledOn('edit')
                    ->required(),
                TextInput::make('nama')
                    ->label('Nama kelompok')
                    ->placeholder('BIO 1')
                    ->maxLength(30)
                    ->required(),
                Select::make('ptk_id')
                    ->label('Guru')
                    ->options(fn (): array => PenugasanMengajarForm::opsiGuru())
                    ->validationMessages(['in' => PesanPilihan::GURU])
                    ->searchable()
                    ->required(),
                TextInput::make('jp')
                    ->label('JP rencana per minggu')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(60)
                    ->required(),
                TextInput::make('kapasitas')
                    ->label('Kapasitas')
                    ->helperText('Boleh kosong. Hanya siswa aktif yang dihitung.')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(99),
            ]);
    }
}
