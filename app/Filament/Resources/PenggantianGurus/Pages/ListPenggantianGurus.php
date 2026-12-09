<?php

namespace App\Filament\Resources\PenggantianGurus\Pages;

use App\Filament\Resources\PenggantianGurus\PenggantianGuruResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPenggantianGurus extends ListRecords
{
    protected static string $resource = PenggantianGuruResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Tunjuk guru pengganti'),
        ];
    }
}
