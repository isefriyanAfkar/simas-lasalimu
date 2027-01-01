<?php

namespace App\Domains\Attendance\Policies;

use App\Domains\Attendance\Models\PermohonanPresensi;
use App\Domains\Attendance\Services\PermohonanPresensiService;
use App\Domains\Foundation\Models\User;

/**
 * Policy tulisan tangan untuk permohonan izin dan sakit. Daftar di panel
 * admin hanya untuk yang punya izin ViewAny:PermohonanPresensi (operator);
 * memeriksanya perlu Update:PermohonanPresensi. Tidak ada buat dan hapus:
 * wali kelas mencatat lewat panel guru, dan permohonan hanya dibatalkan.
 * Hak membuka bukti diturunkan dari data (wali kelas aktif) lewat
 * PermohonanPresensiService, bukan dari izin Shield saja. Super admin lolos
 * lewat Gate::before.
 */
class PermohonanPresensiPolicy
{
    public function viewAny(User $pengguna): bool
    {
        return $pengguna->status_aktif && $pengguna->can('ViewAny:PermohonanPresensi');
    }

    public function view(User $pengguna, PermohonanPresensi $permohonan): bool
    {
        return $this->viewAny($pengguna);
    }

    public function create(User $pengguna): bool
    {
        return false;
    }

    public function update(User $pengguna, PermohonanPresensi $permohonan): bool
    {
        return $pengguna->status_aktif && $pengguna->can('Update:PermohonanPresensi');
    }

    public function delete(User $pengguna, PermohonanPresensi $permohonan): bool
    {
        return false;
    }

    public function deleteAny(User $pengguna): bool
    {
        return false;
    }

    public function lihatBukti(User $pengguna, PermohonanPresensi $permohonan): bool
    {
        return app(PermohonanPresensiService::class)->bolehMelihatBukti($pengguna, $permohonan);
    }
}
