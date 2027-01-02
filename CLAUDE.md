<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.4. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.
- Activate the `deploying-to-cloud` skill whenever deploying to Laravel Cloud, configuring Cloud environments or resources, using the Cloud CLI, or troubleshooting Cloud deployments.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This project uses PHPUnit. Create tests with `php artisan make:test --phpunit {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/phpunit` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

</laravel-boost-guidelines>

## Aturan proyek SIMAS

- Stack terkunci: PHP 8.4, Laravel 13, MariaDB 12.3.4, mengikuti Hostinger, Filament 5, Livewire 4, Tailwind 4,
  PHPUnit, Pint. Jangan menambah paket tanpa persetujuan.
- Lingkup saat ini: Foundation (pengguna, role, pengaturan, audit),
  Academic (tahun ajaran, semester, kelas, rombel, mapel, penugasan guru,
  pola jam pelajaran, jadwal mingguannya, periode khusus, dan roster
  pelajaran),
  People (guru, siswa, wali murid), dan Attendance (presensi gerbang masuk
  dan pulang: jadwal, kalender, kartu, scan, rekap harian, laporan; serta
  presensi kelas per mapel dan jurnal mengajar yang terbentuk darinya,
  dengan panel guru /guru, dan permohonan izin dan sakit siswa oleh wali
  kelas), dan Kesiswaan (E-POIN: aturan poin, catatan
  pelanggaran dan prestasi, saldo awal, tahapan tata tertib dan tindak
  lanjutnya, skorsing, surat, dan rekap), serta dokumen resmi
  (persetujuan kepala sekolah dan verifikasi QR, intinya di Foundation),
  dan Persuratan (surat menyurat: surat keluar umum sebagai dokumen resmi
  bernomor dengan register, daftar kode surat, dan register surat masuk
  dengan pindaian), serta Perpustakaan (buku, e-book berupa tautan,
  pinjam perorangan dan massal, kembali, belum kembali, cek
  tanggungan, kunjungan, denda, dan rekap bulanan, dengan Petugas Perpustakaan dari
  pengaturan di panel /guru), dan Buku Tamu (formulir publik /tamu,
  daftar tamu untuk operator dan kepala sekolah, rekap bulanan, dan poster
  QR).
  Jangan membuat tabel atau kode
  untuk presensi kegiatan, notifikasi (termasuk pengiriman
  ke orang tua atau WA Gateway; E-POIN hanya menyediakan titik sambung),
  halaman jurnal publik, disposisi surat, templat surat keterangan, surat
  tugas, templat surat yang bisa diubah sekolah, klasifikasi arsip lengkap,
  atau ekspor register.
- Struktur: app/Domains/{Foundation,Academic,People,Attendance,Kesiswaan,Persuratan,Perpustakaan,BukuTamu}/{Models,Services,Enums}.
  Kelas pengaturan (spatie/laravel-settings) di app/Domains/Foundation/Settings;
  settings migration di database/settings.
  Tampilan Filament di app/Filament. Policy di app/Domains/{Domain}/Policies.
- Foundation tidak bergantung pada domain lain. Ketergantungan BARU dari
  Foundation ke Academic, People, atau Attendance dilarang; pakai kontrak
  (interface di Foundation, diisi domain lain, diikat di
  AppServiceProvider), seperti CalonKepalaSekolah dan CalonPembinaKesiswaan; polanya sama dengan
  HariLiburPelajaran (kontrak Academic yang diisi Attendance) dan
  PoinOtomatisAktif (kontrak Attendance yang diisi Kesiswaan).
  Pengecualian lama yang sudah ada, jangan ditambah:
  - Model User ke People (Ptk, Siswa, WaliMurid);
  - UserPolicy ke People (Ptk);
  - UserService ke People (JenisKelaminWali).
- Semua rencana, laporan, pertanyaan kepada pengguna (termasuk pertanyaan
  pilihan), pesan commit, docblock, dan teks yang terlihat pengguna ditulis
  dalam bahasa Indonesia.
- Aturan bisnis hanya di Service. Resource, Page, dan Action Filament hanya
  memanggil Service dan tidak berisi transaksi atau logika penulisan data.
- Batas baca di layar: layar boleh memuat record yang sedang ditampilkan
  atau diubah (query tabel Filament, isi form). Pertanyaan tentang jam
  pelajaran atau jadwal pada suatu tanggal, pilihan yang sah (misalnya
  daftar pola jam yang boleh dipilih), dan aturan pemakaian (misalnya
  apakah sebuah data masih dipakai sehingga tidak boleh dihapus) wajib
  lewat Service atau JamPelajaran, tidak di-query sendiri di layar.
- Operasi yang menyentuh lebih dari satu tabel dibungkus DB::transaction di Service.
- Log aktivitas (spatie/laravel-activitylog v5): aksi bermakna, seperti aktifkan,
  nonaktifkan, atur ulang kata sandi, atau ubah role, dicatat eksplisit di Service
  dengan activity() di dalam transaksi yang sama. Tambah/ubah data master sederhana
  boleh memakai trait LogsActivity. Kata sandi dan remember_token tidak boleh masuk log.
- Path file yang datang dari form selalu divalidasi di Service: path harus berada
  di folder yang diharapkan dan filenya ada di disk. Service hanya menghapus file
  di folder miliknya sendiri.
- Tahun ajaran dan semester aktif selalu dibaca lewat
  App\Domains\Academic\Services\PeriodeAkademik (tahunAjaranAktif, semesterAktif,
  dan varian AtauGagal), jangan query status_aktif sendiri.
- Zona waktu aplikasi adalah zona waktu sekolah (Pengaturan Sekolah, WIB,
  WITA, atau WIT), diterapkan saat boot lewat
  PengaturanSekolahService::terapkanZonaWaktu, dengan APP_TIMEZONE sebagai
  cadangan. Jam dan tanggal presensi selalu dibaca lewat
  App\Domains\Foundation\Services\WaktuSekolah (sekarang, hariIni), dan jam
  yang berlaku untuk suatu tanggal lewat JadwalPresensi::untuk. Jangan
  menghitung jam presensi sendiri dari now() atau dari tabel
  waktu_presensi, hari_libur, atau pengecualian_waktu_presensi.
  Tanggal di luar rentang semester mana pun (PeriodeAkademik::semesterPada)
  bukan hari sekolah; JadwalPresensi::untuk memeriksanya sesudah hari libur
  dan pengecualian waktu, sehingga pengecualian di jeda antarsemester tetap
  berlaku.
- Tabel yang kelak merujuk tahun_ajaran atau semester memakai restrictOnDelete,
  supaya tahun ajaran yang sudah dipakai tidak bisa terhapus.
- Rombel siswa di tahun ajaran aktif dan anggota sebuah rombel tidak pernah
  di-query sendiri dari penempatan_rombel. Selalu baca lewat
  App\Domains\Academic\Services\RombelSiswa (rombelTahunAjaranAktif, anggota,
  jumlahSiswaAktif, dan varian untuk daftar). Menempatkan, memindah, dan
  menghapus penempatan hanya lewat PenempatanRombelService. Berlaku untuk
  presensi, jurnal, dan modul lain.
- Penugasan mengajar seorang guru di semester aktif (rombel dan mapel),
  kelompok mapel pilihannya, anggota sebuah kelompok, dan beban mengajar
  tidak pernah di-query sendiri dari penugasan_mengajar,
  kelompok_mapel_pilihan, atau anggota_kelompok_mapel_pilihan. Selalu baca
  lewat App\Domains\Academic\Services\PenugasanGuru
  (penugasanSemesterAktif, kelompokSemesterAktif, anggotaKelompok,
  bebanMengajar). Menulis penugasan hanya lewat PenugasanMengajarService,
  kelompok dan anggotanya hanya lewat KelompokMapelPilihanService, wali
  kelas hanya lewat WaliKelasService. Berlaku untuk jurnal kelas, presensi,
  dan modul lain.
- Siapa guru BK (penugasan mapel berlayanan BK di semester aktif) selalu
  dibaca lewat PenugasanGuru::adalahGuruBk atau guruBkSemesterAktif. Hak
  E-POIN (BK, Pembina Kesiswaan dari
  PengaturanSekolah::pembina_kesiswaan_ptk_id, kepala sekolah, dan siapa
  yang boleh melihat bab rahasia) selalu dibaca lewat
  App\Domains\Kesiswaan\Services\PetugasKesiswaan. BK dan Pembina
  Kesiswaan tidak memakai peran Spatie.
- Catatan poin dan ringkasan poin hanya ditulis lewat
  App\Domains\Kesiswaan\Services\PoinService, di bawah kunci baris
  ringkasan_poin per siswa per tahun ajaran. Catatan otomatis (alpa,
  terlambat, bolos) hanya lewat
  App\Domains\Kesiswaan\Services\PoinOtomatisService::hitungUlang, yang
  memutuskan dari presensi gerbang (dibaca lewat PresensiGerbang) dan
  kehadiran kelas (RekapPresensiKelas::bolosSiswaPada) pemicu apa yang
  seharusnya ada dan menyerahkan penulisannya ke
  PoinService::sinkronOtomatis: yang masih benar dibiarkan, yang tidak lagi
  benar dibatalkan dengan alasan "koreksi presensi" (dibatalkan_oleh null),
  yang belum ada dibuat, dengan rombel saat kejadian dari catatan presensi
  atau kehadiran kelas. Bolos satu catatan per siswa per hari, dengan
  jumlah_blok tersimpan; poinnya min(PoinOtomatisService::BATAS_BOLOS_HARIAN,
  bobot aturan bolos x jumlah blok); kalau jumlah blok berubah, catatan lama
  dibatalkan dan dibuat baru dengan bobot saat itu. Terlambat dari presensi
  manual dan koreksi (bukan hanya kios) diterima dan tetap menghasilkan poin
  (keputusan pengguna 2026-12-13). Bila presensi gerbang tidak menyimpan
  rombel_id, rombel diambil dari kehadiran kelas hari itu, lalu dari
  penempatan siswa di tahun ajaran tanggal itu (RombelSiswa::rombelDi);
  kalau tetap tidak ada, catatan dilewati dengan Log::warning.
  Poin otomatis hanya berlaku mulai PengaturanPresensi::poin_mulai_berlaku
  (dibaca lewat kelas settings, ditulis lewat PengaturanPresensiService);
  selama kosong tidak ada poin otomatis sama sekali, dan pada tanggal
  sebelum tanggal itu hitungUlang tidak membuat catatan serta membatalkan
  catatan otomatis aktif dengan alasan
  PoinService::ALASAN_DI_LUAR_MASA_BERLAKU ("di luar masa berlaku poin
  otomatis"), bukan "koreksi presensi".
  hitungUlang dipicu pendengar sinkron (bukan antrean)
  App\Domains\Kesiswaan\Listeners\HitungUlangPoinOtomatis, didaftarkan di
  AppServiceProvider, untuk event Attendance PresensiTercatat (siswa dan
  tanggal lewat PresensiGerbang::siswaDanTanggal; PTK diabaikan),
  KehadiranKelasBerubah, dan PresensiDihapus, yang semuanya baru terpancar
  sesudah commit presensi. Galat satu siswa ditangkap, dilaporkan lewat
  report(), dan tidak menggagalkan presensi yang sudah tersimpan maupun
  siswa berikutnya; yang terlewat diperbaiki perintah simas:hitung-ulang-poin
  (harian pukul 01:30, bawaan 7 hari sampai kemarin; siswa yang dihitung
  dibaca lewat PoinOtomatisService::siswaYangPerluDihitung, tanpa query
  tabel sendiri). Pada hari skorsing (dibaca lewat kontrak
  SkorsingPresensi) hitungUlang tidak membuat pemicu apa pun dan
  membatalkan catatan otomatis aktif dengan PoinService::ALASAN_SKORSING,
  dan pendengar yang sama menangani event Kesiswaan SkorsingBerubah dengan
  menghitung ulang setiap tanggal rentangnya sampai hari ini.
  PoinService::batal tetap menolak catatan otomatis. Poin dan kerahasiaan
  disalin ke setiap catatan. Log aktivitas
  untuk catatan rahasia hanya memuat fakta adanya catatan rahasia, siswa,
  pencatat, dan waktu (properti hanya ['rahasia' => true], deskripsi
  generik); tanpa poin, aturan, kode, uraian, keterangan, alasan, id
  catatan, maupun tahun ajaran. Tahapan dan tindak lanjut otomatis (buat,
  aktifkan kembali, gugur; tabel tindak_lanjut_poin) hanya lewat
  App\Domains\Kesiswaan\Services\TahapanPoin (status tahap mengikuti total
  saat ini; baris Selesai tidak pernah diubah; baris yang gugur karena
  dilampaui hidup lagi saat total kembali ke rentangnya; alasan gugur
  diperbarui saat total turun di bawah ambang), yang hanya dipanggil
  PoinService::perbaruiRingkasan di bawah kunci dan transaksi yang sama;
  event TahapPoinTercapai (ShouldDispatchAfterCommit) baru terpancar
  setelah commit. Penanganan tindak lanjut oleh BK (menunggu menjadi
  selesai, dengan tanggal_tindakan, hasil, catatan, dan nomor_surat) hanya
  lewat App\Domains\Kesiswaan\Services\TindakLanjutService, yang lebih dulu
  mengunci baris ringkasan_poin yang sama lewat PoinService::kunciRingkasan
  dan membaca ulang tugas dengan lockForUpdate; log aktivitasnya hanya
  memuat id tugas, tahap, dan status baru, tanpa teks bebas BK. Pemberitahuan orang tua (kontrak PemberitahuanOrangTua)
  belum punya implementasi dan tidak mengirim apa pun.
- Catatan, ringkasan, dan tindak lanjut poin tidak pernah di-query sendiri
  untuk ditampilkan, tetapi selalu dibaca lewat
  App\Domains\Kesiswaan\Services\PoinSiswa, yang menyaring baris rahasia
  sesuai penonton (hanya BK dan kepala sekolah). Wali kelas hanya untuk
  rombelnya dan hanya untuk tahun ajaran aktif (tahun ajaran lain: tanpa
  akses), dengan total penuh tanpa baris rahasia. Super admin dan
  operator tidak pernah melihat baris rahasia karena perannya. Kolom
  tindak lanjut yang berisi teks bebas BK (hasil, catatan, nomor_surat,
  alasan_gugur, dan kolom penanganan) hanya dimuat untuk BK dan kepala
  sekolah; penonton lain hanya mendapat tahap, status, tercapai_pada, dan
  tanggal_tindakan. Daftar tindak lanjut lintas siswa untuk BK dibaca lewat
  PoinSiswa::queryTindakLanjut (hanya BK dan kepala sekolah yang mendapat
  baris), dan pilihan siswa menurut penonton lewat PilihanSiswaPoin::cari
  dengan penonton (wali kelas hanya siswa rombelnya). Daftar siswa
  dengan total dan tahap (Profil Poin Siswa) dibaca lewat
  PoinSiswa::queryDaftarSiswa: siswa yang boleh dilihat penonton dan punya
  penempatan di tahun ajaran aktif apa pun statusnya, total dan tahap
  penuh dari ringkasan; penonton selain BK dan kepala sekolah diberi
  keterangan bahwa total termasuk catatan yang hanya dapat dilihat BK dan
  kepala sekolah. Angka dasbor E-POIN (tindak lanjut menunggu, siswa per
  tahap, skorsing hari ini) dibaca lewat PoinSiswa::ringkasanDasbor, hanya
  untuk BK dan kepala sekolah (penonton lain mendapat nol). Surat tindak
  lanjut adalah dokumen resmi: hanya disusun BK lewat
  App\Domains\Kesiswaan\Services\SuratTindakLanjut untuk baris Menunggu
  dan Selesai, dari satu templat resources/views/cetak/surat-tindak-lanjut.blade.php,
  tanpa rincian pelanggaran dan tanpa hasil atau catatan BK. Nomor surat
  adalah isian dokumen (wajib; diisi otomatis dari
  tindak_lanjut_poin.nomor_surat bila sudah terisi) dan dibekukan di
  salinan; surat final hanya dicetak sesudah disetujui kepala sekolah dan
  membaca nomor hanya dari salinan. Kolom tindak_lanjut_poin.nomor_surat
  tetap hanya diisi lewat Selesaikan. Pencatat yang tidak
  boleh melihat rahasia (Pembina dan
  lainnya) juga tidak boleh mencatat butir rahasia: PoinService menolaknya
  dan PilihanAturanPoin::pelanggaranUntuk tidak menampilkannya.
- Skorsing (tabel skorsing_siswa) hanya ditulis lewat
  App\Domains\Kesiswaan\Services\SkorsingService: hanya BK, hanya catat dan
  batal (tanpa ubah; koreksi rentang = batal lalu catat ulang), hanya
  untuk tahun ajaran aktif (catat maupun batal), rentang tanggal_mulai
  sampai tanggal_selesai inklusif di dalam tahun ajaran aktif (boleh
  melintasi jeda antarsemester), tanggal lampau dan masa depan di tahun
  ajaran itu boleh, tidak beririsan dengan skorsing aktif lain siswa yang
  sama, dasar opsional tindak lanjut tahap 80 yang belum gugur, alasan
  batal paling banyak 500 karakter, di bawah kunci
  PoinService::kunciRingkasan. Saat batal, alpa gerbang yang dipulihkan
  memakai rombel yang tersimpan di skorsing. Attendance membaca skorsing
  hanya lewat kontrak SkorsingPresensi (interface di Attendance, diisi
  Kesiswaan), tidak pernah dari tabelnya. Pada hari skorsing: penutupan
  gerbang tidak membuat alpa dan tidak ada status baru di presensi_harian;
  kehadiran kelas berstatus Skorsing yang mendahului status gerbang dan
  tidak bisa ditimpa guru; hari itu keluar dari penyebut persen hadir;
  tidak ada poin otomatis (catatan aktif dibatalkan dengan
  PoinService::ALASAN_SKORSING). Mencatat dan membatalkan skorsing
  menyesuaikan hari yang sudah ditutup di gerbang dan kelas; saat batal,
  siswa yang hari itu Hadir di gerbang menjadi Hadir di kelas, kecuali baris
  yang sebelum skorsing sudah ditandai Tidak hadir oleh guru, yang kembali
  Tidak hadir atau Bolos; baris bekas skorsing tidak menjadi Bolos karena
  penyesuaian gerbang; yang lain diproses ulang lewat logika penutupan.
  Fakta dan tanggal skorsing tidak
  rahasia (dibaca lewat PoinSiswa menurut penonton); dasar, catatan, dan
  alasan batal hanya untuk BK dan kepala sekolah, operator tidak melihat
  apa pun, dan log aktivitas hanya memuat id, siswa, dan rentang.
  Transaksi catat dan batal diulang otomatis saat deadlock
  (DB::transaction dengan attempts 3); log dan event tidak ganda karena
  ikut di-rollback atau baru terpancar sesudah commit.
- Jam pelajaran pada suatu tanggal (jam ke berapa berlangsung pukul
  berapa, dan apakah hari itu ada pelajaran) tidak pernah di-query sendiri
  dari pola_jam, slot_pola_jam, pola_jam_mingguan, periode_khusus, atau
  hari_periode_khusus, dan jam ke- tidak pernah dihitung sendiri. Selalu
  baca lewat App\Domains\Academic\Services\JamPelajaran (untuk, antara,
  hariIni).
  Urutannya ditentukan di sana: hari libur apa pun (lewat kontrak
  HariLiburPelajaran yang diisi Attendance), lalu periode khusus, lalu
  jadwal mingguan. Menulis pola jam hanya lewat PolaJamService, jadwal
  mingguan hanya lewat PolaJamMingguanService, periode khusus hanya lewat
  PeriodeKhususService.
  Berlaku untuk roster, jurnal kelas, presensi kelas, dan modul lain.
- Roster pelajaran (pada tanggal X, jam ke-N, siapa mengajar apa kepada
  siapa) tidak pernah di-query sendiri dari versi_roster atau
  entri_roster. Selalu baca lewat App\Domains\Academic\Services\JadwalPelajaran
  (untuk, antara, guruAntara, rombelAntara, siswaAntara). Menulis draf,
  entri, terbit, dan batal hanya lewat RosterService. Berlaku untuk jurnal
  kelas, presensi kelas, rekap jam mengajar, portal, dan modul lain.
  JadwalPelajaran menjawab siapa yang DIHARAPKAN hadir. Modul yang mencatat kejadian tentang siswa (jurnal, presensi kelas, e-poin, dan sejenisnya) wajib menyimpan siswa_id dan rombel_id pada saat kejadian dicatat, seperti presensi_harian. Peserta masa lalu tidak boleh dihitung ulang dari JadwalPelajaran.
- Presensi gerbang (rekap harian per rombel dan per PTK, rekap rentang
  tanggal per orang dan per rombel) tidak pernah di-query sendiri dari
  presensi_harian atau scan_presensi. Selalu baca lewat
  App\Domains\Attendance\Services\PresensiGerbang (harianPerRombel,
  harianPtk, rekapPerOrang, rekapPerRombel). Menulis scan, rekap harian,
  presensi manual, dan koreksi hanya lewat PresensiGerbangService; alpa
  otomatis hanya lewat PenutupanPresensiService; kartu hanya lewat
  KartuPresensiService, dan kode yang dipindai dikenali lewat
  PengenalKartu. Modul yang menulis presensi tidak pernah mengambil kunci
  identitas (KunciIdentitas). Berlaku untuk portal, notifikasi wali, dan
  modul lain.
- Pertemuan seorang guru pada suatu tanggal (blok jam ke- berurutan untuk
  rombel dan mapel atau kelompok yang sama, team teaching, guru pengganti
  harian) tidak pernah dirakit sendiri dari JadwalPelajaran. Selalu baca
  lewat App\Domains\Attendance\Services\PertemuanGuru (pada, hariIni).
  Jurnal mengajar dan presensi kelas (pertemuan, kehadiran siswa per
  pertemuan) tidak pernah di-query sendiri dari tabelnya; bacalah lewat
  PertemuanGuru dan pembaca rekap presensi kelas di Attendance. Menulis
  jurnal, kehadiran, tukar jam, penunjukan guru pengganti, alasan jam
  tidak terisi, dan buka kunci hanya lewat JurnalMengajarService (dan
  Service penutupan jurnal untuk jam tidak terisi, serta
  SinkronAlasanJurnalService untuk alasan otomatis dari presensi PTK).
  Kegagalan penutupan gerbang dan penutupan jurnal, selain Log::error,
  dicatat lewat KesehatanServer::catatPenutupanGagal di settings
  CatatanKesehatan (waktu, jenis, pesan singkat); peringatannya tampil di
  Kesehatan Server dan dasbor admin paling lama 48 jam, dan hilang bila
  penutupan jenis yang sama berhasil sesudahnya.
  Modul ini tidak pernah
  mengambil kunci identitas (KunciIdentitas) dan tidak pernah menulis
  presensi_harian; status gerbang siswa dibaca lewat PresensiGerbang.
  Pengecualian: pemeriksaan pemakaian sebelum menghapus data induk
  (rombel, kelompok mapel pilihan, penugasan mengajar) di Service
  pemiliknya boleh menghitung baris pertemuan_kelas, kehadiran_kelas, dan
  penggantian_guru sendiri, dengan sharedLock, hanya untuk pesan "sudah dipakai oleh N ...".
  Pemeriksaan yang sama (TahunAjaranService dan RombelService) boleh
  menghitung catatan_poin, ringkasan_poin, tindak_lanjut_poin, dan
  skorsing_siswa dengan sharedLock, hanya untuk pesan "sudah dipakai oleh
  N ...". Pemeriksaan yang sama juga boleh menghitung pinjaman dan
  kelompok_pinjaman dan kunjungan_perpustakaan (Perpustakaan) lewat DB::table dengan sharedLock, tanpa
  mengimpor model Perpustakaan, hanya untuk pesan "sudah dipakai oleh N ...".
- Permohonan izin dan sakit siswa (tabel permohonan_presensi dan
  permohonan_presensi_hari) hanya ditulis lewat PermohonanPresensiService.
  Yang mencatat wali kelas aktif rombel siswa saat ini; izin berlaku sejak
  dicatat, lalu diperiksa operator atau super admin tanpa menahan apa pun.
  Batal, pendekkan, dan penolakan memakai satu jalur. Presensi gerbang hanya
  diubah lewat PresensiGerbangService, dan kehadiran kelas sesudah
  pembatalan hanya lewat PenutupanJurnalService (tandaiPembatalanIzin sebelum
  gerbang berubah, betulkanPembatalanIzin sesudahnya), tidak pernah menjadi
  bolos. Alasan izin dan alasan penolakan tidak pernah dikirim ke presensi,
  jurnal, atau log; yang ditulis hanya "Permohonan #id". "Tidak hadir" dari
  guru menjadi alpa tanpa poin sesudah izin dibatalkan. Catatan dari
  permohonan aktif tidak bisa dikoreksi lewat Presensi Harian; sesudah
  semester tanggal itu berakhir, boleh dikoreksi lagi.
- Nama rombel (X-A, XI-C, X-1), yaitu tingkat dan penanda, tidak pernah
  disimpan atau dirakit sendiri. Selalu
  baca lewat $rombel->nama, atau App\Domains\Academic\Models\Rombel::namaDari()
  kalau belum memegang model. Berlaku untuk jadwal, jurnal, presensi, dan modul
  lain.
- Nama lengkap guru dan staf dengan gelar ("Dra. Hafida, S.Pd., Gr.") tidak
  pernah dirakit sendiri. Selalu baca lewat $ptk->nama_lengkap, atau
  App\Domains\People\Models\Ptk::namaLengkapDari() kalau belum memegang model.
  Berlaku untuk wali kelas, jadwal, jurnal, rapor, dan modul lain.
- Dokumen resmi (tabel dokumen_resmi dan persetujuan_dokumen) hanya
  ditulis lewat App\Domains\Foundation\Services\DokumenResmiService:
  Draf → Menunggu → Disetujui atau Ditolak (catatan wajib), Disetujui →
  Dicabut (alasan wajib); Ditolak dan Dicabut akhir. Golongan cetakan
  ditetapkan di kode per jenis lewat kontrak JenisDokumen (Foundation,
  diisi domain lain, didaftarkan di AppServiceProvider), tanpa tabel
  templat. Yang menyetujui, menolak, dan mencabut hanya PTK yang saat itu
  menjadi kepala sekolah di PengaturanSekolah, dari panel /guru, sesudah
  konfirmasi kata sandi paling lama 15 menit sebelumnya, tanpa
  persetujuan massal. Saat disetujui: nama, NIP, dan jabatan kepala
  sekolah disalin, waktu persetujuan dari WaktuSekolah::sekarang (tidak
  bisa diisi), dan isi dibekukan sebagai salinan JSON kanonik (hanya
  teks dan angka, tanpa logo) beserta sidik sha256; setiap persetujuan
  punya kode verifikasi acak sendiri. Cetak final selalu dari salinan,
  dan QR hanya tercetak sesudah disetujui; sebelumnya hanya pratinjau
  bertanda "DRAF — belum disetujui". Setujui memakai sidik PDF terakhir
  yang dibuka kepala sekolah (disimpan di sesi lewat DokumenResmiService),
  bukan sidik saat dialog dibuka. Mengubah isian dokumen yang sudah
  disetujui menggugurkan persetujuannya dan mengembalikannya ke
  Menunggu; perubahan data sumber tidak. Riwayat kepala sekolah cukup
  dari log Pengaturan Sekolah dan salinan penanda tangan, tanpa tabel
  riwayat jabatan. Halaman publik /verifikasi/{kode} hanya menampilkan
  status (Sah, Dicabut, Tidak ditemukan) dan kolom publik jenis itu,
  tidak pernah data pribadi. Cetakan sistem lain tidak memakai modul ini.
- Persuratan. Petugas Persuratan (satu atau lebih PTK aktif, guru maupun
  tendik, dari PengaturanSekolah::petugas_persuratan_ptk_ids) selalu dibaca
  lewat App\Domains\Persuratan\Services\PetugasPersuratan, tanpa peran
  Spatie. Petugas menyusun dan mengajukan surat keluar, mencatat dan
  mengoreksi surat masuk, dan melihat kedua register; operator melihat
  kedua register dan mengelola kode surat, tidak menyusun; kepala sekolah
  menyetujui lewat alur dokumen resmi dan melihat kedua register. Operator
  dan super admin tidak melihat PDF surat keluar kecuali ia sendiri petugas.
  Panel /guru terbuka juga bagi PTK aktif yang menjadi Petugas Persuratan
  (lewat kontrak Foundation yang diisi Persuratan, dipakai
  User::canAccessPanel). Tolak-bawaan: setiap halaman, resource, dan widget
  /guru wajib punya penjaga; petugas yang bukan guru hanya membuka dasbor
  dan halaman persuratan; test yang menelusuri registry panel /guru menjaga
  ini. Surat keluar (tabel surat_keluar) hanya ditulis lewat
  SuratKeluarService; dokumen resminya tetap lewat DokumenResmiService
  (jenis surat-keluar-umum). Salinan kolom register (kode_surat_id, hal,
  alamat_penerima, sifat) ditulis dalam transaksi yang sama dengan isian.
  Nomor surat keluar berbentuk {kode}/{urut 3 digit}/{bulan Romawi}/{tahun},
  satu urutan lintas kode, diulang tiap tahun kalender, diberikan saat
  ajukan lewat hook JenisDokumenBernomor di dalam transaksi ajukan
  (attempts 3); isiSaatIni hanya membaca nomor tersimpan. Penghitung nomor
  (surat keluar dan agenda surat masuk) satu baris per jenis per tahun:
  baris dipastikan dengan insertOrIgnore di luar transaksi, lalu
  lockForUpdate lewat primary key di dalam transaksi; dilarang exists() atau
  lockForUpdate pada rentang kosong. Indeks unik (tahun, urut) menjadi
  penjaga terakhir. Nomor tidak pernah dipakai ulang dan melekat pada
  barisnya. Surat keluar berstatus Disetujui, Ditolak, dan Dicabut dikunci
  (dijaga lewat JenisDokumenSuratKeluar::bolehMenyusun). Koreksi sesudah
  disetujui: kepala sekolah mencabut, lalu petugas memakai "Salin ke draf
  baru" (untuk Ditolak dan Dicabut; baris baru tanpa nomor). Nomor Ditolak
  dan Dicabut tercatat "tidak terpakai" di register dan tidak dipakai
  ulang. Kode surat (tabel kode_surat) hanya ditulis
  lewat KodeSuratService: kode tidak bisa diubah sesudah ada surat bernomor
  yang memakainya dan tidak bisa dihapus bila dipakai (hanya nonaktif);
  nama boleh diubah. Surat masuk (tabel surat_masuk) hanya ditulis lewat
  SuratMasukService: bukan dokumen resmi (tanpa persetujuan, QR, atau
  disposisi); nomor agenda urut per tahun tidak pernah berubah; tanpa hapus,
  salah catat ditandai batal dengan alasan; koreksi tercatat di log
  aktivitas. Pindaian hanya di disk privat, diunduh hanya lewat rute
  berizin, tidak pernah lewat URL publik. Kop surat (surat tindak lanjut
  dan surat keluar) berasal dari satu partial di resources/views/cetak/bagian;
  templat roster punya kop sendiri.
- Perpustakaan, denda dan rekap. Denda (tabel denda_perpustakaan) hanya
  ditulis lewat App\Domains\Perpustakaan\Services\DendaService (tagihan saat
  kembali, kembali rusak, dan hilang; lunas dan bebaskan dengan alasan
  wajib), dan dibaca lewat TagihanDenda; rekap bulanan (layar /guru, /admin,
  dan PDF) hanya dibaca lewat RekapPerpustakaan, tanpa nama siswa dan tanpa
  kolom "tersedia". Layar tidak meng-query tabelnya sendiri. Denda terlambat
  hanya untuk pinjaman perorangan siswa, per hari kalender, paling besar
  sebanyak denda hilang, dan hanya berlaku mulai
  PengaturanPerpustakaan::denda_mulai_berlaku: selama kosong tidak ada denda
  terlambat sama sekali (wajib diisi sebelum dipakai). Denda hilang dan rusak
  berlaku untuk semua jenis pinjaman. Selama tarif terlambat lebih dari 0,
  denda hilang wajib lebih dari 0. Nominal disalin dan dibekukan saat
  tagihan dibuat; mengubah pengaturan tidak mengubah tagihan lama. Batal
  kembali ditolak bila pinjaman sudah punya tagihan. Tanpa pembukuan kas.
- Penghapusan:
  - Data yang punya riwayat dan dirujuk data lain tidak dihapus, tetapi
    diganti statusnya (nonaktifkan dan aktifkan), seperti mata pelajaran dan
    pengguna.
  - Data induk boleh dihapus permanen selama belum dipakai, seperti tahun
    ajaran dan rombel. Ini dijaga restrictOnDelete di database dan
    pemeriksaan pemakaian di Service, dengan pesan yang menyebut apa yang
    memakainya.
  - SoftDeletes hanya untuk konten yang tidak dirujuk data akademik, seperti
    artikel dan galeri.
- Hak akses lewat Policy dan Spatie Permission.
- Nama tabel, kolom, dan model memakai istilah sekolah berbahasa Indonesia:
  peserta_didik, wali_murid, tahun_ajaran.
- Setiap Service yang punya aturan wajib punya feature test PHPUnit.
- Verifikasi (berlaku sejak 2026-12-12, untuk semua putaran):
  - Setiap commit: test merah dulu, lalu hanya test terkait (`--filter`
    atau folder domain yang disentuh, ditambah test lintas modul yang
    relevan), `vendor/bin/pint --test`, dan
    `vendor/bin/phpstan analyse --memory-limit=1G` (Larastan level 5, app/
    dan database/).
  - Paratest penuh (`php artisan test --parallel --processes=4 --compact`)
    sekali di akhir setiap putaran, dijalankan di latar belakang selama
    laporan disusun. Bawaan 4 proses (acuan: sekitar 1.450–2.200 detik untuk
    ±4.750 test, bisa lebih lama bila laptop sibuk; MariaDB laptop sudah
    disetel, buffer pool 1G dan flush 2).
  - Kalau paratest akhir putaran gagal: cari commit penyebabnya dengan
    menjalankan HANYA test yang gagal per commit (git bisect), bukan
    paratest penuh berulang.
  - Dilarang loop tunggu (`until`/`while` dengan `grep` atau `sleep`)
    pada log, file keluaran, atau transkrip. Test dijalankan di
    foreground dengan timeout; hanya paratest penuh akhir putaran yang
    boleh di latar belakang, ditunggu lewat notifikasi selesai tanpa
    polling.
  - Subagen harus selesai tanpa pekerjaan latar belakang yang masih
    berjalan sebelum melapor.
  - Kalau sebuah perintah test pindah ke latar belakang, HENTIKAN atau
    TUNGGU sampai selesai sebelum menjalankan test lain di database test
    yang sama. Test bersamaan di satu database dilarang (hasilnya gagal
    palsu karena tabrakan).
- Skema hanya diubah lewat migration baru. Dilarang tanpa persetujuan:
  migrate:fresh, migrate:reset, db:wipe, menghapus kolom atau tabel, mengubah .env.
- Satu tugas, satu commit. Berhenti dan laporkan setelah setiap tugas.
- Riwayat git tidak pernah diubah. Dilarang, kecuali diminta secara
  eksplisit di tugas itu: `git commit --amend`, `git rebase`, `git reset`
  pada commit yang sudah ada, dan `git push --force`. Perbaikan atas commit
  sebelumnya selalu dibuat sebagai commit baru.
- Kalau instruksi tidak bisa diikuti persis, berhenti dan tanyakan. Jangan
  memilih jalan lain sendiri.
