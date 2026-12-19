<?php

namespace App\Filament\Guru\Pages\Persuratan;

use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Services\PetugasPersuratan;
use App\Filament\Support\TabelRegisterSuratKeluar;
use App\Filament\Support\TerbukaBagiPetugasPersuratan;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

/**
 * Register Surat Keluar di panel guru (/guru/register-surat-keluar), dilihat
 * Petugas Persuratan (guru maupun tendik) dan kepala sekolah yang menjabat
 * (PetugasPersuratan::bolehMelihatRegister; bukan izin Shield). Hanya
 * membaca: tabelnya sama dengan register di panel admin
 * (TabelRegisterSuratKeluar), tanpa aksi tulis dan tanpa ekspor. Halaman
 * ini bertanda TerbukaBagiPetugasPersuratan karena menjaga aksesnya sendiri
 * lewat PetugasPersuratan.
 */
class RegisterSuratKeluar extends Page implements HasTable, TerbukaBagiPetugasPersuratan
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static ?int $navigationSort = 82;

    protected static ?string $navigationLabel = 'Register Surat Keluar';

    protected static ?string $title = 'Register Surat Keluar';

    protected static ?string $slug = 'register-surat-keluar';

    public static function canAccess(): bool
    {
        $pengguna = Filament::auth()->user();

        return $pengguna instanceof User && app(PetugasPersuratan::class)->bolehMelihatRegister($pengguna);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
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
