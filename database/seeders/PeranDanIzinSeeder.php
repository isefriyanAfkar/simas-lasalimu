<?php

namespace Database\Seeders;

use App\Domains\Foundation\Enums\Peran;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Creates every role (the panel roles super_admin and operator, and the staff
 * roles guru and tendik, the student role siswa and the parent role wali,
 * which hold no permission and never open the admin panel) and the
 * permissions. Safe to run repeatedly.
 * The operator role receives ViewAny, View and Update:User (Kelola Pengguna,
 * fenced by UserService::canManageAccount: never an account holding
 * super_admin or operator) and ViewNik:User, but no Create:User; every TahunAjaran and Rombel permission except Delete, and
 * every MataPelajaran, PenugasanMengajar, KelompokMapelPilihan, PolaJam, PeriodeKhusus, Ptk, Siswa and WaliMurid permission,
 * and every attendance calendar permission (WaktuPresensi, HariLibur,
 * PengecualianWaktuPresensi), and every permission of Petugas Presensi.
 * Petugas Presensi holds PETUGAS_PRESENSI_PERMISSIONS only, Perangkat
 * Presensi PERANGKAT_PRESENSI_PERMISSIONS only (synced on every run).
 */
class PeranDanIzinSeeder extends Seeder
{
    /**
     * Permission keys in Shield's format (pascal case, ":" separator).
     *
     * @var list<string>
     */
    public const array USER_PERMISSIONS = [
        'ViewAny:User',
        'View:User',
        'Create:User',
        'Update:User',
        'ViewNik:User',
    ];

    /**
     * @var list<string>
     */
    public const array TAHUN_AJARAN_PERMISSIONS = [
        'ViewAny:TahunAjaran',
        'View:TahunAjaran',
        'Create:TahunAjaran',
        'Update:TahunAjaran',
        'Delete:TahunAjaran',
    ];

    /**
     * No Delete: subjects are never deleted, only deactivated (Update).
     *
     * @var list<string>
     */
    public const array MATA_PELAJARAN_PERMISSIONS = [
        'ViewAny:MataPelajaran',
        'View:MataPelajaran',
        'Create:MataPelajaran',
        'Update:MataPelajaran',
    ];

    /**
     * @var list<string>
     */
    public const array ROMBEL_PERMISSIONS = [
        'ViewAny:Rombel',
        'View:Rombel',
        'Create:Rombel',
        'Update:Rombel',
        'Delete:Rombel',
    ];

    /**
     * Teaching assignments (Penugasan Mengajar); the operator gets every one.
     *
     * @var list<string>
     */
    public const array PENUGASAN_MENGAJAR_PERMISSIONS = [
        'ViewAny:PenugasanMengajar',
        'View:PenugasanMengajar',
        'Create:PenugasanMengajar',
        'Update:PenugasanMengajar',
        'Delete:PenugasanMengajar',
    ];

    /**
     * Groups of a subject of kind pilihan and their members; the operator
     * gets every one.
     *
     * @var list<string>
     */
    public const array KELOMPOK_MAPEL_PILIHAN_PERMISSIONS = [
        'ViewAny:KelompokMapelPilihan',
        'View:KelompokMapelPilihan',
        'Create:KelompokMapelPilihan',
        'Update:KelompokMapelPilihan',
        'Delete:KelompokMapelPilihan',
    ];

    /**
     * Lesson time patterns (Pola Jam); Create also covers Salin pola. The
     * operator gets every one.
     *
     * @var list<string>
     */
    public const array POLA_JAM_PERMISSIONS = [
        'ViewAny:PolaJam',
        'View:PolaJam',
        'Create:PolaJam',
        'Update:PolaJam',
        'Delete:PolaJam',
    ];

    /**
     * Special periods of the lesson schedule (Periode Khusus); the operator
     * gets every one.
     *
     * @var list<string>
     */
    public const array PERIODE_KHUSUS_PERMISSIONS = [
        'ViewAny:PeriodeKhusus',
        'View:PeriodeKhusus',
        'Create:PeriodeKhusus',
        'Update:PeriodeKhusus',
        'Delete:PeriodeKhusus',
    ];

    /**
     * Given to no role: the Status Kepegawaian screen is for the super_admin
     * only (Gate::before). No Delete: a status is only deactivated (Update).
     *
     * @var list<string>
     */
    public const array STATUS_KEPEGAWAIAN_PERMISSIONS = [
        'ViewAny:StatusKepegawaian',
        'View:StatusKepegawaian',
        'Create:StatusKepegawaian',
        'Update:StatusKepegawaian',
    ];

    /**
     * Staff (Guru dan Staf). No Delete: staff are never deleted, they leave
     * with a status. Update also covers changing the status.
     *
     * @var list<string>
     */
    public const array PTK_PERMISSIONS = [
        'ViewAny:Ptk',
        'View:Ptk',
        'Create:Ptk',
        'Update:Ptk',
    ];

    /**
     * Students (Siswa). No Delete: students are never deleted, they leave
     * with a status. Update also covers changing the status. Import covers
     * the Excel import.
     *
     * @var list<string>
     */
    public const array SISWA_PERMISSIONS = [
        'ViewAny:Siswa',
        'View:Siswa',
        'Create:Siswa',
        'Update:Siswa',
        'Import:Siswa',
    ];

    /**
     * Parents (Wali Murid). No Create: a parent is added from a student
     * (Update:Siswa). Delete covers parents without children only.
     *
     * @var list<string>
     */
    public const array WALI_MURID_PERMISSIONS = [
        'ViewAny:WaliMurid',
        'View:WaliMurid',
        'Update:WaliMurid',
        'Delete:WaliMurid',
    ];

    /**
     * The weekly attendance times; Update also covers the attendance
     * settings (start date, RFID format).
     *
     * @var list<string>
     */
    public const array WAKTU_PRESENSI_PERMISSIONS = [
        'ViewAny:WaktuPresensi',
        'Update:WaktuPresensi',
    ];

    /**
     * @var list<string>
     */
    public const array HARI_LIBUR_PERMISSIONS = [
        'ViewAny:HariLibur',
        'View:HariLibur',
        'Create:HariLibur',
        'Update:HariLibur',
        'Delete:HariLibur',
    ];

    /**
     * @var list<string>
     */
    public const array PENGECUALIAN_WAKTU_PRESENSI_PERMISSIONS = [
        'ViewAny:PengecualianWaktuPresensi',
        'View:PengecualianWaktuPresensi',
        'Create:PengecualianWaktuPresensi',
        'Update:PengecualianWaktuPresensi',
        'Delete:PengecualianWaktuPresensi',
    ];

    /**
     * What a Petugas Presensi does: the kiosk (Pindai), daily attendance
     * (manual entry is Create, a correction Update) and cards. The operator
     * holds them too.
     *
     * @var list<string>
     */
    public const array PETUGAS_PRESENSI_PERMISSIONS = [
        'Pindai:PresensiHarian',
        'ViewAny:PresensiHarian',
        'View:PresensiHarian',
        'Create:PresensiHarian',
        'Update:PresensiHarian',
        'ViewAny:KartuPresensi',
        'View:KartuPresensi',
        'Create:KartuPresensi',
        'Update:KartuPresensi',
    ];

    /**
     * A Perangkat Presensi (the gate laptop) only receives scans.
     *
     * @var list<string>
     */
    public const array PERANGKAT_PRESENSI_PERMISSIONS = [
        'Pindai:PresensiHarian',
    ];

    /**
     * Permissions the operator role holds. Deleting a school year or a rombel
     * is left to the super_admin. ViewNik:User (reveal a NIK in full, logged)
     * is used on the Guru dan Staf screen, where operators manage biodata.
     *
     * @var list<string>
     */
    public const array OPERATOR_PERMISSIONS = [
        'ViewAny:User',
        'View:User',
        'Update:User',
        'ViewNik:User',
        ...self::PTK_PERMISSIONS,
        ...self::SISWA_PERMISSIONS,
        ...self::WALI_MURID_PERMISSIONS,
        'ViewAny:TahunAjaran',
        'View:TahunAjaran',
        'Create:TahunAjaran',
        'Update:TahunAjaran',
        ...self::MATA_PELAJARAN_PERMISSIONS,
        'ViewAny:Rombel',
        'View:Rombel',
        'Create:Rombel',
        'Update:Rombel',
        ...self::PENUGASAN_MENGAJAR_PERMISSIONS,
        ...self::KELOMPOK_MAPEL_PILIHAN_PERMISSIONS,
        ...self::POLA_JAM_PERMISSIONS,
        ...self::PERIODE_KHUSUS_PERMISSIONS,
        ...self::WAKTU_PRESENSI_PERMISSIONS,
        ...self::HARI_LIBUR_PERMISSIONS,
        ...self::PENGECUALIAN_WAKTU_PRESENSI_PERMISSIONS,
        ...self::PETUGAS_PRESENSI_PERMISSIONS,
    ];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (Peran::cases() as $peran) {
            Role::findOrCreate($peran->value, 'web');
        }

        foreach ([...self::USER_PERMISSIONS, ...self::TAHUN_AJARAN_PERMISSIONS, ...self::MATA_PELAJARAN_PERMISSIONS, ...self::ROMBEL_PERMISSIONS, ...self::PENUGASAN_MENGAJAR_PERMISSIONS, ...self::KELOMPOK_MAPEL_PILIHAN_PERMISSIONS, ...self::POLA_JAM_PERMISSIONS, ...self::PERIODE_KHUSUS_PERMISSIONS, ...self::STATUS_KEPEGAWAIAN_PERMISSIONS, ...self::PTK_PERMISSIONS, ...self::SISWA_PERMISSIONS, ...self::WALI_MURID_PERMISSIONS, ...self::WAKTU_PRESENSI_PERMISSIONS, ...self::HARI_LIBUR_PERMISSIONS, ...self::PENGECUALIAN_WAKTU_PRESENSI_PERMISSIONS, ...self::PETUGAS_PRESENSI_PERMISSIONS] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        Role::findByName(Peran::Operator->value, 'web')->givePermissionTo(self::OPERATOR_PERMISSIONS);
        Role::findByName(Peran::PetugasPresensi->value, 'web')->syncPermissions(self::PETUGAS_PRESENSI_PERMISSIONS);
        Role::findByName(Peran::PerangkatPresensi->value, 'web')->syncPermissions(self::PERANGKAT_PRESENSI_PERMISSIONS);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
