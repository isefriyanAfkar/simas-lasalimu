<?php

namespace App\Filament\Resources\AturanPoins\Pages;

use App\Domains\Kesiswaan\Services\AturanPoinService;
use App\Filament\Resources\AturanPoins\AturanPoinResource;
use App\Filament\Support\GalatValidasi;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreateAturanPoin extends CreateRecord
{
    protected static string $resource = AturanPoinResource::class;

    /**
     * @param  array{kategori_poin_id: int|string, kode: string, uraian: string, poin: int|string}  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(AturanPoinService::class)->buat($data);
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'data');
        }
    }
}
