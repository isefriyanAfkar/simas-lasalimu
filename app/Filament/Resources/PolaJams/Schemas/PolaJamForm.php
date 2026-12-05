<?php

namespace App\Filament\Resources\PolaJams\Schemas;

use App\Domains\Academic\Enums\JenisSlotJam;
use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Services\PenyusunJamCepat;
use App\Domains\Academic\Services\PolaJamService;
use App\Filament\Resources\PolaJams\Tables\PolaJamsTable;
use App\Filament\Support\GalatValidasi;
use Filament\Actions\Action;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Field rules here are only for convenience; PolaJamService decides. The
 * lesson hours (susunan jam, stored as slot) are a plain repeater (no
 * relationship): the service stores them in order of their start, so the
 * rows are not reordered by hand, and the lesson number (jam ke-) is
 * counted, never typed: each row's title shows it ("Jam ke-2 ·
 * 07.45–08.30"), counted by start time.
 *
 * Tambah jam adds a lesson after the latest end; Susun cepat fills all rows
 * from a few answers (PenyusunJamCepat) and replaces them in the form only;
 * both are saved with the form. A locked pattern (PolaJamService::terkunci)
 * shows why, keeps its rows read-only (still sent, unchanged) and only its
 * name editable.
 */
class PolaJamForm
{
    /**
     * A refusal from PolaJamService as the form shows it: a slot's error
     * goes to that slot (the service counts the slots in order, the form
     * keys them by uuid: $kunciSlot is the form's keys, in order), and a
     * short notification names the first slot error, so it is seen even
     * when that slot is off screen.
     *
     * @param  list<int|string>  $kunciSlot
     */
    public static function galatDariService(ValidationException $exception, array $kunciSlot): ValidationException
    {
        $galatSlot = collect($exception->errors())
            ->filter(fn (array $pesan, string $field): bool => $field === 'slot' || str_starts_with($field, 'slot.'))
            ->flatten();

        if ($galatSlot->isNotEmpty()) {
            Notification::make()
                ->danger()
                ->title('Pola jam belum disimpan')
                ->body((string) $galatSlot->first())
                ->send();
        }

        return GalatValidasi::prefix(GalatValidasi::untukRepeater($exception, 'slot', $kunciSlot), 'data');
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('nama')
                    ->label('Nama')
                    ->placeholder('Senin')
                    ->required()
                    ->maxLength(50),
                Callout::make('Susunan jam terkunci')
                    ->key('terkunci')
                    ->description(PolaJamService::PESAN_TERKUNCI)
                    ->warning()
                    ->actions([PolaJamsTable::aksiSalin(bukaSalinan: true)])
                    ->visible(fn (?Model $record): bool => self::terkunci($record))
                    ->columnSpanFull(),
                Repeater::make('slot')
                    ->label('Susunan jam')
                    ->helperText('Urutan mengikuti jam mulai. Jam ke- dihitung dari baris berjenis Pelajaran.')
                    ->schema([
                        Select::make('jenis')
                            ->label('Jenis')
                            ->options(JenisSlotJam::options())
                            ->default(JenisSlotJam::Pelajaran->value)
                            ->selectablePlaceholder(false)
                            ->required()
                            ->live(),
                        TimePicker::make('mulai')
                            ->label('Mulai')
                            ->seconds(false)
                            ->required()
                            ->live(onBlur: true),
                        TimePicker::make('selesai')
                            ->label('Selesai')
                            ->seconds(false)
                            ->required()
                            ->live(onBlur: true),
                    ])
                    ->columns(3)
                    ->reorderable(false)
                    ->default(fn (): array => [['jenis' => JenisSlotJam::Pelajaran->value, ...app(PenyusunJamCepat::class)->jamBerikutnya([])]])
                    ->itemLabel(fn (string $key, Repeater $component): string => self::judulBaris($component->getRawState() ?? [], $key))
                    ->maxItems(PolaJamService::SLOT_MAKS)
                    ->disabled(fn (?Model $record): bool => self::terkunci($record))
                    ->dehydrated()
                    ->addActionLabel('Tambah jam')
                    ->addAction(fn (Action $action): Action => $action->action(fn (Repeater $component) => self::tambahJam($component)))
                    ->hintAction(self::aksiSusunCepat())
                    ->columnSpanFull(),
            ]);
    }

    /**
     * "Jam ke-2 · 07.45–08.30" for a lesson (numbered among the lessons by
     * start time), "Istirahat · 10.15–10.30" for any other kind, "Jam baru"
     * while the row has no kind or times yet.
     *
     * @param  array<int|string, mixed>  $baris  all rows of the form, by key
     */
    public static function judulBaris(array $baris, int|string $kunci): string
    {
        $isi = is_array($baris[$kunci] ?? null) ? $baris[$kunci] : [];
        $jenis = JenisSlotJam::tryFrom(is_string($isi['jenis'] ?? null) ? $isi['jenis'] : '');
        $mulai = self::jamTampil($isi['mulai'] ?? null);
        $selesai = self::jamTampil($isi['selesai'] ?? null);

        if ($jenis === null || $mulai === null || $selesai === null) {
            return 'Jam baru';
        }

        $rentang = "{$mulai}–{$selesai}";

        if ($jenis !== JenisSlotJam::Pelajaran) {
            return "{$jenis->label()} · {$rentang}";
        }

        $pelajaran = collect($baris)
            ->filter(fn (mixed $lain): bool => is_array($lain)
                && ($lain['jenis'] ?? null) === JenisSlotJam::Pelajaran->value
                && self::jamTampil($lain['mulai'] ?? null) !== null)
            ->sortBy(fn (array $lain): string => (string) self::jamTampil($lain['mulai']))
            ->keys()
            ->map(fn (int|string $lain): string => (string) $lain)
            ->all();

        $nomor = array_search((string) $kunci, $pelajaran, true);

        return 'Jam ke-'.((int) $nomor + 1)." · {$rentang}";
    }

    private static function terkunci(?Model $record): bool
    {
        return $record instanceof PolaJam && app(PolaJamService::class)->terkunci($record);
    }

    /**
     * A lesson row after the latest end (PenyusunJamCepat::jamBerikutnya),
     * keyed by uuid like every row.
     */
    private static function tambahJam(Repeater $component): void
    {
        $baris = $component->getRawState() ?? [];
        $kunci = $component->generateUuid() ?? count($baris);
        $baris[$kunci] = ['jenis' => JenisSlotJam::Pelajaran->value, ...app(PenyusunJamCepat::class)->jamBerikutnya($baris)];

        $component->rawState($baris);
        $component->getChildSchema($kunci)->fill($baris[$kunci]);
        $component->collapsed(false, shouldMakeComponentCollapsible: false);
        $component->callAfterStateUpdated();
    }

    /**
     * Susun cepat: opens with the answers read from the current rows (or
     * the defaults, saying so), previews the rows while the answers change,
     * and replaces the rows in the form; nothing is saved until Simpan.
     */
    private static function aksiSusunCepat(): Action
    {
        return Action::make('susunCepat')
            ->label('Susun cepat')
            ->icon(Heroicon::OutlinedSparkles)
            ->visible(fn (Repeater $component): bool => ! $component->isDisabled())
            ->modalHeading('Susun cepat')
            ->modalDescription('Isi beberapa jawaban, lalu susunan jam dibuat otomatis.')
            ->modalSubmitActionLabel('Pakai susunan ini')
            ->fillForm(fn (Repeater $component): array => app(PenyusunJamCepat::class)->tebak($component->getRawState() ?? [])
                ?? app(PenyusunJamCepat::class)->bawaan())
            ->schema(fn (Repeater $component): array => self::isianSusunCepat($component->getRawState() ?? []))
            ->action(function (array $data, Repeater $component, HasActions $livewire, Action $action): void {
                $jalur = 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data';

                try {
                    $baris = app(PenyusunJamCepat::class)->susun($data);
                } catch (ValidationException $exception) {
                    $kunciIstirahat = data_get($livewire, "{$jalur}.istirahat");

                    throw GalatValidasi::prefix(GalatValidasi::untukRepeater($exception, 'istirahat', array_keys(is_array($kunciIstirahat) ? $kunciIstirahat : [])), $jalur);
                }

                $state = [];

                foreach ($baris as $isi) {
                    $state[(string) Str::uuid()] = $isi;
                }

                $component->state($state);

                Notification::make()
                    ->success()
                    ->title('Susunan jam diganti')
                    ->body('Periksa barisnya, lalu tekan Simpan.')
                    ->send();
            });
    }

    /**
     * @param  array<int|string, mixed>  $barisSekarang
     * @return list<mixed>
     */
    private static function isianSusunCepat(array $barisSekarang): array
    {
        $jumlahBaris = count($barisSekarang);
        $terbaca = app(PenyusunJamCepat::class)->tebak($barisSekarang) !== null;

        return [
            Callout::make("Susunan jam yang sekarang ({$jumlahBaris} baris) akan diganti. Perubahan baru tersimpan setelah Anda menekan Simpan.")
                ->warning()
                ->visible($jumlahBaris > 0),
            Text::make('Susunan yang sekarang tidak bisa dibaca otomatis; isian memakai nilai bawaan.')
                ->visible($jumlahBaris > 0 && ! $terbaca),
            TimePicker::make('mulai')
                ->label('Jam mulai')
                ->seconds(false)
                ->required()
                ->live(onBlur: true),
            Grid::make(2)->schema([
                Select::make('pembuka')
                    ->label('Pembuka')
                    ->options(PenyusunJamCepat::opsiPembuka())
                    ->selectablePlaceholder(false)
                    ->required()
                    ->live(),
                TextInput::make('lama_pembuka')
                    ->label('Lama pembuka')
                    ->numeric()
                    ->suffix('menit')
                    ->required()
                    ->live(onBlur: true)
                    ->visible(fn (Get $get): bool => $get('pembuka') !== PenyusunJamCepat::TIDAK_ADA),
                TextInput::make('jumlah_jam')
                    ->label('Jumlah jam pelajaran')
                    ->numeric()
                    ->required()
                    ->live(onBlur: true),
                TextInput::make('lama_pelajaran')
                    ->label('Lama satu jam pelajaran')
                    ->numeric()
                    ->suffix('menit')
                    ->required()
                    ->live(onBlur: true),
            ]),
            Repeater::make('istirahat')
                ->label('Istirahat')
                ->schema([
                    TextInput::make('sesudah_jam')
                        ->label('Sesudah jam ke-')
                        ->numeric()
                        ->required()
                        ->live(onBlur: true),
                    TextInput::make('lama')
                        ->label('Lama')
                        ->numeric()
                        ->suffix('menit')
                        ->required()
                        ->live(onBlur: true),
                ])
                ->columns(2)
                ->reorderable(false)
                ->defaultItems(0)
                ->itemLabel(fn (array $state): string => filled($state['sesudah_jam'] ?? null) && filled($state['lama'] ?? null)
                    ? "Istirahat sesudah jam ke-{$state['sesudah_jam']} · {$state['lama']} menit"
                    : 'Istirahat baru')
                ->addActionLabel('Tambah istirahat'),
            Grid::make(2)->schema([
                Select::make('penutup')
                    ->label('Penutup')
                    ->options(PenyusunJamCepat::opsiPenutup())
                    ->selectablePlaceholder(false)
                    ->required()
                    ->live(),
                TextInput::make('lama_penutup')
                    ->label('Lama penutup')
                    ->numeric()
                    ->suffix('menit')
                    ->required()
                    ->live(onBlur: true)
                    ->visible(fn (Get $get): bool => $get('penutup') !== PenyusunJamCepat::TIDAK_ADA),
            ]),
            Section::make('Pratinjau')
                ->schema(fn (Get $get): array => array_map(
                    fn (string $baris): Text => Text::make($baris),
                    self::pratinjau($get),
                )),
        ];
    }

    /**
     * The rows the answers make, one title per row, or what is still wrong.
     *
     * @return list<string>
     */
    private static function pratinjau(Get $get): array
    {
        $isian = [];

        foreach (['mulai', 'pembuka', 'lama_pembuka', 'jumlah_jam', 'lama_pelajaran', 'istirahat', 'penutup', 'lama_penutup'] as $kunci) {
            $isian[$kunci] = $get($kunci);
        }

        try {
            $baris = app(PenyusunJamCepat::class)->susun($isian);
        } catch (ValidationException $exception) {
            return ['Belum bisa disusun: '.collect($exception->errors())->flatten()->first()];
        }

        return array_map(fn (int $kunci): string => self::judulBaris($baris, $kunci), array_keys($baris));
    }

    /**
     * "08.45" from "08:45" or "08:45:00"; null when not a time.
     */
    private static function jamTampil(mixed $jam): ?string
    {
        if (! is_string($jam) || preg_match('/^([01]\d|2[0-3]):([0-5]\d)(:\d\d)?$/', $jam, $bagian) !== 1) {
            return null;
        }

        return "{$bagian[1]}.{$bagian[2]}";
    }
}
