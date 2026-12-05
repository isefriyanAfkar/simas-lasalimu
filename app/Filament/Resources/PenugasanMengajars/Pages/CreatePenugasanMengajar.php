<?php

namespace App\Filament\Resources\PenugasanMengajars\Pages;

use App\Domains\Academic\Services\PenugasanMengajarService;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\PenugasanMengajars\PenugasanMengajarResource;
use App\Filament\Support\GalatValidasi;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * One rombel, several subjects at once (PenugasanMengajarService::tambahBanyak),
 * all or nothing. The service reports a row's error on "baris.<index>.<field>";
 * the repeater keys its items by uuid in the form but hands $data over as a
 * list, so the index is turned back into the item's key from the form's own
 * state ($this->data['baris']) by GalatValidasi::untukRepeater.
 */
class CreatePenugasanMengajar extends CreateRecord
{
    protected static string $resource = PenugasanMengajarResource::class;

    protected static bool $canCreateAnother = false;

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        try {
            return app(PenugasanMengajarService::class)->tambahBanyak($pelaku, [
                'semester_id' => $data['semester_id'] ?? null,
                'rombel_id' => $data['rombel_id'] ?? null,
                'konfirmasi' => (bool) ($data['konfirmasi'] ?? false),
                'baris' => array_values(is_array($data['baris'] ?? null) ? $data['baris'] : []),
            ])->first();
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix(GalatValidasi::untukRepeater($exception, 'baris', array_keys($this->data['baris'] ?? [])), 'data');
        }
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
