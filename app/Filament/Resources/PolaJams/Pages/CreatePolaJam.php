<?php

namespace App\Filament\Resources\PolaJams\Pages;

use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\PolaJams\PolaJamResource;
use App\Filament\Resources\PolaJams\Schemas\PolaJamForm;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreatePolaJam extends CreateRecord
{
    protected static string $resource = PolaJamResource::class;

    /**
     * @param  array<string, mixed>  $data  nama, and slot as a list in the form's order
     */
    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        try {
            return app(PolaJamService::class)->buat($pelaku, $data);
        } catch (ValidationException $exception) {
            throw PolaJamForm::galatDariService($exception, array_keys($this->data['slot'] ?? []));
        }
    }
}
