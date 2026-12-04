<?php

namespace App\Filament\Resources\PolaJams\Pages;

use App\Filament\Resources\PolaJams\PolaJamResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPolaJams extends ListRecords
{
    protected static string $resource = PolaJamResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
