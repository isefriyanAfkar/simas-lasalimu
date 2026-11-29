<?php

namespace App\Filament\Resources\PengecualianWaktuPresensis\Pages;

use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Domains\Attendance\Services\PelanggaranAturanPresensi;
use App\Domains\Attendance\Services\PengecualianWaktuPresensiService;
use App\Filament\Resources\PengecualianWaktuPresensis\PengecualianWaktuPresensiResource;
use App\Filament\Support\GalatValidasi;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Deleting is offered on the list (the Hapus action), through the Service.
 */
class EditPengecualianWaktuPresensi extends EditRecord
{
    protected static string $resource = PengecualianWaktuPresensiResource::class;

    /**
     * @param  PengecualianWaktuPresensi  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return app(PengecualianWaktuPresensiService::class)->ubah($record, $data);
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'data');
        } catch (PelanggaranAturanPresensi $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            throw new Halt;
        }
    }
}
