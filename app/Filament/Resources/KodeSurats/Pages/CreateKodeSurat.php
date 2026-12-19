<?php

namespace App\Filament\Resources\KodeSurats\Pages;

use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Services\KodeSuratService;
use App\Filament\Resources\KodeSurats\KodeSuratResource;
use App\Filament\Support\GalatValidasi;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateKodeSurat extends CreateRecord
{
    protected static string $resource = KodeSuratResource::class;

    /**
     * @param  array{kode: string, nama: string}  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        try {
            return app(KodeSuratService::class)->tambah($pelaku, $data);
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'data');
        }
    }
}
