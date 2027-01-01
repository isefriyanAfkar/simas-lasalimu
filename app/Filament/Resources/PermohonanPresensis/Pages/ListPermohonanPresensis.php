<?php

namespace App\Filament\Resources\PermohonanPresensis\Pages;

use App\Filament\Resources\PermohonanPresensis\PermohonanPresensiResource;
use Filament\Resources\Pages\ListRecords;

/**
 * Daftar permohonan izin dan sakit. Judul halaman mengikuti nama menunya.
 */
class ListPermohonanPresensis extends ListRecords
{
    protected static string $resource = PermohonanPresensiResource::class;

    protected static ?string $title = 'Permohonan Izin';
}
