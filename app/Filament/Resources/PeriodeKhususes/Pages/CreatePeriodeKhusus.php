<?php

namespace App\Filament\Resources\PeriodeKhususes\Pages;

use App\Domains\Academic\Services\PeriodeKhususService;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\PeriodeKhususes\PeriodeKhususResource;
use App\Filament\Resources\PeriodeKhususes\Schemas\PeriodeKhususForm;
use App\Filament\Support\GalatValidasi;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreatePeriodeKhusus extends CreateRecord
{
    protected static string $resource = PeriodeKhususResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        try {
            return app(PeriodeKhususService::class)->buat($pelaku, PeriodeKhususForm::untukService($data));
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'data');
        }
    }
}
