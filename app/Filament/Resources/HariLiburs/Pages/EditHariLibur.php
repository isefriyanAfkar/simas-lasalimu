<?php

namespace App\Filament\Resources\HariLiburs\Pages;

use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Services\HariLiburService;
use App\Domains\Attendance\Services\PelanggaranAturanPresensi;
use App\Filament\Resources\HariLiburs\HariLiburResource;
use App\Filament\Support\GalatValidasi;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Deleting is offered on the list (the Hapus action), through the Service.
 */
class EditHariLibur extends EditRecord
{
    protected static string $resource = HariLiburResource::class;

    /**
     * @param  HariLibur  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return app(HariLiburService::class)->ubah($record, $data);
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'data');
        } catch (PelanggaranAturanPresensi $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            throw new Halt;
        }
    }
}
