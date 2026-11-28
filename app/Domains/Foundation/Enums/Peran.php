<?php

namespace App\Domains\Foundation\Enums;

/**
 * Kinds of role:
 * - panel roles (super_admin, operator, petugas_presensi,
 *   perangkat_presensi) open the admin panel and are managed in Kelola
 *   Pengguna, at most one per user. petugas_presensi is given to a
 *   teacher's own account (next to its guru role) and opens only the
 *   attendance screens; perangkat_presensi is the account of the gate
 *   laptop and opens only the kiosk. A staff account may hold any panel
 *   role but perangkat_presensi;
 * - staff roles (guru, tendik) follow the staff record (PTK), never open the
 *   admin panel, and are never touched by Kelola Pengguna;
 * - the student role (siswa) follows the student record, never opens the
 *   admin panel, and is never touched by Kelola Pengguna. Students will sign
 *   in later through a panel of their own, with the NIS as username;
 * - the parent role (wali) follows the parent record, never opens the admin
 *   panel, and is never touched by Kelola Pengguna. Parent accounts stay
 *   inactive until the parent portal exists.
 */
enum Peran: string
{
    case SuperAdmin = 'super_admin';
    case Operator = 'operator';
    case PetugasPresensi = 'petugas_presensi';
    case PerangkatPresensi = 'perangkat_presensi';
    case Guru = 'guru';
    case Tendik = 'tendik';
    case Siswa = 'siswa';
    case Wali = 'wali';

    public function label(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Super Admin',
            self::Operator => 'Operator',
            self::PetugasPresensi => 'Petugas Presensi',
            self::PerangkatPresensi => 'Perangkat Presensi',
            self::Guru => 'Guru',
            self::Tendik => 'Tendik',
            self::Siswa => 'Siswa',
            self::Wali => 'Wali',
        };
    }

    /**
     * Whether the role opens the admin panel.
     */
    public function aksesPanel(): bool
    {
        return match ($this) {
            self::SuperAdmin, self::Operator, self::PetugasPresensi, self::PerangkatPresensi => true,
            self::Guru, self::Tendik, self::Siswa, self::Wali => false,
        };
    }

    /**
     * @return list<self>
     */
    public static function peranPanel(): array
    {
        return array_values(array_filter(self::cases(), fn (self $peran): bool => $peran->aksesPanel()));
    }

    /**
     * @return list<string>
     */
    public static function nilaiPanel(): array
    {
        return array_map(fn (self $peran): string => $peran->value, self::peranPanel());
    }

    /**
     * The roles that follow a staff record (PTK). Listed explicitly, so a
     * future role without panel access (for example a parent role) is never
     * swapped by the staff screen.
     *
     * @return list<self>
     */
    public static function peranStaf(): array
    {
        return [self::Guru, self::Tendik];
    }

    /**
     * The panel roles of attendance, which an operator may grant too.
     *
     * @return list<self>
     */
    public static function peranPresensi(): array
    {
        return [self::PetugasPresensi, self::PerangkatPresensi];
    }

    /**
     * Panel roles only, for the role field of Kelola Pengguna.
     *
     * @return array<string, string>
     */
    public static function opsiPanel(): array
    {
        $options = [];

        foreach (self::peranPanel() as $peran) {
            $options[$peran->value] = $peran->label();
        }

        return $options;
    }
}
