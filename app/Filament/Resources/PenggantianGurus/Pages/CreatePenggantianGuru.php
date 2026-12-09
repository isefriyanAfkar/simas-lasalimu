<?php

namespace App\Filament\Resources\PenggantianGurus\Pages;

use App\Domains\Attendance\Services\JurnalMengajarService;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\PenggantianGurus\PenggantianGuruResource;
use App\Filament\Support\GalatValidasi;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreatePenggantianGuru extends CreateRecord
{
    protected static string $resource = PenggantianGuruResource::class;

    protected static bool $canCreateAnother = false;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        try {
            return app(JurnalMengajarService::class)->tunjukPengganti($pelaku, $data);
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'data');
        }
    }

    protected function getRedirectUrl(): string
    {
        return PenggantianGuruResource::getUrl('index');
    }
}
