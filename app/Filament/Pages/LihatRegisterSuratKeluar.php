<?php

namespace App\Filament\Pages;

use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Services\PetugasPersuratan;
use App\Filament\Support\TabelRegisterSuratKeluar;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Register Surat Keluar di panel admin (/admin/register-surat-keluar), untuk
 * operator dan super admin (diperlakukan sama; hak lewat
 * PetugasPersuratan::adalahOperatorAtauSuperAdmin, bukan izin Shield).
 * Petugas dan kepala sekolah melihat register di panel guru. Hanya
 * membaca, tabelnya sama dengan register di panel guru. Tidak ada aksi
 * menyusun dan tidak ada tautan PDF: operator dan super admin tidak
 * menyusun dan tidak melihat PDF surat keluar.
 */
class LihatRegisterSuratKeluar extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static string|UnitEnum|null $navigationGroup = 'Persuratan';

    protected static ?int $navigationSort = 20;

    protected static ?string $navigationLabel = 'Register Surat Keluar';

    protected static ?string $title = 'Register Surat Keluar';

    protected static ?string $slug = 'register-surat-keluar';

    public static function canAccess(): bool
    {
        $pengguna = Filament::auth()->user();

        return $pengguna instanceof User && app(PetugasPersuratan::class)->adalahOperatorAtauSuperAdmin($pengguna);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return TabelRegisterSuratKeluar::atur($table);
    }
}
