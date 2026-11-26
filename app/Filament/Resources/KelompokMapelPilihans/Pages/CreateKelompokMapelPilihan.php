<?php

namespace App\Filament\Resources\KelompokMapelPilihans\Pages;

use App\Domains\Academic\Services\KelompokMapelPilihanService;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\KelompokMapelPilihans\KelompokMapelPilihanResource;
use App\Filament\Support\GalatValidasi;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateKelompokMapelPilihan extends CreateRecord
{
    protected static string $resource = KelompokMapelPilihanResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        try {
            return app(KelompokMapelPilihanService::class)->buat($pelaku, $data);
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'data');
        }
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
