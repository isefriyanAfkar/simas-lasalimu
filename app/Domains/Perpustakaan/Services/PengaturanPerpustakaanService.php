<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Domains\Perpustakaan\Enums\AksiPerpustakaan;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as PenguijiValidasi;

/**
 * Satu-satunya penulis App\Domains\Foundation\Settings\PengaturanPerpustakaan.
 *
 * Aturan:
 * - P-30: hanya pengguna dengan Update:PengaturanPerpustakaan (operator, dan
 *   super_admin lewat Gate::before) yang boleh menyimpan. Petugas adalah PTK
 *   berstatus aktif (guru atau tendik), tanpa duplikat, boleh kosong. Petugas
 *   lama yang sudah tidak aktif boleh tetap tercantum sampai dilepas, supaya
 *   simpan pengaturan lain tidak terhalang;
 * - P-31: batas pinjam perorangan siswa bilangan bulat 1 sampai 30 hari;
 * - P-32: denda_terlambat_per_hari, denda_hilang, dan denda_rusak bilangan
 *   bulat 0 sampai 10.000.000 rupiah (0 berarti jenis itu tidak ditagih);
 *   denda_mulai_berlaku kosong atau tanggal Y-m-d yang tidak sebelum hari ini
 *   (dari WaktuSekolah), kecuali sama dengan yang sudah tersimpan. Kunci
 *   denda yang tidak dikirim tidak mengubah nilai tersimpan; denda_mulai_berlaku
 *   dikosongkan dengan mengirim null. Perubahan tidak menyentuh tagihan yang
 *   sudah dibuat (nominalnya sudah disalin). Selama denda_terlambat_per_hari
 *   lebih dari 0 (nilai yang dikirim, atau yang tersimpan bila tidak dikirim),
 *   denda_hilang wajib lebih dari 0, karena denda hilang menjadi batas atas
 *   denda terlambat; rumus batas atas tidak berubah;
 * - perubahan dicatat (log "perpustakaan", event
 *   pengaturan_perpustakaan_diubah) dengan nilai lama dan baru, dalam
 *   transaksi yang sama; simpan tanpa perubahan tidak mencatat apa pun.
 */
class PengaturanPerpustakaanService
{
    public const int BATAS_HARI_MINIMUM = 1;

    public const int BATAS_HARI_MAKSIMUM = 30;

    public const int NOMINAL_MINIMUM = 0;

    public const int NOMINAL_MAKSIMUM = 10_000_000;

    public const string PESAN_HILANG_WAJIB_POSITIF = 'Denda hilang harus lebih dari 0 selama denda terlambat berlaku, karena denda hilang menjadi batas atas denda terlambat.';

    /**
     * PTK aktif (guru atau tendik) yang boleh dipilih sebagai petugas,
     * urut nama.
     *
     * @return array<int, string> id PTK => nama lengkap bergelar
     */
    public function pilihanPetugas(): array
    {
        return Ptk::query()
            ->with('user')
            ->where('status', StatusPtk::Aktif->value)
            ->get()
            ->sortBy(fn (Ptk $ptk): string => $ptk->user->name)
            ->mapWithKeys(fn (Ptk $ptk): array => [(int) $ptk->getKey() => $ptk->nama_lengkap])
            ->all();
    }

    /**
     * Nama lengkap petugas yang tersimpan di pengaturan, untuk ditampilkan.
     *
     * @return list<string>
     */
    public function namaPetugasTersimpan(): array
    {
        return Ptk::query()
            ->with('user')
            ->whereKey(app(PengaturanPerpustakaan::class)->petugas_ptk_ids)
            ->get()
            ->sortBy(fn (Ptk $ptk): string => $ptk->user->name)
            ->map(fn (Ptk $ptk): string => $ptk->nama_lengkap)
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function simpan(User $pelaku, array $data): PengaturanPerpustakaan
    {
        if (! $pelaku->can('Update:PengaturanPerpustakaan')) {
            throw new AuthorizationException('Anda tidak boleh mengubah pengaturan perpustakaan.');
        }

        $pengaturanSaatIni = app(PengaturanPerpustakaan::class);
        $idLama = $pengaturanSaatIni->petugas_ptk_ids;

        $aturanNominal = ['sometimes', 'required', 'integer', 'min:'.self::NOMINAL_MINIMUM, 'max:'.self::NOMINAL_MAKSIMUM];

        /** @var array{petugas_ptk_ids?: ?list<int>, batas_pinjam_siswa_hari: int, denda_terlambat_per_hari?: int, denda_hilang?: int, denda_rusak?: int, denda_mulai_berlaku?: ?string} $valid */
        $valid = Validator::make($data, [
            'petugas_ptk_ids' => ['nullable', 'array', 'list'],
            'petugas_ptk_ids.*' => ['integer', 'distinct', $this->petugasHarusAktif($idLama)],
            'batas_pinjam_siswa_hari' => ['required', 'integer', 'min:'.self::BATAS_HARI_MINIMUM, 'max:'.self::BATAS_HARI_MAKSIMUM],
            'denda_terlambat_per_hari' => $aturanNominal,
            'denda_hilang' => $aturanNominal,
            'denda_rusak' => $aturanNominal,
            'denda_mulai_berlaku' => ['sometimes', 'nullable', 'date_format:Y-m-d', $this->tidakBolehLampau($pengaturanSaatIni->denda_mulai_berlaku)],
        ], [
            'petugas_ptk_ids.array' => 'Petugas Perpustakaan harus berupa daftar PTK.',
            'petugas_ptk_ids.list' => 'Petugas Perpustakaan harus berupa daftar PTK.',
            'petugas_ptk_ids.*.integer' => 'Petugas Perpustakaan harus PTK yang berstatus aktif.',
            'petugas_ptk_ids.*.distinct' => 'Petugas Perpustakaan tidak boleh dipilih dua kali.',
            'batas_pinjam_siswa_hari.required' => 'Batas pinjam siswa wajib diisi.',
            'batas_pinjam_siswa_hari.integer' => 'Batas pinjam siswa harus bilangan bulat.',
            'batas_pinjam_siswa_hari.min' => 'Batas pinjam siswa paling sedikit '.self::BATAS_HARI_MINIMUM.' hari.',
            'batas_pinjam_siswa_hari.max' => 'Batas pinjam siswa paling banyak '.self::BATAS_HARI_MAKSIMUM.' hari.',
            'denda_mulai_berlaku.date_format' => 'Denda berlaku mulai harus berupa tanggal (tahun-bulan-hari).',
            ...$this->pesanNominal('denda_terlambat_per_hari', 'Denda terlambat per hari'),
            ...$this->pesanNominal('denda_hilang', 'Denda buku hilang'),
            ...$this->pesanNominal('denda_rusak', 'Denda buku rusak'),
        ])->after(function (PenguijiValidasi $validator) use ($pengaturanSaatIni): void {
            if ($validator->errors()->hasAny(['denda_terlambat_per_hari', 'denda_hilang'])) {
                return;
            }

            $data = $validator->getData();
            $tarif = (int) ($data['denda_terlambat_per_hari'] ?? $pengaturanSaatIni->denda_terlambat_per_hari);
            $hilang = (int) ($data['denda_hilang'] ?? $pengaturanSaatIni->denda_hilang);

            if ($tarif > 0 && $hilang <= 0) {
                $validator->errors()->add('denda_hilang', self::PESAN_HILANG_WAJIB_POSITIF);
            }
        })->validate();

        return DB::transaction(function () use ($pelaku, $valid): PengaturanPerpustakaan {
            $pengaturan = app(PengaturanPerpustakaan::class);
            $sebelum = $this->snapshot($pengaturan);

            $id = array_map(intval(...), $valid['petugas_ptk_ids'] ?? []);
            sort($id);

            $pengaturan->petugas_ptk_ids = $id;
            $pengaturan->batas_pinjam_siswa_hari = (int) $valid['batas_pinjam_siswa_hari'];

            foreach (['denda_terlambat_per_hari', 'denda_hilang', 'denda_rusak'] as $kunci) {
                if (array_key_exists($kunci, $valid)) {
                    $pengaturan->{$kunci} = (int) $valid[$kunci];
                }
            }

            if (array_key_exists('denda_mulai_berlaku', $valid)) {
                $pengaturan->denda_mulai_berlaku = filled($valid['denda_mulai_berlaku']) ? (string) $valid['denda_mulai_berlaku'] : null;
            }

            $pengaturan->save();

            $sesudah = $this->snapshot($pengaturan);
            $berubah = array_filter($sesudah, fn (mixed $nilai, string $kunci): bool => $nilai !== $sebelum[$kunci], ARRAY_FILTER_USE_BOTH);

            if ($berubah !== []) {
                activity('perpustakaan')
                    ->causedBy($pelaku)
                    ->event(AksiPerpustakaan::PengaturanDiubah->value)
                    ->withChanges(['attributes' => $berubah, 'old' => array_intersect_key($sebelum, $berubah)])
                    ->log(AksiPerpustakaan::PengaturanDiubah->label());
            }

            return $pengaturan;
        });
    }

    /**
     * @param  list<int>  $idLama
     */
    private function petugasHarusAktif(array $idLama): Closure
    {
        return function (string $atribut, mixed $nilai, Closure $gagal) use ($idLama): void {
            if (! is_int($nilai) || in_array($nilai, $idLama, true)) {
                return;
            }

            $aktif = Ptk::query()->whereKey($nilai)->where('status', StatusPtk::Aktif->value)->exists();

            if (! $aktif) {
                $gagal('Petugas Perpustakaan harus PTK yang berstatus aktif.');
            }
        };
    }

    /**
     * @return array<string, string>
     */
    private function pesanNominal(string $kunci, string $nama): array
    {
        $rentang = "{$nama} harus bilangan bulat ".self::NOMINAL_MINIMUM.' sampai 10.000.000 rupiah.';

        return [
            "{$kunci}.required" => $rentang,
            "{$kunci}.integer" => $rentang,
            "{$kunci}.min" => $rentang,
            "{$kunci}.max" => $rentang,
        ];
    }

    /**
     * Tanggal baru tidak boleh sebelum hari ini; tanggal yang sama dengan
     * yang tersimpan (sudah lewat) dipertahankan apa adanya supaya simpan
     * pengaturan lain tidak terhalang. Tanggal dibaca lewat WaktuSekolah.
     */
    private function tidakBolehLampau(?string $tersimpan): Closure
    {
        return function (string $atribut, mixed $nilai, Closure $gagal) use ($tersimpan): void {
            if (! is_string($nilai) || $nilai === '' || $nilai === $tersimpan) {
                return;
            }

            $hariIni = app(WaktuSekolah::class)->hariIni();

            if ($nilai < $hariIni) {
                $gagal("Denda berlaku mulai tidak boleh sebelum hari ini ({$hariIni}).");
            }
        };
    }

    /**
     * @return array{petugas_ptk_ids: list<int>, batas_pinjam_siswa_hari: int, denda_terlambat_per_hari: int, denda_hilang: int, denda_rusak: int, denda_mulai_berlaku: ?string}
     */
    private function snapshot(PengaturanPerpustakaan $pengaturan): array
    {
        return [
            'petugas_ptk_ids' => $pengaturan->petugas_ptk_ids,
            'batas_pinjam_siswa_hari' => $pengaturan->batas_pinjam_siswa_hari,
            'denda_terlambat_per_hari' => $pengaturan->denda_terlambat_per_hari,
            'denda_hilang' => $pengaturan->denda_hilang,
            'denda_rusak' => $pengaturan->denda_rusak,
            'denda_mulai_berlaku' => $pengaturan->denda_mulai_berlaku,
        ];
    }
}
