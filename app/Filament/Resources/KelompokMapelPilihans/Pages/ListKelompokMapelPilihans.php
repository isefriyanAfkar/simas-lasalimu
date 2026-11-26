<?php

namespace App\Filament\Resources\KelompokMapelPilihans\Pages;

use App\Filament\Resources\KelompokMapelPilihans\KelompokMapelPilihanResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListKelompokMapelPilihans extends ListRecords
{
    protected static string $resource = KelompokMapelPilihanResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
