<?php

namespace App\Filament\Resources\PermohonanPresensis;

use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Filament\Resources\PermohonanPresensis\Pages\ListPermohonanPresensis;
use App\Filament\Resources\PermohonanPresensis\Tables\PermohonanPresensisTable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/**
 * Permohonan izin dan sakit siswa untuk operator: satu halaman daftar dengan
 * aksi baris Konfirmasi, Tolak, Batalkan, dan Lihat bukti. Tanpa halaman buat
 * atau ubah dan tanpa hapus; yang mencatat wali kelas lewat panel guru.
 * Angka di menu adalah yang belum diperiksa. Dikecualikan dari Shield di
 * config/filament-shield.php; aksesnya ditentukan PermohonanPresensiPolicy.
 */
class PermohonanPresensiResource extends Resource
{
    protected static ?string $model = PermohonanPresensi::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Presensi';

    protected static ?int $navigationSort = 21;

    protected static ?string $modelLabel = 'permohonan izin';

    protected static ?string $pluralModelLabel = 'permohonan izin';

    protected static ?string $navigationLabel = 'Permohonan Izin';

    protected static ?string $slug = 'permohonan-izin';

    public static function getNavigationBadge(): ?string
    {
        $jumlah = app(PermohonanPresensiService::class)->jumlahMenungguPemeriksaan();

        return $jumlah === 0 ? null : (string) $jumlah;
    }

    public static function getNavigationBadgeColor(): string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): string
    {
        return 'Belum diperiksa';
    }

    public static function table(Table $table): Table
    {
        return PermohonanPresensisTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPermohonanPresensis::route('/'),
        ];
    }
}
