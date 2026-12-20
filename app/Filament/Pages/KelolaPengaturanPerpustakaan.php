<?php

namespace App\Filament\Pages;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\Perpustakaan\Services\PengaturanPerpustakaanService;
use App\Filament\Support\GalatValidasi;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Pengaturan Perpustakaan: Petugas Perpustakaan (satu atau lebih PTK aktif,
 * guru maupun tendik) dan batas hari pinjam perorangan siswa, lewat
 * PengaturanPerpustakaanService. Terbuka bagi yang punya
 * Update:PengaturanPerpustakaan (operator, super_admin); dikecualikan dari
 * izin halaman Shield.
 */
class KelolaPengaturanPerpustakaan extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static string|UnitEnum|null $navigationGroup = 'Perpustakaan';

    protected static ?int $navigationSort = 90;

    protected static ?string $navigationLabel = 'Pengaturan Perpustakaan';

    protected static ?string $title = 'Pengaturan Perpustakaan';

    protected static ?string $slug = 'pengaturan-perpustakaan';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('Update:PengaturanPerpustakaan');
    }

    public function getSubheading(): string
    {
        $petugas = app(PengaturanPerpustakaanService::class)->namaPetugasTersimpan();
        $daftar = $petugas === [] ? 'belum dipilih' : implode(', ', $petugas);
        $batas = app(PengaturanPerpustakaan::class)->batas_pinjam_siswa_hari;

        return "Petugas Perpustakaan: {$daftar}. Batas pinjam perorangan siswa: {$batas} hari.";
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Text::make('Petugas menyusun daftar buku, meminjamkan, dan mencatat pengembalian di panel guru (/guru). Operator tidak meminjamkan kecuali ia sendiri petugas.'),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('ubahPengaturan')
                ->label('Ubah pengaturan')
                ->icon(Heroicon::OutlinedCog6Tooth)
                ->authorize(fn (): bool => $this->pelaku()->can('Update:PengaturanPerpustakaan'))
                ->fillForm(fn (): array => [
                    'petugas_ptk_ids' => app(PengaturanPerpustakaan::class)->petugas_ptk_ids,
                    'batas_pinjam_siswa_hari' => app(PengaturanPerpustakaan::class)->batas_pinjam_siswa_hari,
                ])
                ->schema([
                    Select::make('petugas_ptk_ids')
                        ->label('Petugas Perpustakaan')
                        ->multiple()
                        ->searchable()
                        ->options(fn (): array => app(PengaturanPerpustakaanService::class)->pilihanPetugas())
                        ->helperText('PTK aktif, guru maupun tendik. Petugas yang bukan guru hanya membuka dasbor dan halaman perpustakaan di panel guru.'),
                    TextInput::make('batas_pinjam_siswa_hari')
                        ->label('Batas pinjam perorangan siswa (hari)')
                        ->numeric()
                        ->integer()
                        ->required()
                        ->minValue(1)
                        ->maxValue(30)
                        ->helperText('Jatuh tempo pinjaman perorangan siswa terisi otomatis sebanyak ini dari tanggal pinjam; petugas boleh memperpendek, tidak boleh melebihi.'),
                ])
                ->action(function (array $data, Action $action): void {
                    try {
                        app(PengaturanPerpustakaanService::class)->simpan($this->pelaku(), $data);
                    } catch (ValidationException $exception) {
                        throw GalatValidasi::prefix($exception, 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
                    }

                    app()->forgetInstance(PengaturanPerpustakaan::class);
                    Notification::make()->success()->title('Pengaturan perpustakaan disimpan')->send();
                }),
        ];
    }

    private function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
