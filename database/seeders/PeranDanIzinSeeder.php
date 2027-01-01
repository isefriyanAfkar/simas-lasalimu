<?php

namespace Database\Seeders;

use App\Domains\Foundation\Enums\Peran;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Membuat semua peran (peran panel super_admin dan operator, serta peran
 * guru, tendik, siswa, dan wali yang tidak memegang izin dan tidak pernah
 * membuka panel admin) dan semua izin. Aman dijalankan berulang.
 * Operator mendapat ViewAny, View, dan Update:User (Kelola Pengguna, dibatasi
 * UserService::canManageAccount: tidak pernah akun pemegang super_admin atau
 * operator) dan ViewNik:User, tetapi tanpa Create:User; semua izin TahunAjaran
 * dan Rombel kecuali Delete; semua izin MataPelajaran, PenugasanMengajar,
 * KelompokMapelPilihan, PolaJam, PeriodeKhusus, VersiRoster, Ptk, Siswa, dan
 * WaliMurid; semua izin kalender presensi (WaktuPresensi, HariLibur,
 * PengecualianWaktuPresensi); dan semua izin Petugas Presensi. Petugas
 * Presensi hanya memegang PETUGAS_PRESENSI_PERMISSIONS, Perangkat Presensi
 * hanya PERANGKAT_PRESENSI_PERMISSIONS (disamakan setiap kali dijalankan).
 * Operator juga mendapat semua izin Aturan Poin (tanpa Delete) dan
 * Create:CatatanPrestasi. BK dan Pembina Kesiswaan tidak memakai peran
 * Spatie, jadi tidak ada peran maupun izin untuk mereka di sini.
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
        'AturUlangMassal:User',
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
     * Daftar kode surat, hanya untuk operator (dan super admin lewat
     * Gate::before). Petugas persuratan dan guru tidak mengelola kode.
     * Delete ada, tetapi KodeSuratService menolak menghapus kode yang sudah
     * dipakai surat (hanya dinonaktifkan).
     *
     * @var list<string>
     */
    public const array KODE_SURAT_PERMISSIONS = [
        'ViewAny:KodeSurat',
        'View:KodeSurat',
        'Create:KodeSurat',
        'Update:KodeSurat',
        'Delete:KodeSurat',
    ];

    /**
     * Pengaturan Perpustakaan (petugas dan batas hari pinjam): hanya
     * operator (dan super admin lewat Gate::before). Petugas Perpustakaan
     * tidak memakai peran atau izin Spatie.
     *
     * @var list<string>
     */
    public const array PENGATURAN_PERPUSTAKAAN_PERMISSIONS = [
        'Update:PengaturanPerpustakaan',
    ];

    /**
     * Rekap Perpustakaan di panel /admin: operator (dan super admin lewat
     * Gate::before). Petugas Perpustakaan dan kepala sekolah melihat rekap
     * di panel /guru dari data (PetugasPerpustakaan), bukan izin Spatie.
     *
     * @var list<string>
     */
    public const array REKAP_PERPUSTAKAAN_PERMISSIONS = [
        'View:RekapPerpustakaan',
    ];

    /**
     * Buku Tamu di panel /admin: melihat daftar dan rekap (ViewAny),
     * mengubah golongan, menandai sampah, dan mencetak poster (Update), serta
     * membuka atau menutup formulir. Hanya operator (dan super admin lewat
     * Gate::before). Kepala sekolah membaca di /guru dari data, bukan izin.
     *
     * @var list<string>
     */
    public const array BUKU_TAMU_PERMISSIONS = [
        'ViewAny:BukuTamu',
        'Update:BukuTamu',
        'Update:PengaturanBukuTamu',
    ];

    /**
     * Permohonan izin dan sakit siswa: melihat semua (ViewAny), serta
     * mengonfirmasi, menolak, dan membatalkan (Update). Hanya operator (dan
     * super admin lewat Gate::before). Wali kelas berhak dari data wali
     * kelas, bukan izin.
     *
     * @var list<string>
     */
    public const array PERMOHONAN_PRESENSI_PERMISSIONS = [
        'ViewAny:PermohonanPresensi',
        'Update:PermohonanPresensi',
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
     * Roster pelajaran (Roster Pelajaran): Create membuat draf, Update
     * mengisi, menerbitkan, dan membatalkan, Delete menghapus draf. Operator
     * mendapat semuanya.
     *
     * @var list<string>
     */
    public const array ROSTER_PERMISSIONS = [
        'ViewAny:VersiRoster',
        'View:VersiRoster',
        'Create:VersiRoster',
        'Update:VersiRoster',
        'Delete:VersiRoster',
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
     * Guru Pengganti: melihat, menunjuk (Create), dan membatalkan (Delete)
     * penunjukan guru pengganti harian. Penunjukan tidak pernah diubah.
     *
     * @var list<string>
     */
    public const array PENGGANTIAN_GURU_PERMISSIONS = [
        'ViewAny:PenggantianGuru',
        'Create:PenggantianGuru',
        'Delete:PenggantianGuru',
    ];

    /**
     * Jurnal Mengajar untuk piket: melihat jurnal hari yang sudah lewat dan
     * mengisi alasan jam tidak terisi. Membuka kunci (BukaKunci) hanya
     * untuk operator, lihat OPERATOR_PERMISSIONS.
     *
     * @var list<string>
     */
    public const array JURNAL_MENGAJAR_PIKET_PERMISSIONS = [
        'ViewAny:PertemuanKelas',
        'IsiAlasan:PertemuanKelas',
    ];

    /**
     * Pekerjaan Petugas Presensi (piket): kios (Pindai), presensi harian
     * (input manual adalah Create, koreksi Update), kartu, penunjukan guru
     * pengganti, dan alasan jam tidak terisi. Operator juga memegangnya.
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
        ...self::PENGGANTIAN_GURU_PERMISSIONS,
        ...self::JURNAL_MENGAJAR_PIKET_PERMISSIONS,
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
     * Aturan Poin (bobot tata tertib): tanpa Delete, karena aturan yang
     * tidak dipakai lagi dinonaktifkan (Update). Operator memegang semuanya.
     *
     * @var list<string>
     */
    public const array ATURAN_POIN_PERMISSIONS = [
        'ViewAny:AturanPoin',
        'View:AturanPoin',
        'Create:AturanPoin',
        'Update:AturanPoin',
    ];

    /**
     * Mencatat prestasi dan membatalkan catatan prestasi (tidak ada izin
     * batal tersendiri), serta mencatat saldo awal poin dari aplikasi lama.
     * Dipegang operator. Saldo awal punya izin sendiri karena memindahkan
     * poin pelanggaran, bukan prestasi.
     *
     * @var list<string>
     */
    public const array PRESTASI_PERMISSIONS = [
        'Create:CatatanPrestasi',
        'Create:SaldoAwalPoin',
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
        'AturUlangMassal:User',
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
        ...self::ROSTER_PERMISSIONS,
        ...self::WAKTU_PRESENSI_PERMISSIONS,
        ...self::HARI_LIBUR_PERMISSIONS,
        ...self::PENGECUALIAN_WAKTU_PRESENSI_PERMISSIONS,
        ...self::PETUGAS_PRESENSI_PERMISSIONS,
        'BukaKunci:PertemuanKelas',
        ...self::ATURAN_POIN_PERMISSIONS,
        ...self::PRESTASI_PERMISSIONS,
        ...self::KODE_SURAT_PERMISSIONS,
        ...self::PENGATURAN_PERPUSTAKAAN_PERMISSIONS,
        ...self::REKAP_PERPUSTAKAAN_PERMISSIONS,
        ...self::BUKU_TAMU_PERMISSIONS,
        ...self::PERMOHONAN_PRESENSI_PERMISSIONS,
    ];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (Peran::cases() as $peran) {
            Role::findOrCreate($peran->value, 'web');
        }

        foreach ([...self::USER_PERMISSIONS, ...self::TAHUN_AJARAN_PERMISSIONS, ...self::MATA_PELAJARAN_PERMISSIONS, ...self::ROMBEL_PERMISSIONS, ...self::PENUGASAN_MENGAJAR_PERMISSIONS, ...self::KELOMPOK_MAPEL_PILIHAN_PERMISSIONS, ...self::POLA_JAM_PERMISSIONS, ...self::PERIODE_KHUSUS_PERMISSIONS, ...self::ROSTER_PERMISSIONS, ...self::STATUS_KEPEGAWAIAN_PERMISSIONS, ...self::PTK_PERMISSIONS, ...self::SISWA_PERMISSIONS, ...self::WALI_MURID_PERMISSIONS, ...self::WAKTU_PRESENSI_PERMISSIONS, ...self::HARI_LIBUR_PERMISSIONS, ...self::PENGECUALIAN_WAKTU_PRESENSI_PERMISSIONS, ...self::PETUGAS_PRESENSI_PERMISSIONS, 'BukaKunci:PertemuanKelas', ...self::ATURAN_POIN_PERMISSIONS, ...self::PRESTASI_PERMISSIONS, ...self::KODE_SURAT_PERMISSIONS, ...self::PENGATURAN_PERPUSTAKAAN_PERMISSIONS, ...self::REKAP_PERPUSTAKAAN_PERMISSIONS, ...self::BUKU_TAMU_PERMISSIONS, ...self::PERMOHONAN_PRESENSI_PERMISSIONS] as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        Role::findByName(Peran::Operator->value, 'web')->givePermissionTo(self::OPERATOR_PERMISSIONS);
        Role::findByName(Peran::PetugasPresensi->value, 'web')->syncPermissions(self::PETUGAS_PRESENSI_PERMISSIONS);
        Role::findByName(Peran::PerangkatPresensi->value, 'web')->syncPermissions(self::PERANGKAT_PRESENSI_PERMISSIONS);

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
