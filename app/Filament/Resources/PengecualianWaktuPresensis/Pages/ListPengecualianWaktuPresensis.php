<?php

namespace App\Filament\Resources\PengecualianWaktuPresensis\Pages;

use App\Filament\Resources\PengecualianWaktuPresensis\PengecualianWaktuPresensiResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPengecualianWaktuPresensis extends ListRecords
{
    protected static string $resource = PengecualianWaktuPresensiResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
