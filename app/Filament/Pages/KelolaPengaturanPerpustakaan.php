<?php

namespace App\Filament\Pages;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\Perpustakaan\Services\PengaturanPerpustakaanService;
use App\Filament\Support\GalatValidasi;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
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
 * guru maupun tendik), batas hari pinjam perorangan siswa, dan nominal serta
 * tanggal mulai denda, lewat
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

        $pengaturan = app(PengaturanPerpustakaan::class);
        $mulai = $pengaturan->denda_mulai_berlaku ?? 'belum berlaku';

        return "Petugas Perpustakaan: {$daftar}. Batas pinjam perorangan siswa: {$batas} hari. Denda terlambat per hari: Rp{$this->rupiah($pengaturan->denda_terlambat_per_hari)} (mulai: {$mulai}), hilang: Rp{$this->rupiah($pengaturan->denda_hilang)}, rusak: Rp{$this->rupiah($pengaturan->denda_rusak)}.";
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
                    'denda_terlambat_per_hari' => app(PengaturanPerpustakaan::class)->denda_terlambat_per_hari,
                    'denda_hilang' => app(PengaturanPerpustakaan::class)->denda_hilang,
                    'denda_rusak' => app(PengaturanPerpustakaan::class)->denda_rusak,
                    'denda_mulai_berlaku' => app(PengaturanPerpustakaan::class)->denda_mulai_berlaku,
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
                    TextInput::make('denda_terlambat_per_hari')
                        ->label('Denda terlambat per hari (Rp)')
                        ->numeric()
                        ->integer()
                        ->required()
                        ->minValue(PengaturanPerpustakaanService::NOMINAL_MINIMUM)
                        ->maxValue(PengaturanPerpustakaanService::NOMINAL_MAKSIMUM)
                        ->helperText('Hanya pinjaman perorangan siswa, per hari kalender, paling besar sebanyak denda hilang. 0 berarti tidak ditagih; bila lebih dari 0, denda hilang wajib lebih dari 0.'),
                    TextInput::make('denda_hilang')
                        ->label('Denda buku hilang (Rp)')
                        ->numeric()
                        ->integer()
                        ->required()
                        ->minValue(PengaturanPerpustakaanService::NOMINAL_MINIMUM)
                        ->maxValue(PengaturanPerpustakaanService::NOMINAL_MAKSIMUM)
                        ->helperText('Berlaku untuk semua jenis pinjaman. Harus lebih dari 0 selama denda terlambat lebih dari 0, karena menjadi batas atas denda terlambat.'),
                    TextInput::make('denda_rusak')
                        ->label('Denda buku rusak (Rp)')
                        ->numeric()
                        ->integer()
                        ->required()
                        ->minValue(PengaturanPerpustakaanService::NOMINAL_MINIMUM)
                        ->maxValue(PengaturanPerpustakaanService::NOMINAL_MAKSIMUM)
                        ->helperText('Berlaku untuk semua jenis pinjaman. 0 berarti tidak ditagih.'),
                    DatePicker::make('denda_mulai_berlaku')
                        ->label('Denda terlambat berlaku mulai')
                        ->native(false)
                        ->displayFormat('d/m/Y')
                        ->helperText('Kosong berarti denda terlambat belum berlaku sama sekali. Tidak boleh tanggal yang sudah lewat. Perubahan nominal tidak mengubah tagihan yang sudah dibuat.'),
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

    private function rupiah(int $nominal): string
    {
        return number_format($nominal, 0, ',', '.');
    }

    private function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
