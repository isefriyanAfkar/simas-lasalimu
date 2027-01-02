<?php

/**
 * Menyiapkan data uji manual permohonan izin dan sakit
 * (docs/uji-manual-permohonan.md) di database dev: semester Genap 2026/2027
 * diaktifkan, penugasan dan roster X-1 untuk Senin dan Selasa, wali kelas, 12
 * siswa berkartu, akun Petugas Presensi, dan hari libur akhir semester.
 *
 * Hanya alat bantu di laptop pengembang; tidak dipakai aplikasi. Menolak
 * berjalan kecuali APP_ENV=local dan database yang benar-benar tersambung
 * persis simas_lasalimu_dev. Semua tulisan lewat Service, tidak menghapus
 * apa pun, dan aman dijalankan ulang.
 *
 * --coba menjalankan seluruh jalur tulis di dalam satu transaksi, lalu selalu
 * membatalkannya, juga saat galat. Semua yang ditulis Service (termasuk log
 * aktivitas, cache, dan antrean) memakai koneksi database yang sama, sehingga
 * ikut batal; yang tidak kembali hanya penomoran AUTO_INCREMENT.
 *
 * Pemakaian:
 *     php scripts/siapkan-data-uji-permohonan.php             (hanya rencana)
 *     php scripts/siapkan-data-uji-permohonan.php --coba      (menulis, lalu batal)
 *     php scripts/siapkan-data-uji-permohonan.php --jalankan  (menulis)
 */

use App\Domains\Academic\Models\MataPelajaran;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Services\PenempatanRombelService;
use App\Domains\Academic\Services\PenugasanGuru;
use App\Domains\Academic\Services\PenugasanMengajarService;
use App\Domains\Academic\Services\PeriodeAkademik;
use App\Domains\Academic\Services\RombelSiswa;
use App\Domains\Academic\Services\RosterService;
use App\Domains\Academic\Services\SemesterService;
use App\Domains\Academic\Services\WaliKelasService;
use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Services\HariLiburService;
use App\Domains\Attendance\Services\KartuPresensiService;
use App\Domains\Attendance\Services\PresensiGerbang;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Enums\JenisKelamin;
use App\Domains\Foundation\Enums\Peran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\UserService;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\People\Enums\JenisPtk;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use App\Domains\People\Services\SiswaService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

const DATABASE_DEV = 'simas_lasalimu_dev';
const TAHUN_AJARAN = '2026/2027';
const ROMBEL_UJI = 'X-1';
const TANGGAL_UJI = '2027-01-04';
const LIBUR_DARI = '2026-12-18';
const LIBUR_SAMPAI = '2027-01-01';
const NAMA_LIBUR = 'Libur semester (data uji)';
const TANGGAL_MASUK = '2026-07-13';
const USERNAME_PETUGAS = 'petugaspresensi';
const SANDI_CONTOH = 'password';
const NAMA_SISWA = [
    'A' => 'Alya Contoh', 'B' => 'Bagas Contoh', 'C' => 'Citra Contoh', 'D' => 'Dimas Contoh',
    'E' => 'Elok Contoh', 'F' => 'Fajar Contoh', 'G' => 'Gilang Contoh', 'H' => 'Hana Contoh',
    'I' => 'Irfan Contoh', 'J' => 'Jihan Contoh', 'K' => 'Kirana Contoh', 'L' => 'Lutfi Contoh',
];
// Huruf di luar daftar ini perempuan.
const HURUF_LAKI_LAKI = ['B', 'D', 'F', 'G', 'I', 'L'];

require __DIR__.'/../vendor/autoload.php';

$aplikasi = require __DIR__.'/../bootstrap/app.php';
$aplikasi->make(Kernel::class)->bootstrap();

$database = DB::selectOne('SELECT DATABASE() AS nama')->nama;

if (! app()->environment('local') || $database !== DATABASE_DEV) {
    fwrite(STDERR, 'Ditolak: hanya untuk APP_ENV=local dan database '.DATABASE_DEV.' (terbaca APP_ENV='.app()->environment()." dan database {$database}).\n");
    exit(1);
}

if (in_array('--coba', $argv, true) && in_array('--jalankan', $argv, true)) {
    fwrite(STDERR, "Ditolak: pilih salah satu, --coba atau --jalankan.\n");
    exit(1);
}

$mode = match (true) {
    in_array('--jalankan', $argv, true) => 'jalankan',
    in_array('--coba', $argv, true) => 'coba',
    default => 'rencana',
};

function catat(string $teks): void
{
    echo $teks.PHP_EOL;
}

/**
 * Satu perubahan: hanya disebut pada mode rencana, selain itu ditulis.
 */
function ubah(string $mode, string $teks, Closure $tulis): mixed
{
    $label = match ($mode) {
        'jalankan' => '  [dibuat]  ',
        'coba' => '  [dicoba]  ',
        default => '  [rencana] ',
    };

    catat($label.$teks);

    return $mode === 'rencana' ? null : $tulis();
}

function ada(string $teks): void
{
    catat('  [sudah ada] '.$teks);
}

function nisContoh(string $huruf): string
{
    return '992700'.str_pad((string) (ord($huruf) - ord('A') + 1), 2, '0', STR_PAD_LEFT);
}

$kodeKeluar = 0;

if ($mode === 'coba') {
    DB::beginTransaction();
}

try {
    catat(match ($mode) {
        'jalankan' => "MENJALANKAN di {$database}",
        'coba' => "COBA di {$database}: semua ditulis dalam satu transaksi, lalu dibatalkan",
        default => "RENCANA saja di {$database} (--coba untuk mencoba tanpa menyimpan, --jalankan untuk menulis)",
    });

    $pelaku = User::role(Peran::SuperAdmin->value)->where('status_aktif', true)->orderBy('id')->first()
        ?? throw new RuntimeException('Tidak ada akun super admin aktif.');
    Auth::setUser($pelaku);

    catat("\n1. Semester");
    $genap = app(PeriodeAkademik::class)->semesterPada(TANGGAL_UJI);

    if ($genap === null || $genap->tahunAjaran->nama !== TAHUN_AJARAN) {
        throw new RuntimeException('Semester yang memuat '.TANGGAL_UJI.' di tahun ajaran '.TAHUN_AJARAN.' tidak ditemukan.');
    }

    if ($genap->status_aktif) {
        ada('Genap '.TAHUN_AJARAN.' aktif');
    } else {
        ubah($mode, 'aktifkan semester Genap '.TAHUN_AJARAN, fn (): Semester => app(SemesterService::class)->activate($pelaku, $genap));
        $genap->refresh();
    }

    $rombel = Rombel::query()->where('tahun_ajaran_id', $genap->tahun_ajaran_id)->get()
        ->first(fn (Rombel $satu): bool => $satu->nama === ROMBEL_UJI)
        ?? throw new RuntimeException('Rombel '.ROMBEL_UJI.' tidak ditemukan.');

    // Wali kelas dan Guru M: guru aktif yang bukan guru BK, kepala sekolah,
    // atau pembina kesiswaan.
    $pengaturan = app(PengaturanSekolah::class);
    $guru = Ptk::query()->with('user')->where('jenis_ptk', JenisPtk::Guru->value)->where('status', StatusPtk::Aktif->value)->orderBy('id')->get()
        ->filter(fn (Ptk $ptk): bool => (bool) $ptk->user->status_aktif);
    $bk = $genap->status_aktif ? app(PenugasanGuru::class)->guruBkSemesterAktif()->first() : null;
    $calon = $guru->reject(fn (Ptk $ptk): bool => in_array((int) $ptk->id, [(int) $pengaturan->kepala_sekolah_ptk_id, (int) $pengaturan->pembina_kesiswaan_ptk_id], true)
        || ($genap->status_aktif && app(PenugasanGuru::class)->adalahGuruBk($ptk)))->values();

    catat("\n2. Wali kelas ".ROMBEL_UJI);
    $wali = app(WaliKelasService::class)->waliAktif($rombel)?->ptk;

    if ($wali !== null) {
        ada("wali kelas {$wali->user->name}");
    } elseif (! $genap->status_aktif) {
        catat('  [rencana] tetapkan wali kelas (guru dipilih sesudah semester aktif)');
    } else {
        $wali = $calon->first() ?? throw new RuntimeException('Tidak ada guru yang bisa menjadi wali kelas.');
        ubah($mode, "tetapkan {$wali->user->name} sebagai wali kelas mulai ".$genap->tanggal_mulai->toDateString(), fn () => app(WaliKelasService::class)->tetapkan($pelaku, $rombel, [
            'ptk_id' => $wali->id,
            'tanggal_mulai' => $genap->tanggal_mulai->toDateString(),
        ]));
    }

    catat("\n3. Penugasan mapel (bukan BK) di ".ROMBEL_UJI);
    $penugasan = null;
    $guruM = null;

    if ($genap->status_aktif) {
        foreach ($guru as $satu) {
            $penugasan = app(PenugasanGuru::class)->penugasanSemesterAktif($satu)
                ->first(fn (PenugasanMengajar $p): bool => (int) $p->rombel_id === (int) $rombel->id && ! app(PenugasanGuru::class)->adalahGuruBk($satu));

            if ($penugasan !== null) {
                $guruM = $satu;

                break;
            }
        }
    }

    if ($penugasan !== null) {
        ada("{$penugasan->mataPelajaran->nama} oleh {$guruM->user->name}");
    } elseif (! $genap->status_aktif) {
        catat('  [rencana] tambah penugasan mapel umum di '.ROMBEL_UJI.' untuk Guru M (dipilih sesudah semester aktif)');
    } else {
        $guruM = $calon->first(fn (Ptk $ptk): bool => (int) $ptk->id !== (int) $wali?->id)
            ?? throw new RuntimeException('Tidak ada guru lain untuk menjadi Guru M.');
        $mapel = MataPelajaran::query()->where('status_aktif', true)->where('jenis', 'umum')->where('kode', 'INDO')->first()
            ?? throw new RuntimeException('Mata pelajaran berkode INDO tidak ditemukan.');
        $penugasan = ubah($mode, "tugaskan {$guruM->user->name} mengajar {$mapel->nama} di ".ROMBEL_UJI.', 8 JP', fn (): PenugasanMengajar => app(PenugasanMengajarService::class)->tambah($pelaku, [
            'semester_id' => $genap->id,
            'rombel_id' => $rombel->id,
            'mata_pelajaran_id' => $mapel->id,
            'ptk_id' => $guruM->id,
            'jp' => 8,
            'konfirmasi' => true,
        ]));
    }

    catat("\n4. Roster Genap");
    $roster = app(RosterService::class);

    if ($roster->bisaSalin($genap)) {
        ada('roster Genap sudah terbit; tidak diubah (periksa blok Senin dan Selasa di layar)');
    } elseif ($roster->draf($genap) !== null) {
        catat('  [dilewati] sudah ada draf roster Genap; terbitkan atau hapus lewat layar Roster Pelajaran');
    } else {
        $berlaku = $roster->tanggalTerbitTerawal($genap);
        ubah($mode, ROMBEL_UJI." Senin dan Selasa jam ke-1 s.d. 2 dan 5 s.d. 6, terbit mulai {$berlaku}", fn () => DB::transaction(function () use ($roster, $pelaku, $genap, $penugasan, $berlaku): void {
            $draf = $roster->buatDraf($pelaku, $genap);

            foreach ([Hari::from(1), Hari::from(2)] as $hari) {
                foreach ([1, 5] as $jamMulai) {
                    $roster->aturBlok($pelaku, $draf, $hari, $jamMulai, 2, $penugasan, $roster->tanggalAcuanVersi($draf));
                }
            }

            $roster->terbitkan($pelaku, $draf, ['berlaku_mulai' => $berlaku, 'konfirmasi' => true]);
        }));
    }

    catat("\n5. Siswa ".ROMBEL_UJI.' (A sampai L)');
    $anggota = app(RombelSiswa::class)->anggotaAktifBerurut($rombel)->load('user');
    $siswa = [];
    $lain = [];

    foreach (array_keys(NAMA_SISWA) as $huruf) {
        $milikSkrip = $anggota->firstWhere('nis', nisContoh($huruf));

        if ($milikSkrip !== null) {
            $siswa[$huruf] = $milikSkrip;
        }
    }

    foreach ($anggota as $satu) {
        if (! in_array($satu->nis, array_map(nisContoh(...), array_keys(NAMA_SISWA)), true)) {
            $lain[] = $satu;
        }
    }

    foreach (array_keys(NAMA_SISWA) as $huruf) {
        if (isset($siswa[$huruf])) {
            ada("Siswa {$huruf}: {$siswa[$huruf]->user->name}");

            continue;
        }

        if ($lain !== []) {
            $siswa[$huruf] = array_shift($lain);
            ada("Siswa {$huruf}: {$siswa[$huruf]->user->name}");

            continue;
        }

        $nama = NAMA_SISWA[$huruf];
        // Tanggal masuk Siswa J harus hari uji, yang belum tiba; diisi lewat
        // layar pada harinya.
        $masuk = $huruf === 'J' ? null : TANGGAL_MASUK;
        $belumDitempatkan = Siswa::query()->with('user')->where('nis', nisContoh($huruf))->first();

        $siswa[$huruf] = ubah($mode, "Siswa {$huruf}: {$nama}, NIS ".nisContoh($huruf).($masuk === null ? ', tanggal masuk dikosongkan' : ", masuk {$masuk}"), function () use ($pelaku, $rombel, $huruf, $nama, $masuk, $belumDitempatkan): Siswa {
            $baru = $belumDitempatkan ?? app(SiswaService::class)->create($pelaku, [
                'name' => $nama,
                'nis' => nisContoh($huruf),
                'tanggal_masuk' => $masuk,
                'jenis_kelamin' => (in_array($huruf, HURUF_LAKI_LAKI, true) ? JenisKelamin::LakiLaki : JenisKelamin::Perempuan)->value,
            ]);
            app(PenempatanRombelService::class)->tempatkan($pelaku, $baru, $rombel);

            return $baru->load('user');
        });
    }

    catat("\n6. Kartu presensi");

    foreach (array_keys(NAMA_SISWA) as $huruf) {
        $pemilik = $siswa[$huruf] ?? null;
        $kartu = $pemilik === null ? null : KartuPresensi::query()->where('siswa_id', $pemilik->id)->whereNull('dinonaktifkan_pada')->orderBy('id')->first();

        if ($kartu !== null) {
            ada("Siswa {$huruf}: {$kartu->jenis->value} {$kartu->kode}");

            continue;
        }

        $kode = '99270000'.str_pad((string) (ord($huruf) - ord('A') + 1), 2, '0', STR_PAD_LEFT);
        ubah($mode, "Siswa {$huruf}: rfid {$kode}", fn () => app(KartuPresensiService::class)->tambah($pelaku, [
            'kelompok' => KelompokPresensi::Siswa->value,
            'jenis' => JenisKartu::Rfid->value,
            'pemegang_id' => $pemilik->id,
            'kode' => $kode,
        ]));
    }

    catat("\n7. Akun Petugas Presensi");
    $petugas = User::role(Peran::PetugasPresensi->value)->where('status_aktif', true)->orderBy('id')->first();

    if ($petugas !== null) {
        ada("akun {$petugas->username}");
    } else {
        ubah($mode, 'akun '.USERNAME_PETUGAS.' (kata sandi contoh seeder dev)', fn (): User => app(UserService::class)->create($pelaku, [
            'name' => 'Petugas Presensi Contoh',
            'username' => USERNAME_PETUGAS,
            'password' => SANDI_CONTOH,
            'peran' => Peran::PetugasPresensi->value,
        ]));
    }

    catat("\n8. Hari libur ".LIBUR_DARI.' s.d. '.LIBUR_SAMPAI);
    $gerbang = app(PresensiGerbang::class);
    $semuaSiswa = Siswa::query()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
    $rentang = [];
    $sebelumnya = null;

    for ($hari = CarbonImmutable::parse(LIBUR_DARI); $hari->toDateString() <= LIBUR_SAMPAI; $hari = $hari->addDay()) {
        $tanggal = $hari->toDateString();

        if (HariLibur::query()->whereDate('tanggal_mulai', '<=', $tanggal)->whereDate('tanggal_selesai', '>=', $tanggal)->exists()) {
            ada("{$tanggal} sudah libur");

            continue;
        }

        $adaPresensi = $gerbang->statusSiswaPada($tanggal, $semuaSiswa) !== []
            || collect($gerbang->harianPtk($tanggal))->contains(fn (array $baris): bool => $baris['status'] !== null);

        if ($adaPresensi) {
            catat("  [dilewati] {$tanggal} sudah punya presensi; tidak dijadikan libur");

            continue;
        }

        if ($sebelumnya !== null && $hari->subDay()->toDateString() === $sebelumnya) {
            $rentang[count($rentang) - 1][1] = $tanggal;
        } else {
            $rentang[] = [$tanggal, $tanggal];
        }

        $sebelumnya = $tanggal;
    }

    foreach ($rentang as [$mulai, $selesai]) {
        ubah($mode, "libur {$mulai} s.d. {$selesai}", fn (): HariLibur => app(HariLiburService::class)->tambah([
            'nama' => NAMA_LIBUR,
            'tanggal_mulai' => $mulai,
            'tanggal_selesai' => $selesai,
        ]));
    }

    catat("\nAkun untuk uji:");
    catat('  Wali kelas W : '.($wali?->user->username ?? '(belum ditentukan)').' ('.($wali?->user->name ?? '-').')');
    catat('  Guru M       : '.($guruM?->user->username ?? '(belum ditentukan)').' ('.($guruM?->user->name ?? '-').')');
    catat('  Guru BK      : '.($bk?->user->username ?? '(belum ditentukan)').' ('.($bk?->user->name ?? '-').')');
    catat(match ($mode) {
        'jalankan' => "\nSelesai.",
        'coba' => "\nSemua langkah lolos.",
        default => "\nTidak ada yang ditulis.",
    });
} catch (ValidationException $galat) {
    fwrite(STDERR, 'Berhenti: '.collect($galat->errors())->flatten()->implode(' ')."\n");
    $kodeKeluar = 1;
} catch (Throwable $galat) {
    fwrite(STDERR, 'Berhenti: '.$galat->getMessage()."\n");
    $kodeKeluar = 1;
} finally {
    // exit() di dalam blok try melewati finally, jadi keluar dilakukan sesudahnya.
    if ($mode === 'coba') {
        DB::rollBack(0);
        catat("\nTransaksi dibatalkan; tidak ada yang disimpan.");
    }
}

exit($kodeKeluar);
