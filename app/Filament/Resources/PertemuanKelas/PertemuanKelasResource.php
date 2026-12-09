<?php

namespace App\Filament\Resources\PertemuanKelas;

use App\Domains\Attendance\Models\PertemuanKelas;
use App\Filament\Resources\PertemuanKelas\Pages\ListPertemuanKelas;
use App\Filament\Resources\PertemuanKelas\Tables\PertemuanKelasTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Jurnal Mengajar: piket atau operator melihat jurnal hari yang sudah
 * lewat, terutama jam yang ditutup tidak terisi, dan mengisi alasannya;
 * operator membuka kunci jurnal supaya gurunya bisa mengubah lagi. Hanya
 * halaman daftar; semua penulisan lewat JurnalMengajarService. Dikecualikan
 * dari Shield di config/filament-shield.php; aksesnya diputuskan
 * PertemuanKelasPolicy.
 */
class PertemuanKelasResource extends Resource
{
    protected static ?string $model = PertemuanKelas::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBookOpen;

    protected static string|UnitEnum|null $navigationGroup = 'Presensi';

    protected static ?int $navigationSort = 26;

    protected static ?string $modelLabel = 'jurnal mengajar';

    protected static ?string $pluralModelLabel = 'jurnal mengajar';

    protected static ?string $navigationLabel = 'Jurnal Mengajar';

    protected static ?string $slug = 'jurnal-mengajar';

    public static function table(Table $table): Table
    {
        return PertemuanKelasTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPertemuanKelas::route('/'),
        ];
    }
}
