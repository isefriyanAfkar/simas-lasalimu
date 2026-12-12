<?php

namespace App\Filament\Resources\AturanPoins\Pages;

use App\Filament\Resources\AturanPoins\AturanPoinResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListAturanPoins extends ListRecords
{
    protected static string $resource = AturanPoinResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Tambah butir'),
        ];
    }
}
