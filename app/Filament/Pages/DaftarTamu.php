<?php

namespace App\Filament\Pages;

use App\Domains\Foundation\Models\User;
use App\Filament\Support\TabelBukuTamu;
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
 * Daftar Tamu di panel admin (/admin/daftar-tamu), untuk pemegang
 * ViewAny:BukuTamu (operator; super admin lewat Gate::before). Ubah golongan
 * dan tanda sampah hanya untuk pemegang Update:BukuTamu. Tanpa hapus.
 */
class DaftarTamu extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = 'Buku Tamu';

    protected static ?int $navigationSort = 93;

    protected static ?string $navigationLabel = 'Daftar Tamu';

    protected static ?string $title = 'Daftar Tamu';

    protected static ?string $slug = 'daftar-tamu';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->status_aktif && $user->can('ViewAny:BukuTamu');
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
        return TabelBukuTamu::atur($table);
    }
}
