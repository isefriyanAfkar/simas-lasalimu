<?php

namespace App\Filament\Pages;

use App\Domains\Attendance\Models\WaktuPresensi;
use App\Domains\Attendance\Services\HariWajibPtkService;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Filament\Support\GalatValidasi;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * The attendance days of each active staff member (every day unless set),
 * changed through HariWajibPtkService. Open to whoever may see the
 * attendance times (operator, super_admin); excluded from Shield's page
 * permissions.
 */
class KelolaHariWajibPtk extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendar;

    protected static string|UnitEnum|null $navigationGroup = 'Presensi';

    protected static ?int $navigationSort = 80;

    protected static ?string $navigationLabel = 'Hari Wajib PTK';

    protected static ?string $title = 'Hari Wajib Presensi PTK';

    protected static ?string $slug = 'hari-wajib-ptk';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('viewAny', WaktuPresensi::class);
    }

    public function getSubheading(): string
    {
        return 'Tanpa pilihan sendiri, guru dan staf wajib presensi setiap hari sekolah. Hari yang tidak wajib tidak pernah menjadi alpa.';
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
            ->query(fn (): Builder => Ptk::query()->with('user')->where('status', StatusPtk::Aktif->value)->orderBy(
                User::query()->select('name')->whereColumn('users.id', 'ptk.user_id'),
            ))
            ->columns([
                TextColumn::make('nama')
                    ->label('Nama')
                    ->state(fn (Ptk $record): string => $record->nama_lengkap)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('user', fn (Builder $user): Builder => $user->where('name', 'like', "%{$search}%"))),
                TextColumn::make('jenis_ptk')
                    ->label('Jenis')
                    ->formatStateUsing(fn (Ptk $record): string => $record->jenis_ptk->label()),
                TextColumn::make('hari_wajib')
                    ->label('Hari wajib')
                    ->state(fn (Ptk $record): string => app(HariWajibPtkService::class)->label(app(HariWajibPtkService::class)->hariWajib($record))),
            ])
            ->recordActions([
                Action::make('ubah')
                    ->label('Ubah')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->authorize(fn (): bool => self::pelaku()->can('Update:WaktuPresensi'))
                    ->modalHeading(fn (Ptk $record): string => "Hari wajib presensi {$record->nama_lengkap}")
                    ->fillForm(fn (Ptk $record): array => ['hari' => array_map(fn (Hari $hari): string => (string) $hari->value, app(HariWajibPtkService::class)->hariWajib($record))])
                    ->schema([
                        CheckboxList::make('hari')
                            ->label('Hari wajib')
                            ->options(collect(Hari::cases())->mapWithKeys(fn (Hari $hari): array => [(string) $hari->value => $hari->label()])->all())
                            ->columns(4)
                            ->bulkToggleable(),
                    ])
                    ->action(function (Ptk $record, array $data, Action $action): void {
                        try {
                            app(HariWajibPtkService::class)->ubah(self::pelaku(), $record, ['hari' => array_values((array) ($data['hari'] ?? []))]);
                        } catch (ValidationException $exception) {
                            throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                        }

                        Notification::make()->success()->title("Hari wajib {$record->nama_lengkap} disimpan")->send();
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
