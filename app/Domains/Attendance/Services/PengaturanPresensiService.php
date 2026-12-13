<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\AksiPresensi;
use App\Domains\Attendance\Models\PenutupanJurnal;
use App\Domains\Attendance\Models\PenutupanPresensi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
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
 * - jurnal_mulai_berlaku kosong atau tanggal Y-m-d. Tanggal baru tidak
 *   sebelum hari ini (hari ini boleh kapan saja, karena satu tanggal baru
 *   ditutup sesudah harinya lewat), dan sesudah ada tanggal jurnal yang
 *   ditutup, tidak dimundurkan. Yang sudah lewat dipertahankan apa adanya.
 *   Kunci yang tidak dikirim dianggap kosong, seperti mulai_berlaku;
 * - poin_mulai_berlaku kosong atau tanggal Y-m-d: tanggal pertama poin
 *   otomatis (alpa, terlambat, bolos) berlaku, kosong berarti belum
 *   berlaku sama sekali. Tanggal baru tidak sebelum hari ini (masa sebelum
 *   titik nol sudah diwakili saldo awal dari aplikasi lama; hitung mundur
 *   berisiko menghitung alpa dua kali dan melempar banyak siswa ke tahap
 *   tinggi sekaligus); yang sudah lewat dipertahankan apa adanya. Mengisi
 *   atau memajukan ditolak selama masih ada catatan poin otomatis aktif
 *   sebelum tanggal baru. Kunci yang tidak dikirim dianggap kosong;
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

        /** @var array{mulai_berlaku?: string|null, jurnal_mulai_berlaku?: string|null, poin_mulai_berlaku?: string|null} $valid */
        $valid = Validator::make($data, [
            'mulai_berlaku' => ['nullable', 'date_format:Y-m-d'],
            'jurnal_mulai_berlaku' => ['nullable', 'date_format:Y-m-d'],
            'poin_mulai_berlaku' => ['nullable', 'date_format:Y-m-d'],
        ], [], ['mulai_berlaku' => 'mulai berlaku', 'jurnal_mulai_berlaku' => 'jurnal mengajar berlaku mulai', 'poin_mulai_berlaku' => 'poin otomatis berlaku mulai'])->validate();

        return DB::transaction(function () use ($pelaku, $valid): PengaturanPresensi {
            $pengaturan = app(PengaturanPresensi::class);
            $sebelum = $this->snapshot($pengaturan);

            $mulaiBerlaku = filled($valid['mulai_berlaku'] ?? null) ? (string) $valid['mulai_berlaku'] : null;
            $this->periksaMulaiBerlaku($pengaturan->mulai_berlaku, $mulaiBerlaku);

            $pengaturan->mulai_berlaku = $mulaiBerlaku;
            $jurnalMulaiBerlaku = filled($valid['jurnal_mulai_berlaku'] ?? null) ? (string) $valid['jurnal_mulai_berlaku'] : null;
            $this->periksaJurnalMulaiBerlaku($pengaturan->jurnal_mulai_berlaku, $jurnalMulaiBerlaku);

            $pengaturan->jurnal_mulai_berlaku = $jurnalMulaiBerlaku;
            $poinMulaiBerlaku = filled($valid['poin_mulai_berlaku'] ?? null) ? (string) $valid['poin_mulai_berlaku'] : null;
            $this->periksaPoinMulaiBerlaku($pengaturan->poin_mulai_berlaku, $poinMulaiBerlaku);

            $pengaturan->poin_mulai_berlaku = $poinMulaiBerlaku;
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

        $jadwalPresensi = app(JadwalPresensi::class);
        $terawal = $jadwalPresensi->mulaiBerlakuTerawal();

        if ($baru < $terawal) {
            throw ValidationException::withMessages(['mulai_berlaku' => 'Presensi hari ini sudah dibuka pukul '.PresensiGerbangService::tampilJam((string) $jadwalPresensi->bukaHariIni()).", jadi presensi berlaku mulai paling cepat besok ({$terawal})."]);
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
     * Tanggal baru tidak sebelum hari ini, supaya poin otomatis tidak
     * mendadak muncul untuk hari yang sudah lewat; yang sudah lewat
     * dipertahankan apa adanya. Alasannya: masa sebelum titik nol sudah
     * diwakili saldo awal dari aplikasi lama; hitung mundur berisiko
     * menghitung alpa dua kali dan melempar banyak siswa ke tahap tinggi
     * sekaligus.
     *
     * Memajukan tanggal (tanggal baru lebih akhir dari yang lama) atau
     * mengisinya saat masih kosong ditolak selama masih ada catatan poin
     * otomatis aktif bertanggal sebelum tanggal baru (kontrak
     * PoinOtomatisAktif, diisi Kesiswaan), dibaca ulang setiap menyimpan.
     * Pesannya menyebut jumlah catatan dan perintah membatalkannya:
     * simas:hitung-ulang-poin dengan --mulai-berlaku (batas pengganti,
     * tanpa mengubah pengaturan) bila tanggal lama ada; bila pengaturan
     * kosong, tanpa --mulai-berlaku karena perintah itu sudah
     * membatalkannya. Memundurkan atau mengosongkan tidak terkena aturan
     * ini.
     *
     * @throws ValidationException
     */
    private function periksaPoinMulaiBerlaku(?string $lama, ?string $baru): void
    {
        if ($baru === null || $baru === $lama) {
            return;
        }

        $hariIni = app(WaktuSekolah::class)->hariIni();

        if ($baru < $hariIni) {
            throw ValidationException::withMessages(['poin_mulai_berlaku' => "Poin otomatis berlaku mulai tidak boleh sebelum hari ini ({$hariIni})."]);
        }

        if ($lama !== null && $baru < $lama) {
            return;
        }

        $aktif = app(PoinOtomatisAktif::class)->sebelum($baru);

        if ($aktif['jumlah'] > 0 && $aktif['terawal'] !== null) {
            $sampai = min(CarbonImmutable::parse($baru)->subDay()->toDateString(), $hariIni);
            $perintah = "php artisan simas:hitung-ulang-poin --dari={$aktif['terawal']} --sampai={$sampai}".($lama === null ? '' : " --mulai-berlaku={$baru}");

            throw ValidationException::withMessages(['poin_mulai_berlaku' => "Masih ada {$aktif['jumlah']} catatan poin otomatis aktif sebelum {$baru}. Batalkan dulu dengan: {$perintah}"]);
        }
    }

    /**
     * @return array{mulai_berlaku: string|null, jurnal_mulai_berlaku: string|null, poin_mulai_berlaku: string|null}
     */
    private function snapshot(PengaturanPresensi $pengaturan): array
    {
        return [
            'mulai_berlaku' => $pengaturan->mulai_berlaku,
            'jurnal_mulai_berlaku' => $pengaturan->jurnal_mulai_berlaku,
            'poin_mulai_berlaku' => $pengaturan->poin_mulai_berlaku,
        ];
    }
}
