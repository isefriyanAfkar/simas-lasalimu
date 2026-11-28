<?php

namespace App\Domains\Attendance\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The rules for a set of four attendance times, shared by the weekly times
 * (WaktuPresensiService) and the time exceptions
 * (PengecualianWaktuPresensiService):
 * - each time is written HH:MM (00:00 to 23:59); HH:MM:SS from a time
 *   picker is accepted, and the seconds are dropped
 * - mulai_masuk < batas_masuk <= mulai_pulang < batas_pulang, all on one
 *   day. Arrival and leaving may meet (batas_masuk = mulai_pulang), but each
 *   window lasts at least a minute
 */
final class AturanJamPresensi
{
    /**
     * @var list<string>
     */
    public const array FIELDS = ['mulai_masuk', 'batas_masuk', 'mulai_pulang', 'batas_pulang'];

    private const string POLA_JAM = '/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d)?$/';

    /**
     * The four times as "HH:MM:00".
     *
     * @param  array<string, mixed>  $data
     * @return array{mulai_masuk: string, batas_masuk: string, mulai_pulang: string, batas_pulang: string}
     *
     * @throws ValidationException
     */
    public static function validasi(array $data): array
    {
        $aturan = [];

        foreach (self::FIELDS as $field) {
            $aturan[$field] = ['bail', 'required', 'string', 'regex:'.self::POLA_JAM];
        }

        $validator = Validator::make(array_intersect_key($data, array_flip(self::FIELDS)), $aturan, [
            'regex' => ':Attribute harus berformat JJ:MM, misalnya 07:15.',
        ], self::namaField());

        $validator->after(function ($validator) use ($data): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $jam = self::normalkan($data);

            if ($jam['batas_masuk'] <= $jam['mulai_masuk']) {
                $validator->errors()->add('batas_masuk', 'Batas masuk harus sesudah mulai masuk.');
            }

            if ($jam['mulai_pulang'] < $jam['batas_masuk']) {
                $validator->errors()->add('mulai_pulang', 'Mulai pulang tidak boleh sebelum batas masuk.');
            }

            if ($jam['batas_pulang'] <= $jam['mulai_pulang']) {
                $validator->errors()->add('batas_pulang', 'Batas pulang harus sesudah mulai pulang.');
            }
        });

        $validator->validate();

        return self::normalkan($data);
    }

    /**
     * @return array<string, string>
     */
    public static function namaField(): array
    {
        return [
            'mulai_masuk' => 'mulai masuk',
            'batas_masuk' => 'batas masuk',
            'mulai_pulang' => 'mulai pulang',
            'batas_pulang' => 'batas pulang',
        ];
    }

    /**
     * "07:15" and "07:15:59" both become "07:15:00", so the strings compare
     * in time order.
     *
     * @param  array<string, mixed>  $data
     * @return array{mulai_masuk: string, batas_masuk: string, mulai_pulang: string, batas_pulang: string}
     */
    private static function normalkan(array $data): array
    {
        $jam = fn (string $field): string => substr((string) $data[$field], 0, 5).':00';

        return [
            'mulai_masuk' => $jam('mulai_masuk'),
            'batas_masuk' => $jam('batas_masuk'),
            'mulai_pulang' => $jam('mulai_pulang'),
            'batas_pulang' => $jam('batas_pulang'),
        ];
    }
}
