<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Domains\Foundation\Services\KeunikanDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The only place that writes time exceptions.
 *
 * Rules:
 * - tanggal is a Y-m-d date and kelompok is siswa or ptk; at most one
 *   exception per date and group
 * - the four times follow AturanJamPresensi
 * - keterangan (why) is required, trimmed and its inner whitespace
 *   collapsed, at most 255 characters
 *
 * The one-per-date-and-group check runs inside a transaction that first
 * locks the rows of that date (attempts, as two first saves can deadlock on
 * the gap lock); KeunikanDatabase turns a unique index violation that still
 * happens into a field error. Changes are logged by the model's
 * LogsActivity trait (log "presensi"), with the label kept for when it is
 * deleted.
 *
 * For days already closed, every change goes through
 * PenutupanPresensiService::sesuaikanHariTertutup in the same transaction:
 * an exception that makes a closed day without school a school day is
 * refused (PelanggaranAturanPresensi); removing the exception of a closed
 * weekend school day removes that day's automatic absences.
 */
class PengecualianWaktuPresensiService
{
    public function __construct(private PenutupanPresensiService $penutupan) {}

    private const int ATTEMPTS = 3;

    /**
     * @var array<string, array{string, string}>
     */
    private const array INDEKS_UNIK = [
        'pengecualian_waktu_presensi_tanggal_kelompok_unique' => ['tanggal', 'Tanggal ini baru saja diberi pengecualian untuk kelompok yang sama. Periksa daftar, lalu simpan lagi.'],
    ];

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     * @throws PelanggaranAturanPresensi
     */
    public function tambah(array $data): PengecualianWaktuPresensi
    {
        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): PengecualianWaktuPresensi => DB::transaction(function () use ($data): PengecualianWaktuPresensi {
            $pengecualian = PengecualianWaktuPresensi::create($this->validasi($data, null));
            $this->sesuaikan($pengecualian, [$pengecualian]);

            return $pengecualian;
        }, self::ATTEMPTS));
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     * @throws PelanggaranAturanPresensi
     */
    public function ubah(PengecualianWaktuPresensi $pengecualian, array $data): PengecualianWaktuPresensi
    {
        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): PengecualianWaktuPresensi => DB::transaction(function () use ($pengecualian, $data): PengecualianWaktuPresensi {
            $terkunci = PengecualianWaktuPresensi::query()->lockForUpdate()->findOrFail($pengecualian->getKey());
            $sebelum = clone $terkunci;
            $terkunci->update($this->validasi($data, $terkunci));
            $this->sesuaikan($terkunci, [$sebelum, $terkunci]);

            return $pengecualian->refresh();
        }, self::ATTEMPTS));
    }

    /**
     * @throws PelanggaranAturanPresensi
     */
    public function hapus(PengecualianWaktuPresensi $pengecualian): void
    {
        DB::transaction(function () use ($pengecualian): void {
            $terkunci = PengecualianWaktuPresensi::query()->lockForUpdate()->findOrFail($pengecualian->getKey());
            $terkunci->delete();
            $this->sesuaikan($terkunci, [$terkunci]);
        });
    }

    /**
     * The dates and groups of the exceptions in $sebelumSesudah (before and
     * after a change), handed to the closing service.
     *
     * @param  list<PengecualianWaktuPresensi>  $sebelumSesudah
     *
     * @throws PelanggaranAturanPresensi
     */
    private function sesuaikan(PengecualianWaktuPresensi $pengecualian, array $sebelumSesudah): void
    {
        $tanggal = [];
        $kelompok = [];

        foreach ($sebelumSesudah as $satu) {
            $tanggal[] = $satu->tanggal->toDateString();
            $kelompok[$satu->kelompok->value] = $satu->kelompok;
        }

        $this->penutupan->sesuaikanHariTertutup($pengecualian, array_values(array_unique($tanggal)), array_values($kelompok));
    }

    /**
     * Must run inside a transaction: the rows of the date are locked before
     * the one-per-date-and-group check.
     *
     * @param  array<string, mixed>  $data
     * @return array{tanggal: string, kelompok: KelompokPresensi, mulai_masuk: string, batas_masuk: string, mulai_pulang: string, batas_pulang: string, keterangan: string}
     *
     * @throws ValidationException
     */
    private function validasi(array $data, ?PengecualianWaktuPresensi $abaikan): array
    {
        if (is_string($data['keterangan'] ?? null)) {
            $data['keterangan'] = self::normalizeSpaces($data['keterangan']);
        }

        $validator = Validator::make($data, [
            'tanggal' => ['bail', 'required', 'date_format:Y-m-d'],
            'kelompok' => ['bail', 'required', 'string', Rule::enum(KelompokPresensi::class)],
            'keterangan' => ['required', 'string', 'max:255'],
        ], [], ['tanggal' => 'tanggal', 'kelompok' => 'kelompok', 'keterangan' => 'keterangan']);

        $validator->after(function ($validator) use ($data, $abaikan): void {
            if ($validator->errors()->hasAny(['tanggal', 'kelompok'])) {
                return;
            }

            $kelompok = KelompokPresensi::from((string) $data['kelompok']);
            $bentrok = PengecualianWaktuPresensi::query()
                ->where('tanggal', $data['tanggal'])
                ->lockForUpdate()
                ->get()
                ->contains(fn (PengecualianWaktuPresensi $lain): bool => $lain->kelompok === $kelompok && ! $lain->is($abaikan));

            if ($bentrok) {
                $validator->errors()->add('tanggal', "Sudah ada pengecualian jam untuk {$kelompok->label()} pada {$data['tanggal']}. Ubah yang itu saja.");
            }
        });

        // Report the field errors and the time errors together.
        $galat = $validator->fails() ? $validator->errors()->toArray() : [];

        try {
            $jam = AturanJamPresensi::validasi($data);
        } catch (ValidationException $exception) {
            throw ValidationException::withMessages([...$galat, ...$exception->errors()]);
        }

        if ($galat !== []) {
            throw ValidationException::withMessages($galat);
        }

        /** @var array{tanggal: string, kelompok: string, keterangan: string} $valid */
        $valid = $validator->validated();

        return [
            'tanggal' => $valid['tanggal'],
            'kelompok' => KelompokPresensi::from($valid['kelompok']),
            ...$jam,
            'keterangan' => $valid['keterangan'],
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
