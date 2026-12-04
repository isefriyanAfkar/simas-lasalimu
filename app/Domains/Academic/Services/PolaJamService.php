<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\AksiAkademik;
use App\Domains\Academic\Enums\JenisSlotJam;
use App\Domains\Academic\Models\HariPeriodeKhusus;
use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Academic\Models\SlotPolaJam;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KeunikanDatabase;
use App\Domains\Foundation\Services\WaktuSekolah;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidatorInstance;

/**
 * The only place that writes lesson time patterns (pola jam) and their
 * slots.
 *
 * Rules:
 * - nama is trimmed and its inner whitespace collapsed (Unicode-aware), at
 *   most 50 characters, unique (case-insensitive, as the column collation
 *   is); checked after the pattern rows are locked, and a unique index
 *   violation that still happens becomes a field error
 * - a pattern has 1 to SLOT_MAKS slots; each has a jenis (JenisSlotJam) and
 *   a mulai and selesai "HH:MM" on the school's clock ("HH:MM:00" is
 *   accepted), with mulai before selesai on the same day
 * - slots never overlap; one may start the minute another ends, and gaps
 *   are allowed. The error goes to the slot that starts later, under the
 *   key the form gave it, and names the slot it runs into
 * - the slots are stored in order of mulai (urutan 1, 2, ...), whatever
 *   order they were sent in; saving replaces all of them
 * - salin makes a new pattern "Salinan <nama>" (numbered "(2)", "(3)" when
 *   taken, the source name shortened to stay within 50 characters) with the
 *   same slots, free to change
 * - the slots of a pattern used by a weekly version or a special period
 *   that has started (dated today or earlier) never change, so a past date
 *   keeps the times that held on it: copy it, change the copy and schedule
 *   that. Its name may still change, since a name changes no lesson time
 * - hapus removes the pattern and its slots, only while no weekly version
 *   and no special period uses it, whatever their dates; the message says
 *   how many do
 *
 * Locks, in this order: the pattern (for update), then locking counts of
 * the weekly versions and of the period days that use it, the same order
 * PolaJamMingguanService and PeriodeKhususService follow.
 *
 * Logged: nama by the model's LogsActivity trait (log "akademik", with the
 * pattern's label kept for when it is deleted); every change of the slots
 * explicitly, old and new as "07.00–07.45 Pelajaran", in the same
 * transaction; a copy explicitly, naming its source.
 */
class PolaJamService
{
    public const int SLOT_MAKS = 20;

    public const string PESAN_TERKUNCI = 'Pola jam ini sudah dipakai jadwal yang mulai berlaku, jadi slotnya tidak bisa diubah. Salin pola ini, ubah salinannya, lalu jadwalkan salinan itu.';

    public function __construct(private WaktuSekolah $waktuSekolah) {}

    /**
     * Two first saves into an empty table can deadlock on the gap lock; the
     * retry then sees the other row and fails validation.
     */
    private const int ATTEMPTS = 3;

    private const int NAMA_MAKS = 50;

    private const string POLA_JAM = '/^([01]\d|2[0-3]):[0-5]\d(:00)?\z/';

    /**
     * @var array<string, array{string, string}>
     */
    private const array INDEKS_UNIK = [
        'pola_jam_nama_unique' => ['nama', 'Nama ini baru saja dipakai pola jam lain. Periksa daftar, lalu simpan lagi.'],
    ];

    /**
     * @param  array<string, mixed>  $data  nama, and slot: a list of {jenis, mulai, selesai}
     *
     * @throws ValidationException
     */
    public function buat(User $pelaku, array $data): PolaJam
    {
        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): PolaJam => DB::transaction(function () use ($pelaku, $data): PolaJam {
            $valid = $this->validasi($data, null);

            $polaJam = PolaJam::create(['nama' => $valid['nama']]);
            $this->tulisSlot($polaJam, $valid['slot']);
            $this->catatSlot($pelaku, $polaJam, [], self::ringkasan($valid['slot']));

            return $polaJam;
        }, self::ATTEMPTS));
    }

    /**
     * @param  array<string, mixed>  $data  nama, and slot: a list of {jenis, mulai, selesai}
     *
     * @throws ValidationException
     */
    public function ubah(User $pelaku, PolaJam $polaJam, array $data): PolaJam
    {
        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): PolaJam => DB::transaction(function () use ($pelaku, $polaJam, $data): PolaJam {
            $valid = $this->validasi($data, $polaJam);
            $terkunci = PolaJam::query()->lockForUpdate()->findOrFail($polaJam->getKey());

            $lama = self::ringkasan($this->slotTersimpan($terkunci));
            $baru = self::ringkasan($valid['slot']);

            $terkunci->update(['nama' => $valid['nama']]);

            if ($lama !== $baru) {
                $this->pastikanSlotBolehDiubah($terkunci);
                SlotPolaJam::query()->where('pola_jam_id', $terkunci->getKey())->delete();
                $this->tulisSlot($terkunci, $valid['slot']);
                $this->catatSlot($pelaku, $terkunci, $lama, $baru);
            }

            return $polaJam->refresh();
        }, self::ATTEMPTS));
    }

    /**
     * @throws ValidationException
     */
    public function salin(User $pelaku, PolaJam $polaJam): PolaJam
    {
        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): PolaJam => DB::transaction(function () use ($pelaku, $polaJam): PolaJam {
            PolaJam::query()->lockForUpdate()->get(['id']);
            $sumber = PolaJam::query()->findOrFail($polaJam->getKey());

            $salinan = PolaJam::create(['nama' => $this->namaSalinan($sumber->nama)]);
            $this->tulisSlot($salinan, $this->slotTersimpan($sumber));

            activity(AktivitasAkademik::LOG_NAME)
                ->causedBy($pelaku)
                ->performedOn($salinan)
                ->event(AksiAkademik::PolaJamDisalin->value)
                ->withProperty('sumber', ['id' => $sumber->getKey(), 'label' => AktivitasAkademik::label($sumber)])
                ->log(AksiAkademik::PolaJamDisalin->label());

            return $salinan;
        }, self::ATTEMPTS));
    }

    public function hapus(User $pelaku, PolaJam $polaJam): void
    {
        DB::transaction(function () use ($polaJam): void {
            $terkunci = PolaJam::query()->lockForUpdate()->findOrFail($polaJam->getKey());
            $jumlahMingguan = PolaJamMingguan::query()->where('pola_jam_id', $terkunci->getKey())->sharedLock()->count();
            $jumlahPeriode = HariPeriodeKhusus::query()->where('pola_jam_id', $terkunci->getKey())->sharedLock()->distinct()->count('periode_khusus_id');

            if ($jumlahMingguan > 0 || $jumlahPeriode > 0) {
                throw PelanggaranAturanAkademik::polaJamDipakai($terkunci->nama, $jumlahMingguan, $jumlahPeriode);
            }

            SlotPolaJam::query()->where('pola_jam_id', $terkunci->getKey())->delete();
            $terkunci->delete();
        });
    }

    /**
     * The slots of a pattern used by a weekly version that has started
     * (dated today or earlier) never change, so a past date keeps the times
     * that held on it. Runs after the pattern is locked; the versions are
     * counted with a locking read.
     *
     * @throws ValidationException
     */
    private function pastikanSlotBolehDiubah(PolaJam $polaJam): void
    {
        $dipakai = PolaJamMingguan::query()
            ->where('pola_jam_id', $polaJam->getKey())
            ->whereDate('berlaku_mulai', '<=', $this->waktuSekolah->hariIni())
            ->sharedLock()
            ->count();

        $dipakaiPeriode = HariPeriodeKhusus::query()
            ->join('periode_khusus', 'periode_khusus.id', '=', 'hari_periode_khusus.periode_khusus_id')
            ->where('hari_periode_khusus.pola_jam_id', $polaJam->getKey())
            ->whereDate('periode_khusus.tanggal_mulai', '<=', $this->waktuSekolah->hariIni())
            ->sharedLock()
            ->count();

        if ($dipakai > 0 || $dipakaiPeriode > 0) {
            throw ValidationException::withMessages(['slot' => self::PESAN_TERKUNCI]);
        }
    }

    /**
     * Must run inside a transaction: the pattern rows are locked first so
     * two concurrent saves cannot both pass the name check.
     *
     * @param  array<string, mixed>  $data
     * @return array{nama: string, slot: list<array{jenis: JenisSlotJam, mulai: string, selesai: string}>}
     *
     * @throws ValidationException
     */
    private function validasi(array $data, ?PolaJam $abaikan): array
    {
        PolaJam::query()->lockForUpdate()->get(['id']);

        if (is_string($data['nama'] ?? null)) {
            $data['nama'] = trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $data['nama']));
        }

        $slot = [];

        $validator = Validator::make($data, [
            'nama' => ['bail', 'required', 'string', 'max:'.self::NAMA_MAKS, $this->namaBelumDipakai($abaikan)],
            'slot' => ['bail', 'required', 'array', 'max:'.self::SLOT_MAKS],
            'slot.*' => ['array'],
            'slot.*.jenis' => ['required', 'string', Rule::enum(JenisSlotJam::class)],
            'slot.*.mulai' => ['bail', 'required', 'string', 'regex:'.self::POLA_JAM],
            'slot.*.selesai' => ['bail', 'required', 'string', 'regex:'.self::POLA_JAM],
        ], [
            'slot.required' => 'Isi paling sedikit satu slot.',
            'slot.array' => 'Isi paling sedikit satu slot.',
            'slot.max' => 'Paling banyak '.self::SLOT_MAKS.' slot.',
            'slot.*.array' => 'Slot tidak dikenal.',
            'slot.*.jenis.required' => 'Pilih jenis slot.',
            'slot.*.jenis.*' => 'Jenis slot tidak dikenal.',
            'slot.*.mulai.required' => 'Isi jam mulai.',
            'slot.*.mulai.*' => 'Jam mulai tidak valid. Pakai jam dan menit, misalnya 07:00.',
            'slot.*.selesai.required' => 'Isi jam selesai.',
            'slot.*.selesai.*' => 'Jam selesai tidak valid. Pakai jam dan menit, misalnya 07:45.',
        ], [
            'nama' => 'nama',
            'slot' => 'slot',
        ]);

        $validator->after(function (ValidatorInstance $validator) use ($data, &$slot): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            /** @var array<int|string, array{jenis: string, mulai: string, selesai: string}> $masukan */
            $masukan = $data['slot'];
            $slot = $this->periksaUrutanSlot($validator, $masukan);
        });

        /** @var array{nama: string} $valid */
        $valid = $validator->validate();

        return ['nama' => $valid['nama'], 'slot' => $slot];
    }

    /**
     * Each slot ends after it starts, and no slot starts before the latest
     * end so far, in order of mulai (a stable sort, so of two slots with the
     * same start the one sent later is refused). Returns the slots in that
     * order, with times as "HH:MM:00".
     *
     * @param  array<int|string, array{jenis: string, mulai: string, selesai: string}>  $masukan
     * @return list<array{jenis: JenisSlotJam, mulai: string, selesai: string}>
     */
    private function periksaUrutanSlot(ValidatorInstance $validator, array $masukan): array
    {
        $slot = [];

        foreach ($masukan as $kunci => $isi) {
            $mulai = substr($isi['mulai'], 0, 5).':00';
            $selesai = substr($isi['selesai'], 0, 5).':00';

            if ($selesai <= $mulai) {
                $validator->errors()->add("slot.{$kunci}.selesai", 'Jam selesai harus sesudah jam mulai.');
            }

            $slot[$kunci] = ['jenis' => JenisSlotJam::from($isi['jenis']), 'mulai' => $mulai, 'selesai' => $selesai];
        }

        if ($validator->errors()->isNotEmpty()) {
            return [];
        }

        uasort($slot, fn (array $a, array $b): int => $a['mulai'] <=> $b['mulai']);

        $terakhir = null;

        foreach ($slot as $kunci => $isi) {
            if ($terakhir !== null && $isi['mulai'] < $terakhir['selesai']) {
                $validator->errors()->add("slot.{$kunci}.mulai", 'Bertabrakan dengan slot '.self::label($terakhir).'.');
            }

            if ($terakhir === null || $isi['selesai'] > $terakhir['selesai']) {
                $terakhir = $isi;
            }
        }

        return array_values($slot);
    }

    /**
     * @param  list<array{jenis: JenisSlotJam, mulai: string, selesai: string}>  $slot  in order of mulai
     */
    private function tulisSlot(PolaJam $polaJam, array $slot): void
    {
        foreach ($slot as $indeks => $isi) {
            SlotPolaJam::create([
                'pola_jam_id' => $polaJam->getKey(),
                'urutan' => $indeks + 1,
                'mulai' => $isi['mulai'],
                'selesai' => $isi['selesai'],
                'jenis' => $isi['jenis'],
            ]);
        }
    }

    /**
     * @return list<array{jenis: JenisSlotJam, mulai: string, selesai: string}>
     */
    private function slotTersimpan(PolaJam $polaJam): array
    {
        return SlotPolaJam::query()
            ->where('pola_jam_id', $polaJam->getKey())
            ->orderBy('urutan')
            ->get()
            ->map(fn (SlotPolaJam $slot): array => ['jenis' => $slot->jenis, 'mulai' => $slot->mulai, 'selesai' => $slot->selesai])
            ->all();
    }

    /**
     * @param  list<string>  $lama
     * @param  list<string>  $baru
     */
    private function catatSlot(User $pelaku, PolaJam $polaJam, array $lama, array $baru): void
    {
        activity(AktivitasAkademik::LOG_NAME)
            ->causedBy($pelaku)
            ->performedOn($polaJam)
            ->event(AksiAkademik::PolaJamSlotDiubah->value)
            ->withChanges(['attributes' => ['slot' => $baru], 'old' => ['slot' => $lama]])
            ->log(AksiAkademik::PolaJamSlotDiubah->label());
    }

    /**
     * "Salinan Senin", or "Salinan Senin (2)", "(3)", ... when taken; the
     * source name is shortened so the result fits in NAMA_MAKS characters.
     * Runs after the pattern rows are locked.
     */
    private function namaSalinan(string $nama): string
    {
        for ($nomor = 1; ; $nomor++) {
            $akhiran = $nomor === 1 ? '' : " ({$nomor})";
            $calon = rtrim(mb_substr("Salinan {$nama}", 0, self::NAMA_MAKS - mb_strlen($akhiran))).$akhiran;

            if (! PolaJam::query()->where('nama', $calon)->exists()) {
                return $calon;
            }
        }
    }

    private function namaBelumDipakai(?PolaJam $abaikan): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($abaikan): void {
            $dipakai = PolaJam::query()
                ->where('nama', $value)
                ->when($abaikan, fn ($query) => $query->whereKeyNot($abaikan?->getKey()))
                ->exists();

            if ($dipakai) {
                $fail('Nama ini sudah dipakai pola jam lain.');
            }
        };
    }

    /**
     * "07.00–07.45 Pelajaran", one per slot in order.
     *
     * @param  list<array{jenis: JenisSlotJam, mulai: string, selesai: string}>  $slot
     * @return list<string>
     */
    private static function ringkasan(array $slot): array
    {
        return array_map(fn (array $isi): string => self::rentang($isi).' '.$isi['jenis']->label(), $slot);
    }

    /**
     * "Pelajaran 08.00–08.45".
     *
     * @param  array{jenis: JenisSlotJam, mulai: string, selesai: string}  $slot
     */
    private static function label(array $slot): string
    {
        return $slot['jenis']->label().' '.self::rentang($slot);
    }

    /**
     * "08.00–08.45".
     *
     * @param  array{jenis: JenisSlotJam, mulai: string, selesai: string}  $slot
     */
    private static function rentang(array $slot): string
    {
        return str_replace(':', '.', substr($slot['mulai'], 0, 5)).'–'.str_replace(':', '.', substr($slot['selesai'], 0, 5));
    }
}
