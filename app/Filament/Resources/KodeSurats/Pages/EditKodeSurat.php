<?php

namespace App\Filament\Resources\KodeSurats\Pages;

use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Models\KodeSurat;
use App\Domains\Persuratan\Services\KodeSuratService;
use App\Filament\Resources\KodeSurats\KodeSuratResource;
use App\Filament\Support\GalatValidasi;
use Filament\Facades\Filament;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Tanpa aksi hapus di header: menghapus lewat aksi di tabel, yang memanggil
 * KodeSuratService::hapus.
 */
class EditKodeSurat extends EditRecord
{
    protected static string $resource = KodeSuratResource::class;

    /**
     * @param  KodeSurat  $record
     * @param  array{kode: string, nama: string}  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        try {
            return app(KodeSuratService::class)->ubah($pelaku, $record, $data);
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'data');
        }
    }
}
