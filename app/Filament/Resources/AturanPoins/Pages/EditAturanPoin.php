<?php

namespace App\Filament\Resources\AturanPoins\Pages;

use App\Domains\Kesiswaan\Models\AturanPoin;
use App\Domains\Kesiswaan\Services\AturanPoinService;
use App\Filament\Resources\AturanPoins\AturanPoinResource;
use App\Filament\Support\GalatValidasi;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Tanpa aksi hapus di header: butir tidak pernah dihapus.
 */
class EditAturanPoin extends EditRecord
{
    protected static string $resource = AturanPoinResource::class;

    /**
     * @param  AturanPoin  $record
     * @param  array{uraian: string, poin: int|string}  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return app(AturanPoinService::class)->ubah($record, $data);
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'data');
        }
    }
}
