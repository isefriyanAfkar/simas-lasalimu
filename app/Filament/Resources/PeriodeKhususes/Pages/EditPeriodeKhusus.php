<?php

namespace App\Filament\Resources\PeriodeKhususes\Pages;

use App\Domains\Academic\Models\PeriodeKhusus;
use App\Domains\Academic\Services\PeriodeKhususService;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\PeriodeKhususes\PeriodeKhususResource;
use App\Filament\Resources\PeriodeKhususes\Schemas\PeriodeKhususForm;
use App\Filament\Support\GalatValidasi;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * @property PeriodeKhusus $record
 */
class EditPeriodeKhusus extends EditRecord
{
    protected static string $resource = PeriodeKhususResource::class;

    /**
     * The days are not a relationship of the form: they are read here and
     * written back through PeriodeKhususService.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['hari'] = [];

        foreach ($this->record->hari as $baris) {
            $data['hari'][$baris->hari->value] = $baris->pola_jam_id === null ? PeriodeKhususForm::TANPA_PELAJARAN : (string) $baris->pola_jam_id;
        }

        return $data;
    }

    /**
     * @param  PeriodeKhusus  $record
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        try {
            return app(PeriodeKhususService::class)->ubah($pelaku, $record, PeriodeKhususForm::untukService($data));
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'data');
        }
    }
}
