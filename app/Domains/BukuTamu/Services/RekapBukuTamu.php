<?php

namespace App\Domains\BukuTamu\Services;

use App\Domains\BukuTamu\Enums\GolonganTamu;
use App\Domains\BukuTamu\Models\Tamu;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use InvalidArgumentException;

/**
 * Rekap bulanan buku tamu (layar dan PDF): jumlah kunjungan (kiriman) dan
 * jumlah orang per golongan menurut tanggal kunjungan, beserta daftar tamu
 * bulan itu tanpa nomor HP dan tanpa saran. Isian yang ditandai sampah
 * tidak dihitung dan tidak didaftar.
 */
class RekapBukuTamu
{
    public function __construct(private HakBukuTamu $hak, private WaktuSekolah $waktuSekolah) {}

    /**
     * @return array{
     *     awal: string,
     *     akhir: string,
     *     golongan: array<string, array{label: string, kunjungan: int, orang: int}>,
     *     total: array{kunjungan: int, orang: int},
     *     tamu: list<array{tanggal: string, jam: string, nama: string, asal: string, keperluan: string, golongan: string, jumlah_orang: int}>
     * }
     *
     * @throws AuthorizationException
     * @throws InvalidArgumentException bila bulan tidak sah atau sesudah bulan berjalan
     */
    public function bulan(User $pelaku, int $tahun, int $bulan): array
    {
        if (! $this->hak->bolehMelihat($pelaku)) {
            throw new AuthorizationException('Anda tidak boleh melihat rekap buku tamu.');
        }

        if ($bulan < 1 || $bulan > 12 || $tahun < 2000 || $tahun > 9999) {
            throw new InvalidArgumentException('Bulan tidak sah.');
        }

        $awal = CarbonImmutable::create($tahun, $bulan, 1, 0, 0, 0, (string) config('app.timezone'));

        if ($awal->isAfter($this->waktuSekolah->sekarang()->startOfMonth())) {
            throw new InvalidArgumentException('Bulan itu belum berjalan.');
        }

        $tamu = Tamu::query()
            ->whereNull('ditandai_sampah_pada')
            ->whereBetween('tanggal', [$awal->toDateString(), $awal->endOfMonth()->toDateString()])
            ->orderBy('waktu')
            ->orderBy('id')
            ->get();

        $golongan = [];

        foreach (GolonganTamu::cases() as $kasus) {
            $bagian = $tamu->where('golongan', $kasus);
            $golongan[$kasus->value] = [
                'label' => $kasus->label(),
                'kunjungan' => $bagian->count(),
                'orang' => (int) $bagian->sum('jumlah_orang'),
            ];
        }

        return [
            'awal' => $awal->toDateString(),
            'akhir' => $awal->endOfMonth()->toDateString(),
            'golongan' => $golongan,
            'total' => ['kunjungan' => $tamu->count(), 'orang' => (int) $tamu->sum('jumlah_orang')],
            'tamu' => $tamu->map(fn (Tamu $baris): array => [
                'tanggal' => $baris->tanggal->format('d/m/Y'),
                'jam' => $baris->waktu->format('H.i'),
                'nama' => $baris->nama,
                'asal' => $baris->asalTampil(),
                'keperluan' => $baris->keperluan,
                'golongan' => $baris->golongan->label(),
                'jumlah_orang' => $baris->jumlah_orang,
            ])->values()->all(),
        ];
    }
}
