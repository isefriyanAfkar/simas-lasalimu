<?php

namespace App\Domains\Academic\Enums;

/**
 * Academic actions recorded explicitly in the activity log (`event` column).
 * Plain create/update/delete is recorded by the LogsActivity trait.
 */
enum AksiAkademik: string
{
    case TahunAjaranDiaktifkan = 'tahun_ajaran_diaktifkan';
    case SemesterDiaktifkan = 'semester_diaktifkan';
    case MataPelajaranDinonaktifkan = 'mata_pelajaran_dinonaktifkan';
    case MataPelajaranDiaktifkan = 'mata_pelajaran_diaktifkan';
    case SiswaDitempatkan = 'siswa_ditempatkan';
    case SiswaDipindahRombel = 'siswa_dipindah_rombel';
    case PenempatanRombelDihapus = 'penempatan_rombel_dihapus';
    case ImportSiswaIkutDihapus = 'import_siswa_ikut_dihapus';
    case PenugasanMengajarDiakhiri = 'penugasan_mengajar_diakhiri';
    case PenugasanMengajarDisalin = 'penugasan_mengajar_disalin';
    case SiswaMasukKelompokPilihan = 'siswa_masuk_kelompok_pilihan';
    case SiswaKeluarKelompokPilihan = 'siswa_keluar_kelompok_pilihan';
    case WaliKelasDitetapkan = 'wali_kelas_ditetapkan';
    case WaliKelasDiganti = 'wali_kelas_diganti';
    case WaliKelasDiakhiri = 'wali_kelas_diakhiri';
    case PolaJamSlotDiubah = 'pola_jam_slot_diubah';
    case PolaJamDisalin = 'pola_jam_disalin';
    case JamPelajaranDijadwalkan = 'jam_pelajaran_dijadwalkan';
    case JamPelajaranDiubah = 'jam_pelajaran_diubah';
    case JamPelajaranDibatalkan = 'jam_pelajaran_dibatalkan';
    case PeriodeKhususHariDiubah = 'periode_khusus_hari_diubah';
    case RosterDrafDibuat = 'roster_draf_dibuat';
    case RosterJamDiisi = 'roster_jam_diisi';
    case RosterJamDikosongkan = 'roster_jam_dikosongkan';
    case RosterDiterbitkan = 'roster_diterbitkan';
    case RosterDibatalkan = 'roster_dibatalkan';
    case RosterDrafDihapus = 'roster_draf_dihapus';

    public function label(): string
    {
        return match ($this) {
            self::TahunAjaranDiaktifkan => 'Tahun ajaran diaktifkan',
            self::SemesterDiaktifkan => 'Semester diaktifkan',
            self::MataPelajaranDinonaktifkan => 'Mata pelajaran dinonaktifkan',
            self::MataPelajaranDiaktifkan => 'Mata pelajaran diaktifkan',
            self::SiswaDitempatkan => 'Siswa ditempatkan di rombel',
            self::SiswaDipindahRombel => 'Siswa dipindah rombel',
            self::PenempatanRombelDihapus => 'Penempatan rombel dihapus',
            self::ImportSiswaIkutDihapus => 'Import siswa yang batal atau gagal ikut dihapus bersama tahun ajaran',
            self::PenugasanMengajarDiakhiri => 'Penugasan mengajar diakhiri',
            self::PenugasanMengajarDisalin => 'Penugasan mengajar disalin dari semester sebelumnya',
            self::SiswaMasukKelompokPilihan => 'Siswa masuk kelompok mapel pilihan',
            self::SiswaKeluarKelompokPilihan => 'Siswa dikeluarkan dari kelompok mapel pilihan',
            self::WaliKelasDitetapkan => 'Wali kelas ditetapkan',
            self::WaliKelasDiganti => 'Wali kelas diganti',
            self::WaliKelasDiakhiri => 'Wali kelas diakhiri',
            self::PolaJamSlotDiubah => 'Susunan jam diubah',
            self::PolaJamDisalin => 'Pola jam disalin',
            self::JamPelajaranDijadwalkan => 'Jadwal jam pelajaran dijadwalkan',
            self::JamPelajaranDiubah => 'Jadwal jam pelajaran diubah',
            self::JamPelajaranDibatalkan => 'Jadwal jam pelajaran dibatalkan',
            self::PeriodeKhususHariDiubah => 'Pola hari periode khusus diubah',
            self::RosterDrafDibuat => 'Draf roster dibuat',
            self::RosterJamDiisi => 'Jam roster diisi',
            self::RosterJamDikosongkan => 'Jam roster dikosongkan',
            self::RosterDiterbitkan => 'Roster diterbitkan',
            self::RosterDibatalkan => 'Roster dibatalkan',
            self::RosterDrafDihapus => 'Draf roster dihapus',
        };
    }
}
