<?php

namespace App\Filament\Resources\PeriodeKhususes\Pages;

use App\Filament\Resources\PeriodeKhususes\PeriodeKhususResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPeriodeKhususes extends ListRecords
{
    protected static string $resource = PeriodeKhususResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
