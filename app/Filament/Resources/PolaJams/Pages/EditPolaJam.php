<?php

namespace App\Filament\Resources\PolaJams\Pages;

use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Models\SlotPolaJam;
use App\Domains\Academic\Services\PolaJamService;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\PolaJams\PolaJamResource;
use App\Filament\Resources\PolaJams\Schemas\PolaJamForm;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * @property PolaJam $record
 */
class EditPolaJam extends EditRecord
{
    protected static string $resource = PolaJamResource::class;

    /**
     * The slots are not a relationship of the form: they are read here and
     * written back through PolaJamService.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['slot'] = $this->record->slot
            ->map(fn (SlotPolaJam $slot): array => [
                'jenis' => $slot->jenis->value,
                'mulai' => substr($slot->mulai, 0, 5),
                'selesai' => substr($slot->selesai, 0, 5),
            ])
            ->all();

        return $data;
    }

    /**
     * @param  PolaJam  $record
     * @param  array<string, mixed>  $data  nama, and slot as a list in the form's order
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        try {
            return app(PolaJamService::class)->ubah($pelaku, $record, $data);
        } catch (ValidationException $exception) {
            throw PolaJamForm::galatDariService($exception, array_keys($this->data['slot'] ?? []));
        }
    }
}
