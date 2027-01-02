<?php

namespace App\Filament\Resources\ActivityLogs\Tables;

use App\Domains\Academic\Enums\AksiAkademik;
use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Services\AktivitasAkademik;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Domains\Attendance\Models\PresensiHarian;
use App\Domains\Attendance\Models\WaktuPresensi;
use App\Domains\Attendance\Services\PresensiGerbangService;
use App\Domains\Foundation\Enums\AksiPengguna;
use App\Domains\Foundation\Models\User;
use App\Domains\HalamanDepan\Services\PengaturanHalamanDepanService;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\People\Models\StatusKepegawaian;
use App\Domains\People\Models\WaliMurid;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Activity;

class ActivityLogsTable
{
    /**
     * Attributes the user log (log "pengguna", UserService) records only as a
     * marker word, never as a value: shown as "NIK diubah", "foto diganti".
     * Other logs show these attribute names as ordinary values.
     */
    private const string LOG_PENANDA = 'pengguna';

    /**
     * @var array<string, string>
     */
    private const array PENANDA = [
        'nik' => 'NIK',
        'foto' => 'foto',
    ];

    /**
     * Stored attribute names shown in school language.
     *
     * @var array<string, string>
     */
    private const array NAMA_ATRIBUT = [
        'slot' => 'susunan jam',
    ];

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with([
                'causer',
                'subject' => function (Relation $relation): void {
                    if ($relation instanceof MorphTo) {
                        $relation->morphWith([Semester::class => ['tahunAjaran'], Rombel::class => ['tahunAjaran'], Ptk::class => ['user'], Siswa::class => ['user'], WaliMurid::class => ['user'], KartuPresensi::class => ['siswa.user', 'ptk.user']]);
                    }
                },
            ]))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')
                    ->label('Waktu')
                    ->dateTime('d M Y H:i')
                    ->sortable(),
                TextColumn::make('causer.name')
                    ->label('Pelaku')
                    ->default('Sistem'),
                TextColumn::make('event')
                    ->label('Aksi')
                    ->formatStateUsing(fn (?string $state, Activity $record): string => AksiPengguna::tryFrom((string) $state)?->label()
                        ?? AksiAkademik::tryFrom((string) $state)?->label()
                        ?? $record->description),
                TextColumn::make('objek')
                    ->label('Objek')
                    ->state(fn (Activity $record): ?string => self::describeSubject($record)),
                TextColumn::make('rincian')
                    ->label('Rincian perubahan')
                    ->state(fn (Activity $record): ?string => self::describeChanges($record))
                    ->wrap(),
            ])
            ->filters([
                Filter::make('waktu')
                    ->schema([
                        DatePicker::make('dari')->label('Dari tanggal'),
                        DatePicker::make('sampai')->label('Sampai tanggal'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['dari'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '>=', $date))
                        ->when($data['sampai'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '<=', $date)))
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if ($data['dari'] ?? null) {
                            $indicators[] = Indicator::make('Dari '.Carbon::parse($data['dari'])->translatedFormat('d M Y'))
                                ->removeField('dari');
                        }

                        if ($data['sampai'] ?? null) {
                            $indicators[] = Indicator::make('Sampai '.Carbon::parse($data['sampai'])->translatedFormat('d M Y'))
                                ->removeField('sampai');
                        }

                        return $indicators;
                    }),
                SelectFilter::make('pelaku')
                    ->label('Pelaku')
                    ->options(fn (): array => User::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $query, int|string $userId): Builder => $query
                            ->where('causer_type', (new User)->getMorphClass())
                            ->where('causer_id', $userId),
                    )),
            ]);
    }

    private static function describeSubject(Activity $activity): ?string
    {
        $subject = $activity->subject;

        if ($subject instanceof User) {
            return $subject->username;
        }

        if ($subject instanceof TahunAjaran || $subject instanceof Semester || $subject instanceof MataPelajaran || $subject instanceof Rombel || $subject instanceof PenugasanMengajar || $subject instanceof KelompokMapelPilihan || $subject instanceof PolaJam) {
            return AktivitasAkademik::label($subject);
        }

        if ($subject instanceof StatusKepegawaian) {
            return $subject->nama;
        }

        if ($subject instanceof Siswa) {
            return "{$subject->user->name} ({$subject->nis})";
        }

        if ($subject instanceof WaliMurid) {
            return $subject->user->name;
        }

        if ($subject instanceof Ptk) {
            return $subject->nama_lengkap;
        }

        if ($subject instanceof WaktuPresensi || $subject instanceof HariLibur || $subject instanceof PengecualianWaktuPresensi || $subject instanceof KartuPresensi) {
            return $subject->labelLog();
        }

        if ($subject instanceof PresensiHarian) {
            return app(PresensiGerbangService::class)->labelRekap($subject);
        }

        if ($activity->log_name === 'pengaturan') {
            return 'Pengaturan sekolah';
        }

        if ($activity->log_name === PengaturanHalamanDepanService::LOG_NAME) {
            return 'Pengaturan halaman depan';
        }

        if ($activity->log_name === 'presensi' && $activity->subject_type === null) {
            return 'Pengaturan presensi';
        }

        if ($activity->subject_type === null) {
            return null;
        }

        $label = $activity->getProperty('label');

        if (is_string($label)) {
            return $label;
        }

        return class_basename($activity->subject_type).' #'.$activity->subject_id;
    }

    /**
     * "field: old → new" per changed attribute, or "field: value" when there is
     * no old value (a list, such as the slots of a lesson time pattern, joined
     * with commas), followed by "menggantikan <label>" for an activation that
     * replaced another period, or "disalin dari <label>" for a copy. A deletion has only old values; they are shown
     * as "field: value". In the user log nik and foto are markers: "NIK diubah".
     */
    private static function describeChanges(Activity $activity): ?string
    {
        $new = $activity->attribute_changes['attributes'] ?? [];
        $old = $activity->attribute_changes['old'] ?? [];
        $digantikan = $activity->getProperty('menggantikan.label');

        if ($new === [] && $old !== []) {
            [$new, $old] = [$old, []];
        }

        $parts = [];

        foreach ($new as $attribute => $value) {
            if ($activity->log_name === self::LOG_PENANDA && array_key_exists($attribute, self::PENANDA)) {
                $parts[] = self::PENANDA[$attribute].' '.$value;

                continue;
            }

            $nama = self::NAMA_ATRIBUT[$attribute] ?? $attribute;
            $parts[] = array_key_exists($attribute, $old)
                ? sprintf('%s: %s → %s', $nama, self::formatValue($attribute, $old[$attribute]), self::formatValue($attribute, $value))
                : sprintf('%s: %s', $nama, self::formatValue($attribute, $value));
        }

        if (is_string($digantikan)) {
            $parts[] = "menggantikan {$digantikan}";
        }

        $sumber = $activity->getProperty('sumber.label');

        if (is_string($sumber)) {
            $parts[] = "disalin dari {$sumber}";
        }

        return $parts === [] ? null : implode('; ', $parts);
    }

    private static function formatValue(string $attribute, mixed $value): string
    {
        return match (true) {
            $attribute === 'peran' && $value === null => 'tanpa akses panel',
            $value === null => '—',
            $attribute === 'status_aktif' => $value ? 'aktif' : 'nonaktif',
            $attribute === 'tingkat' && is_numeric($value) => Tingkat::tryFrom((int) $value)?->label() ?? (string) $value,
            is_bool($value) => $value ? 'ya' : 'tidak',
            is_array($value) => $value === [] ? '—' : implode(', ', array_map(fn (mixed $isi): string => is_scalar($isi) ? (string) $isi : (string) json_encode($isi), $value)),
            default => (string) $value,
        };
    }
}
