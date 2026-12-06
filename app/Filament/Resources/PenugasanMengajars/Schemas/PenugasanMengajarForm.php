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
use App\Filament\Support\PesanPilihan;
use Closure;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

/**
 * Aturan isian di sini hanya untuk kemudahan; PenugasanMengajarService yang
 * memutuskan. Satu rombel dan beberapa mapel sekaligus, sehingga jadwal
 * pertama sebuah rombel tidak diisi satu mapel demi satu. Guru pengganti
 * yang bentrok di roster diperingatkan selagi form diisi
 * (PenugasanMengajarService::peringatanTambah), dengan kotak konfirmasi.
 */
class PenugasanMengajarForm
{
    public static function configure(Schema $schema): Schema
    {
        $peringatan = self::peringatan();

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
                            ->validationMessages(['in' => 'Mata pelajaran ini baru saja dinonaktifkan atau diubah menjadi mapel pilihan. Pilih mata pelajaran lain.'])
                            ->searchable()
                            ->live()
                            ->required(),
                        Select::make('ptk_id')
                            ->label('Guru')
                            ->options(fn (): array => self::opsiGuru())
                            ->validationMessages(['in' => PesanPilihan::GURU])
                            ->searchable()
                            ->live()
                            ->required(),
                        TextInput::make('jp')
                            ->label('JP rencana per minggu')
                            ->integer()
                            ->minValue(1)
                            ->maxValue(60)
                            ->required(),
                    ]),
                Section::make('Guru pengganti bentrok di roster')
                    ->description('Penugasan rombel dan mapel ini sudah berakhir, dan jamnya di roster akan diajar guru baru. Pada jam berikut guru itu sudah mengajar pelajaran lain.')
                    ->visible(fn (Get $get): bool => $peringatan($get) !== [])
                    ->schema([
                        Text::make(fn (Get $get): HtmlString => new HtmlString(implode('<br>', array_map(e(...), $peringatan($get))))),
                        Checkbox::make('konfirmasi')
                            ->label('Saya paham, simpan penugasan ini')
                            ->accepted()
                            ->visible(fn (Get $get): bool => $peringatan($get) !== []),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Pembaca peringatan guru pengganti (PenugasanMengajarService::peringatanTambah)
     * untuk satu form. Hasilnya disimpan per isian selama satu permintaan,
     * karena bagian, isi, dan kotak centang menanyakannya berkali-kali dalam
     * satu render; form dibangun ulang setiap permintaan.
     *
     * @return Closure(Get): list<string>
     */
    private static function peringatan(): Closure
    {
        $simpanan = [];

        return function (Get $get) use (&$simpanan): array {
            $data = [
                'semester_id' => $get('semester_id'),
                'rombel_id' => $get('rombel_id'),
                'baris' => array_values((array) $get('baris')),
            ];

            return $simpanan[serialize($data)] ??= app(PenugasanMengajarService::class)->peringatanTambah($data);
        };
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
