<?php

namespace App\Filament\Resources\PeriodeKhususes\Schemas;

use App\Domains\Academic\Models\PeriodeKhusus;
use App\Domains\Academic\Services\JamPelajaran;
use App\Domains\Academic\Services\PeriodeKhususService;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Foundation\Enums\Hari;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

/**
 * Field rules here are only for convenience; PeriodeKhususService decides.
 * Each day of the week is a required choice: a pattern or "Tidak ada
 * pelajaran" (sent to the service as null). A new period starts with the
 * days of the weekly schedule in force on the earliest date a change may
 * take effect. Days with fewer lessons than usual are listed as the form is
 * filled (PeriodeKhususService::peringatan), with a box to confirm them. A
 * period that has started shows its start and its days as fixed; they are
 * still sent, and the service checks they did not change.
 */
class PeriodeKhususForm
{
    /**
     * The option of a day without lessons: the service takes null.
     */
    public const string TANPA_PELAJARAN = 'tanpa';

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('nama')
                    ->label('Nama')
                    ->placeholder('Ramadan 1448 H')
                    ->required()
                    ->maxLength(100),
                DatePicker::make('tanggal_mulai')
                    ->label('Tanggal mulai')
                    ->default(fn (): string => app(PeriodeKhususService::class)->tanggalMulaiTerawal(self::untukService(['hari' => self::hariBawaan()])['hari']))
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (?PeriodeKhusus $record, Get $get, Set $set, ?string $old, ?string $state): void {
                        if ($record === null) {
                            self::ikutiJadwalPadaTanggalMulai($get, $set, $old, $state);
                        }
                    })
                    ->disabled(fn (?PeriodeKhusus $record): bool => self::sudahMulai($record))
                    ->dehydrated(),
                DatePicker::make('tanggal_selesai')
                    ->label('Tanggal selesai')
                    ->helperText('Sesudah tanggal ini jadwal mingguan berlaku lagi dengan sendirinya. Periode yang sudah berjalan masih bisa dipercepat atau diperpanjang, tetapi hari yang sudah lewat tidak berubah.')
                    ->required()
                    ->live(),
                Section::make('Pola jam per hari')
                    ->description('Pilih pola jam atau Tidak ada pelajaran untuk setiap hari. Isian awal mengikuti jadwal mingguan.')
                    ->columns(2)
                    ->schema(array_map(
                        fn (Hari $hari): Select => Select::make("hari.{$hari->value}")
                            ->label($hari->label())
                            ->options(fn (): array => [self::TANPA_PELAJARAN => 'Tidak ada pelajaran'] + app(PolaJamService::class)->pilihan())
                            ->default(fn (): string => self::bawaan($hari))
                            ->selectablePlaceholder(false)
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (?PeriodeKhusus $record, Get $get, Set $set): void {
                                if ($record === null) {
                                    self::majukanTanggalMulai($get, $set);
                                }
                            })
                            ->disabled(fn (?PeriodeKhusus $record): bool => self::sudahMulai($record))
                            ->dehydrated(),
                        Hari::cases(),
                    ))
                    ->columnSpanFull(),
                Section::make('Jam pelajaran berkurang')
                    ->description('Hari berikut punya jam pelajaran lebih sedikit daripada jadwal mingguan pada tanggal yang sama, atau jam rosternya tidak ada selama periode ini.')
                    ->visible(fn (Get $get): bool => self::peringatan($get) !== [])
                    ->schema([
                        Text::make(fn (Get $get): HtmlString => new HtmlString(implode('<br>', array_map(e(...), self::peringatan($get))))),
                        Checkbox::make('konfirmasi')
                            ->label('Saya paham, simpan dengan jam pelajaran yang berkurang')
                            ->visible(fn (Get $get): bool => self::peringatan($get) !== []),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    /**
     * The form's days as the service takes them: 1..7 => pattern id or null.
     * A day left empty is left out, so the service names it.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function untukService(array $data): array
    {
        $hari = [];

        foreach (Hari::cases() as $satu) {
            $nilai = $data['hari'][$satu->value] ?? $data['hari'][(string) $satu->value] ?? null;

            if ($nilai === null || $nilai === '') {
                continue;
            }

            $hari[$satu->value] = $nilai === self::TANPA_PELAJARAN ? null : $nilai;
        }

        return [...$data, 'hari' => $hari];
    }

    /**
     * @return list<string>
     */
    private static function peringatan(Get $get): array
    {
        return app(PeriodeKhususService::class)->peringatan(self::untukService([
            'tanggal_mulai' => $get('tanggal_mulai'),
            'tanggal_selesai' => $get('tanggal_selesai'),
            'hari' => (array) $get('hari'),
        ]));
    }

    /**
     * The pattern of the weekly schedule for $hari on $tanggal (by default
     * the earliest date a change may take effect), as the select's value.
     */
    private static function bawaan(Hari $hari, ?string $tanggal = null): string
    {
        $jamPelajaran = app(JamPelajaran::class);
        $polaJamId = $jamPelajaran->versiMingguan($hari, $tanggal ?? $jamPelajaran->tanggalBerlakuTerawal())?->pola_jam_id;

        return $polaJamId === null ? self::TANPA_PELAJARAN : (string) $polaJamId;
    }

    /**
     * The days a new period starts with: the weekly schedule on the earliest
     * date a change may take effect.
     *
     * @return array<int, string>
     */
    private static function hariBawaan(): array
    {
        $hari = [];

        foreach (Hari::cases() as $satu) {
            $hari[$satu->value] = self::bawaan($satu);
        }

        return $hari;
    }

    /**
     * When a day of a new period is chosen, move the start forward to the
     * earliest one for the days as they now are
     * (PeriodeKhususService::tanggalMulaiTerawal); a later start chosen by
     * hand is kept.
     */
    private static function majukanTanggalMulai(Get $get, Set $set): void
    {
        $terawal = app(PeriodeKhususService::class)->tanggalMulaiTerawal(self::untukService(['hari' => (array) $get('hari')])['hari']);
        $mulai = $get('tanggal_mulai');

        if (! is_string($mulai) || $mulai === '' || $mulai < $terawal) {
            $set('tanggal_mulai', $terawal);
        }
    }

    /**
     * When the start date of a new period is chosen, each day still showing
     * the weekly pattern of the previous date takes the weekly pattern in
     * force on the new start date; a day the operator changed is kept.
     */
    private static function ikutiJadwalPadaTanggalMulai(Get $get, Set $set, ?string $lama, ?string $baru): void
    {
        if ($baru === null || $baru === '') {
            return;
        }

        foreach (Hari::cases() as $hari) {
            if ((string) $get("hari.{$hari->value}") === self::bawaan($hari, $lama === null || $lama === '' ? null : $lama)) {
                $set("hari.{$hari->value}", self::bawaan($hari, $baru));
            }
        }
    }

    private static function sudahMulai(?PeriodeKhusus $periode): bool
    {
        return $periode !== null && app(PeriodeKhususService::class)->sudahMulai($periode);
    }
}
