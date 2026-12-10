<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Models\WaktuPresensi;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya penulis waktu presensi mingguan. Waktu itu berupa versi
 * bertanggal: versi pertama setiap kelompok dan hari dalam pekan berasal
 * dari migration (berlaku_mulai null, berlaku sejak awal); perubahan adalah
 * versi baru kelompok dan hari itu, berlaku mulai tanggal yang dipilih.
 * Versi yang tanggalnya sudah tiba tidak pernah diubah atau dihapus,
 * sehingga tanggal yang sudah lewat tetap memakai waktu yang berlaku saat
 * itu (JadwalPresensi::untuk). Versi bertanggal hari ini masih boleh diubah
 * selama aturan di bawah mengizinkan.
 *
 * Aturan ubah:
 * - berlaku_mulai tanggal Y-m-d, tidak sebelum
 *   JadwalPresensi::tanggalBerlakuTerawalUntuk kelompok dan hari itu
 *   dengan jam baru. Hari ini ditolak hanya kalau versi baru akan berlaku
 *   hari ini juga dan presensi kelompok itu hari ini sudah dibuka, atau
 *   jam Mulai masuk barunya sudah lewat; selain itu paling cepat hari ini;
 * - menyimpan lagi untuk tanggal yang sudah punya versi kelompok dan hari
 *   itu mengubah versi tersebut (belum berlaku, menurut aturan di atas);
 * - hari_sekolah menyatakan apakah kelompok itu presensi pada hari itu;
 *   hari sekolah wajib berisi empat jam menurut AturanJamPresensi; hari
 *   yang bukan hari sekolah tidak menyimpan jam (semua null), apa pun yang
 *   dikirim;
 * - versi yang sama dengan versi yang digantikannya (atau dengan versi
 *   tanggal itu) ditolak: "Tidak ada yang berubah."
 *
 * batalkan menghapus versi yang masih boleh dibatalkan menurut
 * JadwalPresensi::bolehDibatalkan: versi bertanggal sesudah hari ini
 * (Terjadwal), atau bertanggal hari ini selama presensi kelompok itu hari
 * ini belum dibuka dan jam Mulai masuk versi sebelumnya belum tiba. Versi yang sudah dihapus ditolak dengan "Jadwal ini sudah dibatalkan.";
 * di halaman Pengaturan Presensi pesan itu hanya tampil kalau dua
 * pembatalan terjadi pada saat yang sama. Selain itu Filament membaca
 * barisnya lagi sebelum aksi berjalan, tidak menemukannya, dan menutup
 * dialog tanpa pesan (diterima; daftar lalu tidak lagi menampilkan versi
 * itu).
 *
 * ubah mengunci semua versi kelompok dan hari itu selama menulis;
 * batalkan hanya mengunci versi yang dihapusnya (ubah, yang mengunci
 * semuanya, tetap menunggunya). Perubahan dicatat trait LogsActivity model
 * (log "presensi"), pembatalan sebagai "Jadwal waktu presensi dibatalkan".
 */
class WaktuPresensiService
{
    public const string PESAN_SAMA = 'Tidak ada yang berubah.';

    public function __construct(private JadwalPresensi $jadwalPresensi) {}

    /**
     * Menyimpan versi baru untuk kelompok dan hari $waktu, atau mengubah
     * versi yang sudah ada pada tanggal berlaku_mulai itu. Tanggal paling
     * awal yang boleh dibaca dari JadwalPresensi::tanggalBerlakuTerawalUntuk.
     *
     * @param  array<string, mixed>  $data  hari_sekolah, keempat jam, dan berlaku_mulai
     *
     * @throws ValidationException
     */
    public function ubah(WaktuPresensi $waktu, array $data): WaktuPresensi
    {
        /** @var array{hari_sekolah: bool, berlaku_mulai: string} $valid */
        $valid = Validator::make($data, [
            'hari_sekolah' => ['required', 'boolean'],
            'berlaku_mulai' => ['bail', 'required', 'date_format:Y-m-d'],
        ], [], ['hari_sekolah' => 'hari sekolah', 'berlaku_mulai' => 'berlaku mulai'])->validate();

        $hariSekolah = (bool) $valid['hari_sekolah'];
        $jam = $hariSekolah ? AturanJamPresensi::validasi($data) : array_fill_keys(AturanJamPresensi::FIELDS, null);
        $jamBaru = $hariSekolah ? new JamPresensi((string) $jam['mulai_masuk'], (string) $jam['batas_masuk'], (string) $jam['mulai_pulang'], (string) $jam['batas_pulang']) : null;
        $terawal = $this->jadwalPresensi->tanggalBerlakuTerawalUntuk($waktu->kelompok, $waktu->hari, $jamBaru);

        if ($valid['berlaku_mulai'] < $terawal) {
            throw ValidationException::withMessages(['berlaku_mulai' => "Waktu presensi baru berlaku paling cepat {$terawal}."]);
        }

        return DB::transaction(function () use ($waktu, $valid, $hariSekolah, $jam): WaktuPresensi {
            $versi = WaktuPresensi::query()
                ->where('kelompok', $waktu->kelompok->value)
                ->where('hari', $waktu->hari->value)
                ->lockForUpdate()
                ->get();
            $sama = $versi->first(fn (WaktuPresensi $satu): bool => $satu->berlaku_mulai?->toDateString() === $valid['berlaku_mulai']);
            $pembanding = $sama ?? $versi
                ->filter(fn (WaktuPresensi $satu): bool => $satu->berlaku_mulai === null || $satu->berlaku_mulai->toDateString() <= $valid['berlaku_mulai'])
                ->sortByDesc(fn (WaktuPresensi $satu): string => $satu->berlaku_mulai?->toDateString() ?? '')
                ->first();
            $baru = ['hari_sekolah' => $hariSekolah, ...$jam];

            if ($pembanding !== null && $pembanding->only(array_keys($baru)) == $baru) {
                throw ValidationException::withMessages(['berlaku_mulai' => self::PESAN_SAMA]);
            }

            if ($sama !== null) {
                $sama->update($baru);

                return $sama;
            }

            return WaktuPresensi::query()->create([
                'kelompok' => $waktu->kelompok,
                'hari' => $waktu->hari,
                'berlaku_mulai' => $valid['berlaku_mulai'],
                ...$baru,
            ]);
        });
    }

    /**
     * Menghapus versi yang masih boleh dibatalkan
     * (JadwalPresensi::bolehDibatalkan, diperiksa pada baris yang dikunci).
     * Versi yang sudah dihapus (dibatalkan lebih dulu di tab lain)
     * dilaporkan seperti itu.
     *
     * @throws PelanggaranAturanPresensi
     */
    public function batalkan(WaktuPresensi $versi): void
    {
        DB::transaction(function () use ($versi): void {
            $terkunci = WaktuPresensi::query()->lockForUpdate()->find($versi->getKey());

            if ($terkunci === null) {
                throw PelanggaranAturanPresensi::jadwalSudahDibatalkan();
            }

            if (! $this->jadwalPresensi->bolehDibatalkan($terkunci)) {
                throw PelanggaranAturanPresensi::versiSudahBerlaku();
            }

            $terkunci->delete();
        });
    }
}
