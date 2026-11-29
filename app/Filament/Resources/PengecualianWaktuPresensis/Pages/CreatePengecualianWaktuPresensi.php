<?php

namespace App\Filament\Resources\PengecualianWaktuPresensis\Pages;

use App\Domains\Attendance\Services\PelanggaranAturanPresensi;
use App\Domains\Attendance\Services\PengecualianWaktuPresensiService;
use App\Filament\Resources\PengecualianWaktuPresensis\PengecualianWaktuPresensiResource;
use App\Filament\Support\GalatValidasi;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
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
        } catch (PelanggaranAturanPresensi $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            throw new Halt;
        }
    }
}
