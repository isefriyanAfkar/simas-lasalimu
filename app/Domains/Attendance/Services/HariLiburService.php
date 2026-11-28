<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\HariLibur;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The only place that writes holidays.
 *
 * Rules:
 * - nama is trimmed and its inner whitespace collapsed (Unicode-aware), at
 *   most 100 characters
 * - tanggal_mulai is a Y-m-d date; tanggal_selesai is one too, not before
 *   it, and when empty the holiday lasts that one day
 * - kelompok is siswa or ptk for a holiday of one group, or null for both
 * - holidays may overlap; JadwalPresensi only asks whether a date falls in
 *   any of them
 *
 * A holiday never produces an absence. Changes are logged by the model's
 * LogsActivity trait (log "presensi"), with the holiday's label kept for
 * when it is deleted.
 */
class HariLiburService
{
    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function tambah(array $data): HariLibur
    {
        $valid = $this->validasi($data);

        return DB::transaction(fn (): HariLibur => HariLibur::create($valid));
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function ubah(HariLibur $hariLibur, array $data): HariLibur
    {
        $valid = $this->validasi($data);

        return DB::transaction(function () use ($hariLibur, $valid): HariLibur {
            HariLibur::query()->lockForUpdate()->findOrFail($hariLibur->getKey())->update($valid);

            return $hariLibur->refresh();
        });
    }

    public function hapus(HariLibur $hariLibur): void
    {
        DB::transaction(fn () => HariLibur::query()->lockForUpdate()->findOrFail($hariLibur->getKey())->delete());
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{nama: string, tanggal_mulai: string, tanggal_selesai: string, kelompok: KelompokPresensi|null}
     *
     * @throws ValidationException
     */
    private function validasi(array $data): array
    {
        if (is_string($data['nama'] ?? null)) {
            $data['nama'] = self::normalizeSpaces($data['nama']);
        }

        $validator = Validator::make($data, [
            'nama' => ['required', 'string', 'max:100'],
            'tanggal_mulai' => ['bail', 'required', 'date_format:Y-m-d'],
            'tanggal_selesai' => ['bail', 'nullable', 'date_format:Y-m-d'],
            'kelompok' => ['nullable', 'string', Rule::enum(KelompokPresensi::class)],
        ], [], [
            'nama' => 'nama',
            'tanggal_mulai' => 'tanggal mulai',
            'tanggal_selesai' => 'tanggal selesai',
            'kelompok' => 'kelompok',
        ]);

        $validator->after(function ($validator) use ($data): void {
            if ($validator->errors()->hasAny(['tanggal_mulai', 'tanggal_selesai']) || blank($data['tanggal_selesai'] ?? null)) {
                return;
            }

            if ($data['tanggal_selesai'] < $data['tanggal_mulai']) {
                $validator->errors()->add('tanggal_selesai', 'Tanggal selesai tidak boleh sebelum tanggal mulai.');
            }
        });

        /** @var array{nama: string, tanggal_mulai: string, tanggal_selesai?: string|null, kelompok?: string|null} $valid */
        $valid = $validator->validate();

        return [
            'nama' => $valid['nama'],
            'tanggal_mulai' => $valid['tanggal_mulai'],
            'tanggal_selesai' => filled($valid['tanggal_selesai'] ?? null) ? (string) $valid['tanggal_selesai'] : $valid['tanggal_mulai'],
            'kelompok' => filled($valid['kelompok'] ?? null) ? KelompokPresensi::from((string) $valid['kelompok']) : null,
        ];
    }

    /**
     * Collapse every run of whitespace, including Unicode spaces such as a
     * non-breaking space, into one ASCII space, and trim the ends.
     */
    private static function normalizeSpaces(string $value): string
    {
        return trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $value));
    }
}
