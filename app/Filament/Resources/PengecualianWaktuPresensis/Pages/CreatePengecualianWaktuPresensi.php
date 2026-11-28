<?php

namespace App\Filament\Resources\PengecualianWaktuPresensis\Pages;

use App\Domains\Attendance\Services\PengecualianWaktuPresensiService;
use App\Filament\Resources\PengecualianWaktuPresensis\PengecualianWaktuPresensiResource;
use App\Filament\Support\GalatValidasi;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreatePengecualianWaktuPresensi extends CreateRecord
{
    protected static string $resource = PengecualianWaktuPresensiResource::class;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(PengecualianWaktuPresensiService::class)->tambah($data);
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'data');
        }
    }
}
