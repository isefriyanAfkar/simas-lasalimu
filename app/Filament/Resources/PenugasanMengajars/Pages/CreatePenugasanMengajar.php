<?php

namespace App\Filament\Resources\PenugasanMengajars\Pages;

use App\Domains\Academic\Services\PenugasanMengajarService;
use App\Domains\Foundation\Models\User;
use App\Filament\Resources\PenugasanMengajars\PenugasanMengajarResource;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * One rombel, several subjects at once (PenugasanMengajarService::tambahBanyak),
 * all or nothing. The service reports a row's error on "baris.<index>.<field>";
 * the repeater keys its items by uuid, so the index is turned back into the
 * item's key.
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
        $kunciBaris = array_keys(is_array($data['baris'] ?? null) ? $data['baris'] : []);

        try {
            return app(PenugasanMengajarService::class)->tambahBanyak($pelaku, [
                'semester_id' => $data['semester_id'] ?? null,
                'rombel_id' => $data['rombel_id'] ?? null,
                'baris' => array_values(is_array($data['baris'] ?? null) ? $data['baris'] : []),
            ])->first();
        } catch (ValidationException $exception) {
            $galat = [];

            foreach ($exception->errors() as $field => $pesan) {
                if (preg_match('/^baris\.(\d+)\.(\w+)$/', $field, $cocok) === 1 && isset($kunciBaris[(int) $cocok[1]])) {
                    $field = "baris.{$kunciBaris[(int) $cocok[1]]}.{$cocok[2]}";
                }

                $galat["data.{$field}"] = $pesan;
            }

            throw ValidationException::withMessages($galat);
        }
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('index');
    }
}
