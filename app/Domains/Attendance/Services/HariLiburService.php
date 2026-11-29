<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\HariLibur;
use Carbon\CarbonImmutable;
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
 * A holiday never produces an absence. For days already closed, every
 * change goes through PenutupanPresensiService::sesuaikanHariTertutup in
 * the same transaction: a holiday added over closed school days removes
 * their automatic absences; deleting or shortening a holiday over a closed
 * day is refused (PelanggaranAturanPresensi). Changes are logged by the
 * model's LogsActivity trait (log "presensi"), with the holiday's label
 * kept for when it is deleted.
 */
class HariLiburService
{
    public function __construct(private PenutupanPresensiService $penutupan) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     * @throws PelanggaranAturanPresensi
     */
    public function tambah(array $data): HariLibur
    {
        $valid = $this->validasi($data);

        return DB::transaction(function () use ($valid): HariLibur {
            $libur = HariLibur::create($valid);
            $this->sesuaikan($libur, [$libur]);

            return $libur;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     * @throws PelanggaranAturanPresensi
     */
    public function ubah(HariLibur $hariLibur, array $data): HariLibur
    {
        $valid = $this->validasi($data);

        return DB::transaction(function () use ($hariLibur, $valid): HariLibur {
            $terkunci = HariLibur::query()->lockForUpdate()->findOrFail($hariLibur->getKey());
            $sebelum = clone $terkunci;
            $terkunci->update($valid);
            $this->sesuaikan($terkunci, [$sebelum, $terkunci]);

            return $hariLibur->refresh();
        });
    }

    /**
     * @throws PelanggaranAturanPresensi
     */
    public function hapus(HariLibur $hariLibur): void
    {
        DB::transaction(function () use ($hariLibur): void {
            $terkunci = HariLibur::query()->lockForUpdate()->findOrFail($hariLibur->getKey());
            $terkunci->delete();
            $this->sesuaikan($terkunci, [$terkunci]);
        });
    }

    /**
     * Every date and group the holidays in $rentang cover (before and after
     * a change), handed to the closing service.
     *
     * @param  list<HariLibur>  $rentang
     *
     * @throws PelanggaranAturanPresensi
     */
    private function sesuaikan(HariLibur $libur, array $rentang): void
    {
        $tanggal = [];
        $kelompok = [];

        foreach ($rentang as $satu) {
            $sampai = $satu->tanggal_selesai->toDateString();

            for ($hari = CarbonImmutable::parse($satu->tanggal_mulai->toDateString()); $hari->toDateString() <= $sampai; $hari = $hari->addDay()) {
                $tanggal[] = $hari->toDateString();
            }

            foreach ($satu->kelompok === null ? KelompokPresensi::cases() : [$satu->kelompok] as $untuk) {
                $kelompok[$untuk->value] = $untuk;
            }
        }

        $this->penutupan->sesuaikanHariTertutup($libur, array_values(array_unique($tanggal)), array_values($kelompok));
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
