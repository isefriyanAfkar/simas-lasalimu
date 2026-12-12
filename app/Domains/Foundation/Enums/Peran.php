<?php

namespace App\Domains\Foundation\Enums;

/**
 * Jenis peran:
 * - peran panel (super_admin, operator, petugas_presensi,
 *   perangkat_presensi, bk, pembina_kesiswaan) membuka panel admin dan
 *   diatur di Kelola Pengguna, paling banyak satu per akun. petugas_presensi
 *   diberikan ke akun guru sendiri (di samping peran guru-nya) dan hanya
 *   membuka layar presensi; perangkat_presensi adalah akun laptop gerbang
 *   dan hanya membuka kios; bk dan pembina_kesiswaan juga diberikan ke akun
 *   guru dan hanya membuka layar poin kesiswaan, dan hanya super_admin yang
 *   boleh memberikannya karena sebagian poin bersifat rahasia.
 *   Akun guru dan staf boleh memegang peran panel apa pun kecuali
 *   perangkat_presensi;
 * - peran staf (guru, tendik) mengikuti data guru dan staf (PTK), tidak
 *   pernah membuka panel admin, dan tidak pernah diubah Kelola Pengguna.
 *   Panel guru (/guru) tidak ditentukan peran ini, tetapi data PTK-nya:
 *   akun aktif dengan PTK berjenis guru yang berstatus aktif
 *   (User::canAccessPanel);
 * - peran siswa mengikuti data siswa, tidak pernah membuka panel admin, dan
 *   tidak pernah diubah Kelola Pengguna. Siswa kelak masuk lewat panelnya
 *   sendiri, dengan NIS sebagai nama pengguna;
 * - peran wali mengikuti data wali murid, tidak pernah membuka panel admin,
 *   dan tidak pernah diubah Kelola Pengguna. Akun wali tetap nonaktif
 *   sampai portal wali ada.
 */
enum Peran: string
{
    case SuperAdmin = 'super_admin';
    case Operator = 'operator';
    case PetugasPresensi = 'petugas_presensi';
    case PerangkatPresensi = 'perangkat_presensi';
    case Bk = 'bk';
    case PembinaKesiswaan = 'pembina_kesiswaan';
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
            self::Bk => 'BK',
            self::PembinaKesiswaan => 'Pembina Kesiswaan',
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
            self::SuperAdmin, self::Operator, self::PetugasPresensi, self::PerangkatPresensi, self::Bk, self::PembinaKesiswaan => true,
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
