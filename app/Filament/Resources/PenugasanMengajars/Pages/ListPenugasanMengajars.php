<?php

namespace App\Filament\Resources\PenugasanMengajars\Pages;

use App\Filament\Resources\PenugasanMengajars\PenugasanMengajarResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPenugasanMengajars extends ListRecords
{
    protected static string $resource = PenugasanMengajarResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
