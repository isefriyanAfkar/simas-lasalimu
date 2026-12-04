<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\AksiPresensi;
use App\Domains\Attendance\Enums\FormatRfid;
use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Models\PenutupanPresensi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The only place that writes the attendance settings
 * (App\Domains\Foundation\Settings\PengaturanPresensi).
 *
 * Rules:
 * - only a user with Update:WaktuPresensi (operator, and super_admin
 *   through Gate::before) may save them
 * - mulai_berlaku is empty or a Y-m-d date; a new one is not before today
 *   (WaktuSekolah), today only before arrival opens today
 *   (JadwalPresensi::bukaHariIni; any time when today has no school), and
 *   once any day is closed it is not moved earlier. So the closing never
 *   makes absent those who came before attendance was switched on. A date
 *   already past is kept as it is when other settings change
 * - format_rfid is desimal or heksadesimal. While an active RFID card
 *   exists, a new format needs kartu_uji: one registered card read by the
 *   reader, which must match an active RFID card when read in the new
 *   format (KodeKartu::normalkanRfid). Stored codes are already in their
 *   normal form, so they stay as they are. The reading is not logged
 * - a change is logged (log "presensi", event pengaturan_presensi_diubah)
 *   with old and new values, in the same transaction; a save without
 *   changes logs nothing
 */
class PengaturanPresensiService
{
    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function simpan(User $pelaku, array $data): PengaturanPresensi
    {
        if (! $pelaku->can('Update:WaktuPresensi')) {
            throw new AuthorizationException('Anda tidak boleh mengubah pengaturan presensi.');
        }

        /** @var array{mulai_berlaku?: string|null, format_rfid: string, kartu_uji?: string|null} $valid */
        $valid = Validator::make($data, [
            'mulai_berlaku' => ['nullable', 'date_format:Y-m-d'],
            'format_rfid' => ['required', 'string', Rule::enum(FormatRfid::class)],
            'kartu_uji' => ['nullable', 'string', 'max:100'],
        ], [], ['mulai_berlaku' => 'mulai berlaku', 'format_rfid' => 'format pembaca RFID', 'kartu_uji' => 'kartu uji'])->validate();

        return DB::transaction(function () use ($pelaku, $valid): PengaturanPresensi {
            $pengaturan = app(PengaturanPresensi::class);
            $sebelum = $this->snapshot($pengaturan);

            $mulaiBerlaku = filled($valid['mulai_berlaku'] ?? null) ? (string) $valid['mulai_berlaku'] : null;
            $this->periksaMulaiBerlaku($pengaturan->mulai_berlaku, $mulaiBerlaku);

            $pengaturan->mulai_berlaku = $mulaiBerlaku;
            $formatRfid = FormatRfid::from($valid['format_rfid']);
            $this->periksaFormatRfid($pengaturan->format_rfid, $formatRfid, $valid['kartu_uji'] ?? null);

            $pengaturan->format_rfid = $formatRfid;
            $pengaturan->save();

            $sesudah = $this->snapshot($pengaturan);
            $berubah = array_filter($sesudah, fn (?string $nilai, string $kunci): bool => $nilai !== $sebelum[$kunci], ARRAY_FILTER_USE_BOTH);

            if ($berubah !== []) {
                activity('presensi')
                    ->causedBy($pelaku)
                    ->event(AksiPresensi::PengaturanDiubah->value)
                    ->withChanges(['attributes' => $berubah, 'old' => array_intersect_key($sebelum, $berubah)])
                    ->log(AksiPresensi::PengaturanDiubah->label());
            }

            return $pengaturan;
        });
    }

    /**
     * @throws ValidationException
     */
    private function periksaMulaiBerlaku(?string $lama, ?string $baru): void
    {
        if ($baru === null || $baru === $lama) {
            return;
        }

        $hariIni = app(WaktuSekolah::class)->hariIni();

        if ($baru < $hariIni) {
            throw ValidationException::withMessages(['mulai_berlaku' => "Presensi berlaku mulai tidak boleh sebelum hari ini ({$hariIni})."]);
        }

        $buka = $baru === $hariIni ? app(JadwalPresensi::class)->bukaHariIni() : null;

        if ($buka !== null && app(WaktuSekolah::class)->sekarang()->format('H:i') >= substr($buka, 0, 5)) {
            $besok = app(WaktuSekolah::class)->sekarang()->addDay()->toDateString();

            throw ValidationException::withMessages(['mulai_berlaku' => 'Presensi hari ini sudah dibuka pukul '.PresensiGerbangService::tampilJam($buka).", jadi presensi berlaku mulai paling cepat besok ({$besok})."]);
        }

        if ($lama !== null && $baru < $lama && PenutupanPresensi::query()->exists()) {
            throw ValidationException::withMessages(['mulai_berlaku' => 'Presensi berlaku mulai tidak boleh dimundurkan karena sudah ada hari presensi yang ditutup. Untuk hari yang terlewat, isi presensi manual.']);
        }
    }

    /**
     * @throws ValidationException
     */
    private function periksaFormatRfid(FormatRfid $lama, FormatRfid $baru, ?string $kartuUji): void
    {
        $kartuRfidAktif = KartuPresensi::query()->where('jenis', JenisKartu::Rfid->value)->whereNull('dinonaktifkan_pada');

        if ($baru === $lama || ! (clone $kartuRfidAktif)->exists()) {
            return;
        }

        if (blank($kartuUji)) {
            throw ValidationException::withMessages(['kartu_uji' => 'Tempelkan satu kartu yang sudah terdaftar untuk memeriksa format baru.']);
        }

        $kode = KodeKartu::normalkanRfid((string) $kartuUji, $baru);

        if ($kode === null || ! $kartuRfidAktif->where('kode', $kode)->exists()) {
            throw ValidationException::withMessages(['kartu_uji' => 'Kartu tidak dikenali dengan format ini. Pastikan format sesuai alat pembaca.']);
        }
    }

    /**
     * @return array{mulai_berlaku: string|null, format_rfid: string}
     */
    private function snapshot(PengaturanPresensi $pengaturan): array
    {
        return [
            'mulai_berlaku' => $pengaturan->mulai_berlaku,
            'format_rfid' => $pengaturan->format_rfid->value,
        ];
    }
}
