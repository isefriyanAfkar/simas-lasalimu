<?php

namespace App\Filament\Pages;

use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Services\PetugasPersuratan;
use App\Filament\Support\TabelRegisterSuratMasuk;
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
 * Register Surat Masuk di panel admin (/admin/register-surat-masuk), untuk
 * operator dan super admin (diperlakukan sama; hak lewat
 * PetugasPersuratan::adalahOperatorAtauSuperAdmin, bukan izin Shield).
 * Hanya membaca: tanpa aksi catat, koreksi, atau batal (itu hanya petugas,
 * di panel guru). Tabelnya sama dengan Surat Masuk di panel guru.
 * Pindaian bisa dibuka lewat rute berizin.
 */
class LihatRegisterSuratMasuk extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static string|UnitEnum|null $navigationGroup = 'Persuratan';

    protected static ?int $navigationSort = 30;

    protected static ?string $navigationLabel = 'Register Surat Masuk';

    protected static ?string $title = 'Register Surat Masuk';

    protected static ?string $slug = 'register-surat-masuk';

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
        return TabelRegisterSuratMasuk::atur($table);
    }
}
