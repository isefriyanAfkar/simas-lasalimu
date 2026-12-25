<?php

namespace App\Filament\Guru\Pages\BukuTamu;

use App\Domains\BukuTamu\Services\HakBukuTamu;
use App\Domains\Foundation\Models\User;
use App\Filament\Support\KhususGuru;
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

/**
 * Daftar Tamu di panel guru (/guru/daftar-tamu), hanya untuk kepala sekolah
 * yang sedang menjabat, baca saja. Aksi ubah tidak tampil dan Service
 * menolaknya.
 */
class DaftarTamu extends Page implements HasTable
{
    use InteractsWithTable;
    use KhususGuru;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?int $navigationSort = 98;

    protected static ?string $navigationLabel = 'Daftar Tamu';

    protected static ?string $title = 'Daftar Tamu';

    protected static ?string $slug = 'daftar-tamu';

    public static function canAccess(): bool
    {
        $pengguna = Filament::auth()->user();

        return static::penggunaAdalahGuruAktif() && $pengguna instanceof User && app(HakBukuTamu::class)->adalahKepalaSekolah($pengguna);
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
