<?php

namespace App\Filament\Resources\PolaJams\Pages;

use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\PolaJams\PolaJamResource;
use App\Filament\Support\GalatValidasi;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreatePolaJam extends CreateRecord
{
    protected static string $resource = PolaJamResource::class;

    /**
     * @param  array<string, mixed>  $data  nama, and slot keyed by the repeater's item keys
     */
    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        try {
            return app(PolaJamService::class)->buat($pelaku, $data);
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'data');
        }
    }
}
