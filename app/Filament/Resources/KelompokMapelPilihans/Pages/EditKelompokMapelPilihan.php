<?php

namespace App\Filament\Resources\KelompokMapelPilihans\Pages;

use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Services\KelompokMapelPilihanService;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\KelompokMapelPilihans\KelompokMapelPilihanResource;
use App\Filament\Support\GalatValidasi;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Semester, tingkat and subject are fixed after creation; deleting is
 * offered from the list.
 */
class EditKelompokMapelPilihan extends EditRecord
{
    protected static string $resource = KelompokMapelPilihanResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var KelompokMapelPilihan $record */
        $record = $this->getRecord();

        $data['tingkat'] = $record->tingkat->value;

        return $data;
    }

    /**
     * @param  KelompokMapelPilihan  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        try {
            return app(KelompokMapelPilihanService::class)->ubah($pelaku, $record, $data);
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'data');
        } catch (PelanggaranAturanAkademik $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            throw new Halt;
        }
    }
}
