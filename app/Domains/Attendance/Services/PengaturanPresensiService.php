<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\AksiPresensi;
use App\Domains\Attendance\Enums\FormatRfid;
use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Models\PenutupanJurnal;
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
 * Satu-satunya penulis pengaturan presensi
 * (App\Domains\Foundation\Settings\PengaturanPresensi).
 *
 * Aturan:
 * - hanya pengguna dengan Update:WaktuPresensi (operator, dan super_admin
 *   lewat Gate::before) yang boleh menyimpan;
 * - mulai_berlaku kosong atau tanggal Y-m-d. Tanggal baru tidak sebelum
 *   hari ini (WaktuSekolah); hari ini hanya sebelum jam masuk dibuka hari
 *   ini (JadwalPresensi::bukaHariIni; kapan saja kalau hari ini bukan hari
 *   sekolah); dan sesudah ada hari yang ditutup, tidak dimundurkan. Dengan
 *   begitu penutupan tidak pernah membuat alpa orang yang datang sebelum
 *   presensi dinyalakan. Tanggal yang sudah lewat dipertahankan apa adanya
 *   saat pengaturan lain diubah;
 * - format_rfid desimal atau heksadesimal. Selama ada kartu RFID aktif,
 *   format baru butuh kartu_uji: satu kartu terdaftar yang dibaca alat,
 *   yang harus cocok dengan kartu RFID aktif saat dibaca dengan format baru
 *   (KodeKartu::normalkanRfid). Kode tersimpan sudah dalam bentuk
 *   normalnya, jadi tidak diubah. Bacaannya tidak dicatat di log;
 * - jurnal_mulai_berlaku kosong atau tanggal Y-m-d. Tanggal baru tidak
 *   sebelum hari ini (hari ini boleh kapan saja, karena satu tanggal baru
 *   ditutup sesudah harinya lewat), dan sesudah ada tanggal jurnal yang
 *   ditutup, tidak dimundurkan. Yang sudah lewat dipertahankan apa adanya.
 *   Kunci yang tidak dikirim dianggap kosong, seperti mulai_berlaku;
 * - perubahan dicatat (log "presensi", event pengaturan_presensi_diubah)
 *   dengan nilai lama dan baru, dalam transaksi yang sama; simpan tanpa
 *   perubahan tidak mencatat apa pun.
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

        /** @var array{mulai_berlaku?: string|null, format_rfid: string, kartu_uji?: string|null, jurnal_mulai_berlaku?: string|null} $valid */
        $valid = Validator::make($data, [
            'mulai_berlaku' => ['nullable', 'date_format:Y-m-d'],
            'format_rfid' => ['required', 'string', Rule::enum(FormatRfid::class)],
            'kartu_uji' => ['nullable', 'string', 'max:100'],
            'jurnal_mulai_berlaku' => ['nullable', 'date_format:Y-m-d'],
        ], [], ['mulai_berlaku' => 'mulai berlaku', 'format_rfid' => 'format pembaca RFID', 'kartu_uji' => 'kartu uji', 'jurnal_mulai_berlaku' => 'jurnal mengajar berlaku mulai'])->validate();

        return DB::transaction(function () use ($pelaku, $valid): PengaturanPresensi {
            $pengaturan = app(PengaturanPresensi::class);
            $sebelum = $this->snapshot($pengaturan);

            $mulaiBerlaku = filled($valid['mulai_berlaku'] ?? null) ? (string) $valid['mulai_berlaku'] : null;
            $this->periksaMulaiBerlaku($pengaturan->mulai_berlaku, $mulaiBerlaku);

            $pengaturan->mulai_berlaku = $mulaiBerlaku;
            $formatRfid = FormatRfid::from($valid['format_rfid']);
            $this->periksaFormatRfid($pengaturan->format_rfid, $formatRfid, $valid['kartu_uji'] ?? null);

            $pengaturan->format_rfid = $formatRfid;
            $jurnalMulaiBerlaku = filled($valid['jurnal_mulai_berlaku'] ?? null) ? (string) $valid['jurnal_mulai_berlaku'] : null;
            $this->periksaJurnalMulaiBerlaku($pengaturan->jurnal_mulai_berlaku, $jurnalMulaiBerlaku);

            $pengaturan->jurnal_mulai_berlaku = $jurnalMulaiBerlaku;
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
     * Tanggal baru tidak sebelum hari ini; yang sudah lewat dipertahankan
     * apa adanya; tidak dimundurkan sesudah ada tanggal jurnal yang
     * ditutup. Hari ini boleh kapan saja, karena tanggal baru ditutup
     * sesudah harinya lewat.
     *
     * @throws ValidationException
     */
    private function periksaJurnalMulaiBerlaku(?string $lama, ?string $baru): void
    {
        if ($baru === null || $baru === $lama) {
            return;
        }

        $hariIni = app(WaktuSekolah::class)->hariIni();

        if ($baru < $hariIni) {
            throw ValidationException::withMessages(['jurnal_mulai_berlaku' => "Jurnal mengajar berlaku mulai tidak boleh sebelum hari ini ({$hariIni})."]);
        }

        if ($lama !== null && $baru < $lama && PenutupanJurnal::query()->exists()) {
            throw ValidationException::withMessages(['jurnal_mulai_berlaku' => 'Jurnal mengajar berlaku mulai tidak boleh dimundurkan karena sudah ada tanggal jurnal yang ditutup.']);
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
     * @return array{mulai_berlaku: string|null, format_rfid: string, jurnal_mulai_berlaku: string|null}
     */
    private function snapshot(PengaturanPresensi $pengaturan): array
    {
        return [
            'mulai_berlaku' => $pengaturan->mulai_berlaku,
            'format_rfid' => $pengaturan->format_rfid->value,
            'jurnal_mulai_berlaku' => $pengaturan->jurnal_mulai_berlaku,
        ];
    }
}
