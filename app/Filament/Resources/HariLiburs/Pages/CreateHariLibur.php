<?php

namespace App\Filament\Resources\HariLiburs\Pages;

use App\Domains\Attendance\Services\HariLiburService;
use App\Filament\Resources\HariLiburs\HariLiburResource;
use App\Filament\Support\GalatValidasi;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateHariLibur extends CreateRecord
{
    protected static string $resource = HariLiburResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(HariLiburService::class)->tambah($data);
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'data');
        }
    }
}
