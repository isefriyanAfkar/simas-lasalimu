<?php

namespace App\Domains\Perpustakaan\Services;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanPerpustakaan;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Domains\Perpustakaan\Enums\AksiPerpustakaan;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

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
 * - perubahan dicatat (log "perpustakaan", event
 *   pengaturan_perpustakaan_diubah) dengan nilai lama dan baru, dalam
 *   transaksi yang sama; simpan tanpa perubahan tidak mencatat apa pun.
 */
class PengaturanPerpustakaanService
{
    public const int BATAS_HARI_MINIMUM = 1;

    public const int BATAS_HARI_MAKSIMUM = 30;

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

        /** @var array{petugas_ptk_ids?: ?list<int>, batas_pinjam_siswa_hari: int} $valid */
        $valid = Validator::make($data, [
            'petugas_ptk_ids' => ['nullable', 'array', 'list'],
            'petugas_ptk_ids.*' => ['integer', 'distinct', $this->petugasHarusAktif($idLama)],
            'batas_pinjam_siswa_hari' => ['required', 'integer', 'min:'.self::BATAS_HARI_MINIMUM, 'max:'.self::BATAS_HARI_MAKSIMUM],
        ], [
            'petugas_ptk_ids.array' => 'Petugas Perpustakaan harus berupa daftar PTK.',
            'petugas_ptk_ids.list' => 'Petugas Perpustakaan harus berupa daftar PTK.',
            'petugas_ptk_ids.*.integer' => 'Petugas Perpustakaan harus PTK yang berstatus aktif.',
            'petugas_ptk_ids.*.distinct' => 'Petugas Perpustakaan tidak boleh dipilih dua kali.',
            'batas_pinjam_siswa_hari.required' => 'Batas pinjam siswa wajib diisi.',
            'batas_pinjam_siswa_hari.integer' => 'Batas pinjam siswa harus bilangan bulat.',
            'batas_pinjam_siswa_hari.min' => 'Batas pinjam siswa paling sedikit '.self::BATAS_HARI_MINIMUM.' hari.',
            'batas_pinjam_siswa_hari.max' => 'Batas pinjam siswa paling banyak '.self::BATAS_HARI_MAKSIMUM.' hari.',
        ])->validate();

        return DB::transaction(function () use ($pelaku, $valid): PengaturanPerpustakaan {
            $pengaturan = app(PengaturanPerpustakaan::class);
            $sebelum = $this->snapshot($pengaturan);

            $id = array_map(intval(...), $valid['petugas_ptk_ids'] ?? []);
            sort($id);

            $pengaturan->petugas_ptk_ids = $id;
            $pengaturan->batas_pinjam_siswa_hari = (int) $valid['batas_pinjam_siswa_hari'];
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
     * @return array{petugas_ptk_ids: list<int>, batas_pinjam_siswa_hari: int}
     */
    private function snapshot(PengaturanPerpustakaan $pengaturan): array
    {
        return [
            'petugas_ptk_ids' => $pengaturan->petugas_ptk_ids,
            'batas_pinjam_siswa_hari' => $pengaturan->batas_pinjam_siswa_hari,
        ];
    }
}
