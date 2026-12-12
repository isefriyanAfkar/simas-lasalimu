<?php

namespace App\Domains\Kesiswaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Penanganan tindak lanjut tahap oleh BK (tindak_lanjut_poin berstatus
 * menunggu menjadi selesai). Tugas dibuat, diaktifkan kembali, dan digugurkan
 * hanya oleh TahapanPoin; Service ini hanya menyelesaikannya.
 *
 * Kunci: berjalan dalam DB::transaction dan lebih dulu mengunci baris
 * ringkasan_poin siswa dan tahun ajaran tugas itu lewat
 * PoinService::kunciRingkasan, kunci yang sama dengan penulisan poin. Jadi
 * penyelesaian dan hitung ulang total (yang bisa menggugurkan tugas) saling
 * berurutan, bukan berbalapan. Tugas dibaca ulang dengan lockForUpdate di
 * bawah kunci itu; tugas yang sudah selesai atau gugur ditolak walaupun
 * model yang dipegang pemanggil sudah usang.
 *
 * Hak (hanya BK) BUKAN urusan Service ini; itu urusan layar. Log aktivitas
 * ('kesiswaan', subjek siswa, pelaku) hanya memuat fakta penyelesaian: id
 * tugas, tahap, dan status baru. Tanggal, hasil, catatan, dan nomor surat
 * adalah teks bebas BK yang bisa memuat rincian pelanggaran rahasia, jadi
 * tidak masuk log.
 */
class TindakLanjutService
{
    public const string LOG_NAME = PoinService::LOG_NAME;

    public function __construct(
        private PoinService $poinService,
        private WaktuSekolah $waktuSekolah,
    ) {}

    /**
     * Menyelesaikan tindak lanjut yang menunggu. $data: tanggal_tindakan
     * (Y-m-d, wajib, tidak sesudah hari ini), hasil (wajib, paling banyak
     * 2000 karakter), catatan (boleh kosong, paling banyak 2000), dan
     * nomor_surat (boleh kosong, paling banyak 100). Isian kosong disimpan
     * sebagai null.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws ValidationException
     */
    public function selesaikan(User $pelaku, TindakLanjutPoin $tugas, array $data): TindakLanjutPoin
    {
        $tanggal = $this->tanggalTindakan($data['tanggal_tindakan'] ?? null);
        $hasil = $this->teks($data['hasil'] ?? null, 'hasil', 2000, true);
        $catatan = $this->teks($data['catatan'] ?? null, 'catatan', 2000, false);
        $nomorSurat = $this->teks($data['nomor_surat'] ?? null, 'nomor_surat', 100, false);

        return DB::transaction(function () use ($pelaku, $tugas, $tanggal, $hasil, $catatan, $nomorSurat): TindakLanjutPoin {
            $this->poinService->kunciRingkasan($tugas->siswa_id, $tugas->tahun_ajaran_id);

            $terkini = TindakLanjutPoin::query()->whereKey($tugas->getKey())->lockForUpdate()->firstOrFail();

            if ($terkini->status !== StatusTindakLanjut::Menunggu) {
                throw ValidationException::withMessages(['hasil' => $terkini->status === StatusTindakLanjut::Selesai
                    ? 'Tindak lanjut ini sudah diselesaikan.'
                    : 'Tindak lanjut ini sudah gugur karena total poin turun. Muat ulang daftar.']);
            }

            $terkini->update([
                'status' => StatusTindakLanjut::Selesai,
                'tanggal_tindakan' => $tanggal,
                'ditangani_oleh' => $pelaku->getKey(),
                'hasil' => $hasil,
                'catatan' => $catatan,
                'nomor_surat' => $nomorSurat,
            ]);

            activity(self::LOG_NAME)
                ->causedBy($pelaku)
                ->performedOn($terkini->siswa)
                ->event('tindak_lanjut_diselesaikan')
                ->withProperties([
                    'tindak_lanjut_poin_id' => $terkini->getKey(),
                    'tahap' => $terkini->tahap->value,
                    'status_baru' => StatusTindakLanjut::Selesai->value,
                ])
                ->log('Tindak lanjut poin diselesaikan');

            return $terkini;
        });
    }

    /**
     * @throws ValidationException
     */
    private function tanggalTindakan(mixed $tanggal): string
    {
        if (is_string($tanggal) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal) === 1) {
            $terurai = CarbonImmutable::createFromFormat('Y-m-d', $tanggal);

            if ($terurai?->format('Y-m-d') === $tanggal) {
                if ($tanggal > $this->waktuSekolah->hariIni()) {
                    throw ValidationException::withMessages(['tanggal_tindakan' => 'Tanggal tindakan tidak boleh sesudah hari ini.']);
                }

                return $tanggal;
            }
        }

        throw ValidationException::withMessages(['tanggal_tindakan' => 'Tanggal tindakan wajib diisi dengan tanggal yang valid.']);
    }

    /**
     * @throws ValidationException
     */
    private function teks(mixed $nilai, string $field, int $maksimum, bool $wajib): ?string
    {
        $teks = is_string($nilai) ? trim($nilai) : '';

        if ($teks === '') {
            if ($wajib) {
                throw ValidationException::withMessages([$field => 'Hasil tindak lanjut wajib diisi.']);
            }

            return null;
        }

        if (mb_strlen($teks) > $maksimum) {
            throw ValidationException::withMessages([$field => "Isian terlalu panjang (paling banyak {$maksimum} karakter)."]);
        }

        return $teks;
    }
}
