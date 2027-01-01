<?php

namespace App\Domains\Academic\Services;

use RuntimeException;

/**
 * Thrown when an academic operation breaks a rule that is not tied to a form
 * field (activation, deletion, missing active period). The message is safe
 * to show to the user.
 */
class PelanggaranAturanAkademik extends RuntimeException
{
    public static function tahunAjaranAktifTidakBolehDihapus(): self
    {
        return new self('Tahun ajaran yang sedang aktif tidak boleh dihapus. Aktifkan tahun ajaran lain dulu.');
    }

    public static function tahunAjaranDipakaiRombel(string $nama, int $jumlahRombel): self
    {
        return new self("Tahun ajaran {$nama} sudah dipakai oleh {$jumlahRombel} rombel. Hapus rombelnya dulu.");
    }

    public static function tahunAjaranDipakaiImport(string $nama, int $jumlahImport): self
    {
        return new self("Tahun ajaran {$nama} sudah dipakai oleh {$jumlahImport} import siswa yang tersimpan atau belum selesai, jadi tidak bisa dihapus.");
    }

    public static function semesterBukanMilikTahunAjaranAktif(): self
    {
        return new self('Semester hanya bisa diaktifkan kalau tahun ajarannya sedang aktif.');
    }

    public static function penempatanTidakDitemukan(): self
    {
        return new self('Penempatan tidak ditemukan. Muat ulang halaman.');
    }

    public static function belumAdaTahunAjaranAktif(): self
    {
        return new self('Belum ada tahun ajaran aktif. Aktifkan tahun ajaran di menu Tahun Ajaran.');
    }

    public static function belumAdaSemesterAktif(): self
    {
        return new self('Belum ada semester aktif. Aktifkan tahun ajaran di menu Tahun Ajaran.');
    }

    public static function rombelDipakaiSiswa(string $namaRombel, int $jumlahSiswa): self
    {
        return new self("Rombel {$namaRombel} sudah dipakai oleh {$jumlahSiswa} siswa dan tidak bisa dihapus.");
    }

    public static function rombelPenuh(string $namaRombel, int $kapasitas): self
    {
        return new self("Rombel {$namaRombel} sudah penuh ({$kapasitas} siswa aktif). Naikkan kapasitasnya dulu.");
    }

    public static function siswaTidakAktif(string $namaSiswa): self
    {
        return new self("{$namaSiswa} tidak aktif dan tidak bisa ditempatkan.");
    }

    public static function siswaSudahDiRombel(string $namaSiswa, string $namaRombel): self
    {
        return new self("{$namaSiswa} sudah di {$namaRombel}.");
    }

    public static function siswaBelumPunyaRombel(string $namaSiswa, string $tahunAjaran): self
    {
        return new self("{$namaSiswa} belum punya rombel di tahun ajaran {$tahunAjaran}. Tempatkan dulu, baru bisa dipindah.");
    }

    public static function tahunAjaranSudahLewat(string $tahunAjaran): self
    {
        return new self("Tahun ajaran {$tahunAjaran} sudah lewat. Pilih rombel di tahun ajaran aktif atau sesudahnya.");
    }

    public static function rombelDipakaiPenugasan(string $namaRombel, int $jumlah): self
    {
        return new self("Rombel {$namaRombel} sudah dipakai oleh {$jumlah} penugasan mengajar dan tidak bisa dihapus.");
    }

    public static function semesterPenugasanSudahLewat(string $semester): self
    {
        return new self("Semester {$semester} sudah lewat. Penugasannya hanya bisa dilihat.");
    }

    public static function penugasanSudahDiakhiri(string $tanggal): self
    {
        return new self("Penugasan ini sudah diakhiri pada {$tanggal}.");
    }

    public static function jpPenugasanBerakhirTidakBerubah(string $tanggal): self
    {
        return new self("Penugasan ini sudah diakhiri pada {$tanggal}, jadi JP-nya tidak bisa diubah.");
    }

    public static function penugasanDipakai(string $apa, int $jumlah): self
    {
        return new self("Penugasan ini sudah dipakai oleh {$jumlah} {$apa} dan tidak bisa dihapus. Akhiri saja penugasannya.");
    }

    public static function salinPenugasanBerubah(): self
    {
        return new self('Data penugasan berubah sejak ringkasan dibuat, jadi tidak ada yang disalin. Periksa ringkasan yang baru, lalu salin lagi.');
    }

    public static function tidakAdaPenugasanUntukDisalin(string $semester): self
    {
        return new self("Tidak ada penugasan yang bisa disalin ke semester {$semester}.");
    }

    public static function tahunAjaranDipakaiKelompok(string $nama, int $jumlah): self
    {
        return new self("Tahun ajaran {$nama} sudah dipakai oleh {$jumlah} kelompok mapel pilihan. Hapus kelompoknya dulu.");
    }

    public static function semesterKelompokSudahLewat(string $semester): self
    {
        return new self("Semester {$semester} sudah lewat. Kelompoknya hanya bisa dilihat.");
    }

    public static function kelompokPunyaAnggota(string $nama, int $jumlah): self
    {
        return new self("Kelompok {$nama} sudah punya {$jumlah} anggota dan tidak bisa dihapus. Keluarkan anggotanya dulu.");
    }

    public static function kelompokPenuh(string $nama, int $kapasitas): self
    {
        return new self("Kelompok {$nama} sudah penuh ({$kapasitas} siswa aktif). Naikkan kapasitasnya dulu.");
    }

    public static function siswaTidakAktifUntukKelompok(string $namaSiswa): self
    {
        return new self("{$namaSiswa} tidak aktif dan tidak bisa ditambahkan ke kelompok.");
    }

    public static function siswaBelumPunyaRombelUntukKelompok(string $namaSiswa, string $tahunAjaran): self
    {
        return new self("{$namaSiswa} belum punya rombel di tahun ajaran {$tahunAjaran}.");
    }

    public static function siswaBedaTingkat(string $namaSiswa, string $namaRombel, string $tingkat): self
    {
        return new self("{$namaSiswa} ada di {$namaRombel}, bukan tingkat {$tingkat}.");
    }

    public static function siswaSudahDiKelompok(string $namaSiswa, string $namaKelompok, string $mapel): self
    {
        return new self("{$namaSiswa} sudah di kelompok {$namaKelompok} untuk {$mapel}.");
    }

    public static function siswaBaruSajaMasukKelompokLain(string $namaSiswa): self
    {
        return new self("{$namaSiswa} baru saja dimasukkan ke kelompok lain untuk mapel ini. Periksa daftar, lalu coba lagi.");
    }

    public static function keanggotaanAdalahRiwayat(string $namaSiswa): self
    {
        return new self("{$namaSiswa} sudah tidak aktif. Keanggotaannya menjadi riwayat dan tidak bisa dihapus.");
    }

    public static function rombelSudahPunyaWali(string $namaRombel, string $namaWali): self
    {
        return new self("{$namaRombel} sudah punya wali kelas, {$namaWali}. Pakai Ganti wali kelas.");
    }

    public static function rombelBelumPunyaWali(string $namaRombel): self
    {
        return new self("{$namaRombel} belum punya wali kelas. Pakai Tetapkan wali kelas.");
    }

    public static function perwalianSudahBerakhir(string $tanggal): self
    {
        return new self("Perwalian ini sudah berakhir pada {$tanggal}.");
    }

    public static function tahunAjaranWaliKelasSudahLewat(string $tahunAjaran): self
    {
        return new self("Tahun ajaran {$tahunAjaran} sudah lewat. Wali kelasnya hanya bisa dilihat.");
    }

    public static function rombelDipakaiPresensi(string $namaRombel, int $jumlah): self
    {
        return new self("Rombel {$namaRombel} sudah dipakai oleh {$jumlah} catatan presensi dan tidak bisa dihapus.");
    }

    public static function rombelDipakaiWaliKelas(string $namaRombel, int $jumlah): self
    {
        return new self("Rombel {$namaRombel} sudah dipakai oleh {$jumlah} riwayat wali kelas dan tidak bisa dihapus.");
    }

    /**
     * @param  list<string>  $kelompok
     */
    public static function siswaMasihAnggotaKelompok(string $namaSiswa, string $tingkat, array $kelompok): self
    {
        return new self("{$namaSiswa} masih anggota kelompok mapel pilihan tingkat {$tingkat}: ".implode(', ', $kelompok).'. Keluarkan dulu dari kelompoknya.');
    }

    public static function penempatanAdalahRiwayat(string $namaSiswa): self
    {
        return new self("{$namaSiswa} sudah tidak aktif. Penempatannya menjadi riwayat dan tidak bisa dihapus.");
    }

    public static function polaJamDipakai(string $namaPola, int $jumlahMingguan, int $jumlahPeriode): self
    {
        $pemakai = array_filter([
            $jumlahMingguan > 0 ? "{$jumlahMingguan} jadwal mingguan" : null,
            $jumlahPeriode > 0 ? "{$jumlahPeriode} periode khusus" : null,
        ]);

        return new self("Pola jam {$namaPola} dipakai oleh ".implode(' dan ', $pemakai).', jadi tidak bisa dihapus.');
    }

    public static function periodeKhususSudahBerlaku(): self
    {
        return new self('Periode khusus ini sudah mulai berlaku dan tidak bisa dihapus. Ubah tanggal selesainya kalau ingin mengakhirinya lebih cepat.');
    }

    public static function hariIniSudahBerjalan(): self
    {
        return new self(JamPelajaran::PESAN_HARI_INI);
    }

    public static function jadwalJamPelajaranSudahBerlaku(): self
    {
        return new self('Jadwal ini sudah mulai berlaku dan tidak bisa dibatalkan.');
    }

    public static function jadwalJamPelajaranSudahDibatalkan(): self
    {
        return new self('Jadwal ini sudah dibatalkan.');
    }

    public static function rosterSudahPunyaDraf(string $semester): self
    {
        return new self("Semester {$semester} sudah punya draf roster. Lanjutkan draf itu atau hapus dulu.");
    }

    public static function semesterRosterSudahLewat(string $semester): self
    {
        return new self("Semester {$semester} sudah lewat. Roster hanya bisa dibuat untuk semester aktif atau sesudahnya.");
    }

    public static function belumAdaRosterUntukDisalin(string $semester): self
    {
        return new self("Semester {$semester} belum punya roster terbit untuk disalin.");
    }

    public static function rosterTerbitTidakBerubah(): self
    {
        return new self('Roster yang sudah terbit tidak bisa diubah. Buat draf baru untuk revisi.');
    }

    public static function drafRosterTidakPerluDibatalkan(): self
    {
        return new self('Draf belum terbit, jadi tidak perlu dibatalkan. Hapus drafnya kalau tidak dipakai.');
    }

    public static function rosterSudahBerlaku(string $tanggal): self
    {
        return new self("Roster ini sudah mulai berlaku pada {$tanggal}, jadi tidak bisa dibatalkan. Terbitkan revisi untuk mengubahnya.");
    }

    public static function rosterBerubahSaatDiproses(): self
    {
        return new self('Isi roster baru saja berubah oleh pengguna lain. Periksa lagi, lalu ulangi.');
    }

    public static function isiJamSudahBerubah(): self
    {
        return new self('Isi jam ini sudah dihapus atau diubah pengguna lain. Muat ulang kisi.');
    }

    public static function kelompokDipakaiRoster(string $nama, int $jumlah): self
    {
        return new self("Kelompok {$nama} sudah dipakai oleh {$jumlah} jam di roster dan tidak bisa dihapus.");
    }

    public static function kelompokDipakaiJurnal(string $nama, int $jumlah): self
    {
        return new self("Kelompok {$nama} sudah dipakai oleh {$jumlah} jurnal mengajar dan tidak bisa dihapus.");
    }

    public static function rombelDipakaiJurnal(string $namaRombel, int $jumlah): self
    {
        return new self("Rombel {$namaRombel} sudah dipakai oleh {$jumlah} jurnal mengajar dan tidak bisa dihapus.");
    }

    public static function kelompokDipakaiPenggantian(string $nama, int $jumlah): self
    {
        return new self("Kelompok {$nama} sudah dipakai oleh {$jumlah} penunjukan guru pengganti dan tidak bisa dihapus.");
    }

    public static function rombelDipakaiPenggantian(string $namaRombel, int $jumlah): self
    {
        return new self("Rombel {$namaRombel} sudah dipakai oleh {$jumlah} penunjukan guru pengganti dan tidak bisa dihapus.");
    }

    public static function rombelDipakaiCatatanPoin(string $namaRombel, int $jumlah): self
    {
        return new self("Rombel {$namaRombel} sudah dipakai oleh {$jumlah} catatan poin dan tidak bisa dihapus.");
    }

    public static function rombelDipakaiSkorsing(string $namaRombel, int $jumlah): self
    {
        return new self("Rombel {$namaRombel} sudah dipakai oleh {$jumlah} skorsing dan tidak bisa dihapus.");
    }

    public static function rombelDipakaiPermohonan(string $namaRombel, int $jumlah): self
    {
        return new self("Rombel {$namaRombel} sudah dipakai oleh {$jumlah} permohonan izin dan tidak bisa dihapus.");
    }

    public static function tahunAjaranDipakaiPermohonan(string $nama, int $jumlah): self
    {
        return new self("Tahun ajaran {$nama} sudah dipakai oleh {$jumlah} permohonan izin dan tidak bisa dihapus.");
    }

    /**
     * Rombel yang dirujuk pinjaman atau kunjungan perpustakaan; hanya yang
     * jumlahnya lebih dari nol yang disebut.
     */
    public static function rombelDipakaiPerpustakaan(string $namaRombel, int $pinjaman, int $kelompok, int $kunjungan = 0): self
    {
        return new self("Rombel {$namaRombel} sudah dipakai oleh ".self::daftarPemakaianPerpustakaan($pinjaman, $kelompok, $kunjungan).' dan tidak bisa dihapus.');
    }

    /**
     * Tahun ajaran yang dirujuk pinjaman atau kunjungan perpustakaan; hanya
     * yang jumlahnya lebih dari nol yang disebut.
     */
    public static function tahunAjaranDipakaiPerpustakaan(string $nama, int $pinjaman, int $kelompok, int $kunjungan = 0): self
    {
        return new self("Tahun ajaran {$nama} sudah dipakai oleh ".self::daftarPemakaianPerpustakaan($pinjaman, $kelompok, $kunjungan).' dan tidak bisa dihapus.');
    }

    private static function daftarPemakaianPerpustakaan(int $pinjaman, int $kelompok, int $kunjungan): string
    {
        $bagian = array_values(array_filter([
            $pinjaman > 0 ? "{$pinjaman} pinjaman perpustakaan" : null,
            $kelompok > 0 ? "{$kelompok} kelompok pinjam massal" : null,
            $kunjungan > 0 ? "{$kunjungan} kunjungan perpustakaan" : null,
        ]));

        return implode(' dan ', $bagian);
    }

    /**
     * Hanya yang jumlahnya lebih dari nol yang disebut.
     */
    public static function tahunAjaranDipakaiPoin(string $nama, int $catatan, int $ringkasan, int $tindakLanjut, int $skorsing = 0): self
    {
        $bagian = array_values(array_filter([
            $catatan > 0 ? "{$catatan} catatan poin" : null,
            $ringkasan > 0 ? "{$ringkasan} ringkasan poin" : null,
            $tindakLanjut > 0 ? "{$tindakLanjut} tindak lanjut poin" : null,
            $skorsing > 0 ? "{$skorsing} skorsing" : null,
        ]));

        if (count($bagian) > 1) {
            $bagian[count($bagian) - 1] = 'dan '.$bagian[count($bagian) - 1];
        }

        $daftar = count($bagian) === 2 ? implode(' ', $bagian) : implode(', ', $bagian);

        return new self("Tahun ajaran {$nama} sudah dipakai oleh {$daftar} dan tidak bisa dihapus.");
    }

    public static function rombelDipakaiKehadiranKelas(string $namaRombel, int $jumlah): self
    {
        return new self("Rombel {$namaRombel} sudah dipakai oleh {$jumlah} catatan kehadiran di kelas dan tidak bisa dihapus.");
    }

    /**
     * Menyebut apa yang menghalangi: draf (dihapus), roster terbit
     * (dibatalkan selama belum berlaku), atau keduanya.
     */
    public static function tahunAjaranDipakaiRoster(string $nama, int $draf, int $terbit): self
    {
        $awal = "Tahun ajaran {$nama} sudah dipakai oleh ";
        $tempat = ' di halaman Roster Pelajaran';
        $belumBerlaku = '; roster yang sudah mulai berlaku tidak bisa dibatalkan.';

        return new self(match (true) {
            $terbit === 0 => "{$awal}{$draf} draf roster. Hapus drafnya dulu{$tempat}.",
            $draf === 0 => "{$awal}{$terbit} roster terbit. Batalkan dulu{$tempat}{$belumBerlaku}",
            default => "{$awal}{$draf} draf roster dan {$terbit} roster terbit. Hapus drafnya dan batalkan roster terbitnya dulu{$tempat}{$belumBerlaku}",
        });
    }

    public static function salinanRosterGanda(): self
    {
        return new self('Roster tidak bisa disalin karena dua penugasan yang sudah berakhir pada jam yang sama digantikan oleh satu penugasan yang sama. Buat draf kosong, lalu isi ulang jam itu.');
    }

    /**
     * @param  list<string>  $nama  nama lengkap guru, sudah urut
     */
    public static function guruBelumPunyaKode(array $nama): self
    {
        return new self('Guru berikut belum punya kode (nomor guru): '.JadwalPelajaran::gabung($nama).'. Isi kodenya di halaman Guru dan Staf.');
    }

    public static function kepalaSekolahBelumDiatur(): self
    {
        return new self('Kepala sekolah belum diatur. Pilih kepala sekolah di Pengaturan Sekolah.');
    }

    public static function tempatTandaTanganBelumDiatur(): self
    {
        return new self('Tempat tanda tangan belum diatur. Isi tempat tanda tangan di Pengaturan Sekolah.');
    }

    public static function waktuCetakHabis(): self
    {
        return new self('Waktu membuat PDF roster habis. Coba lagi beberapa saat lagi; kalau tetap gagal, hubungi admin.');
    }

    public static function memoriCetakTidakCukup(): self
    {
        return new self('Memori server tidak cukup untuk membuat PDF roster. Hubungi admin.');
    }

    /**
     * @param  string  $alasan  misalnya "F4 tegak: terlalu lebar untuk 27 rombel"
     */
    public static function kertasTerlaluSempit(string $alasan): self
    {
        return new self("{$alasan}. Pilih kertas lain.");
    }

    public static function kepalaSekolahTidakAktif(): self
    {
        return new self('Kepala sekolah yang tersimpan sudah tidak aktif. Pilih kepala sekolah baru di Pengaturan Sekolah.');
    }
}
