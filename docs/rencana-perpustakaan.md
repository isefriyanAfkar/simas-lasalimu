# Rencana modul Perpustakaan

Disusun 2026-12-20 di atas `main` 83891ea. Rencana saja; belum ada kode.
Kebutuhan sudah dikunci sekolah (lihat permintaan Riyan). Bagian "Usul di
luar cakupan" di akhir tidak termasuk rencana.

## 0. Hasil pemeriksaan sebelum menulis rencana

**a. Pemaksa ganti kata sandi.** Tidak ikut berubah.
- `WajibGantiKataSandi` (authMiddleware persisten panel admin dan guru)
  hanya membaca `harus_ganti_kata_sandi`; tidak menyentuh akses panel.
- `BuatKataSandi::canAccess` memakai `User::bisaMembukaPanel()`
  (`User.php:215`), yang memanggil `bisaMembukaPanelGuru()` (`:106`), yang
  memanggil `AksesPanelGuru`. Dengan opsi A, `AksesPanelGuru` diikat ke
  kelas gabungan, jadi petugas perpustakaan tendik otomatis bisa membuka
  `BuatKataSandi` dan tetap dipaksa ke sana. `User.php` tidak berubah.
- `UserService:481` (keterangan kartu akun "Belum punya panel untuk
  dibuka") ikut benar tanpa diubah.

**b. Penanda halaman dan test tolak-bawaan.** Usul paling kecil: penanda
kedua, bukan mengganti nama penanda lama.
- Tambah interface `App\Filament\Support\TerbukaBagiPetugasPerpustakaan`
  (kosong, sama seperti `TerbukaBagiPetugasPersuratan`).
- `HariIni` dan `BuatKataSandi` memakai kedua penanda. Halaman
  `App\Filament\Guru\Pages\Perpustakaan\*` hanya memakai penanda
  perpustakaan dan menjaga aksesnya sendiri lewat `PetugasPerpustakaan`.
- `PenjagaBawaanPanelGuruTest` dijadikan per jenis petugas (data provider:
  tendik petugas persuratan, tendik petugas perpustakaan). Untuk setiap
  jenis: halaman, resource, dan widget yang terbuka harus bertanda
  penanda jenis itu; penanda persuratan hanya boleh di `HariIni`,
  `BuatKataSandi`, dan namespace `Persuratan`; penanda perpustakaan hanya di
  `HariIni`, `BuatKataSandi`, dan namespace `Perpustakaan`.
- Test silang baru: tendik petugas persuratan mendapat 403 di semua halaman
  perpustakaan, dan sebaliknya. Ini yang menjamin modul A tidak terbuka
  bagi petugas modul B walaupun keduanya bisa membuka panel.
- Docblock `KhususGuru`, `TerbukaBagiPetugasPersuratan`, dan
  `AksesPanelGuru` diperbarui (menyebut dua penanda).

**c. Dasbor HariIni.** Tidak ada blok modul di sana. `HariIni` hanya
menampilkan jam mengajar dari `PertemuanGuru` (kosong bagi tendik) dan
jurnal yang dibuka. Petugas perpustakaan tidak melihat apa pun dari
Persuratan, dan menu Persuratan tersembunyi karena `canAccess` bernilai
false. Panel guru tidak punya widget terdaftar. Rencana ini TIDAK menambah
blok ke `HariIni`. Aturan untuk nanti: blok modul apa pun di `HariIni`
wajib dijaga lewat kelas penentu hak modulnya.

**d. Peralihan tahun ajaran.**
- Pinjaman tidak pernah ditutup otomatis. Setiap baris menyimpan
  `tahun_ajaran_id` dan (siswa) `rombel_id` saat dipinjam, jadi tidak
  berubah saat siswa naik kelas atau pindah rombel.
- Pinjaman PTK yang jatuh tempo di akhir Genap: sesudah TA berganti, statusnya
  "lewat jatuh tempo" di daftar Belum kembali per PTK (daftar itu tidak
  disaring ke TA aktif). Tidak ada denda (bawaan untuk PTK). Untuk tahun
  berikutnya petugas mencatat kembali lalu meminjamkan ulang (tanpa
  perpanjangan); jatuh tempo baru otomatis akhir Genap TA yang baru.
- Pinjaman massal yang belum kembali tetap tampil per kelompok dengan nama
  rombel saat dipinjam (rombel TA lama), dengan saringan tahun ajaran
  (bawaan: semua TA yang masih punya pinjaman terbuka). Kembali massal
  tetap bisa dari kelompok itu.
- Bila belum ada semester Genap di TA aktif, pinjaman PTK ditolak dengan
  pesan yang meminta operator melengkapi semester (lihat aturan P-12).

**e. Buku hilang.** Pilihan: tercatat terpisah dan mengurangi "tersedia"
sampai total dicatat ulang; total judul TIDAK dikurangi otomatis.
- `tersedia = jumlah_total − sedang dipinjam − hilang sesudah total_dicatat_pada`.
- Alasan: (1) `jumlah_total` adalah angka hasil hitung fisik petugas dan
  hanya diubah oleh petugas; menguranginya otomatis mencampur dua sumber
  dan menimbulkan hitung ganda saat petugas menghitung ulang rak; (2)
  dengan pembatas `total_dicatat_pada`, hitung ulang menyerap kehilangan
  sebelumnya tanpa hitung ganda; (3) riwayat hilang tetap utuh per
  pinjaman untuk denda dan rekap.

## 1. Tabel, enum, dan pengaturan

Semua tabel memakai FK `restrictOnDelete` (pola tabel yang merujuk data
induk). Tidak ada SoftDeletes.

**`buku`** (satu baris per judul)
- `id`, `judul` string(255), `pengarang` string(150) null, `penerbit`
  string(150) null, `tahun_terbit` smallint unsigned null
- `jenis` string(20) → enum `JenisBuku`: PaketSiswa, BukuGuru, Umum, Fiksi,
  Referensi
- `mata_pelajaran_id` FK `mata_pelajaran` null, `tingkat` tinyint unsigned
  null (enum Academic `Tingkat`)
- `jumlah_total` int unsigned, `total_dicatat_pada` datetime
- `aktif` boolean default true, `keterangan` text null, timestamps
- Indeks: (`jenis`), (`mata_pelajaran_id`), (`tingkat`), (`aktif`, `judul`)
- Tanpa indeks unik judul (data lama boleh punya judul sama, misalnya edisi
  berbeda).

**`ebook`**
- `id`, `judul` string(255), `url` string(2048), `mata_pelajaran_id` FK
  null, `tingkat` null, `aktif` boolean, timestamps
- Indeks (`aktif`, `judul`).

**`kelompok_pinjaman`** (satu baris per pinjam massal)
- `id`, `buku_id` FK, `rombel_id` FK, `tahun_ajaran_id` FK,
  `tanggal_pinjam` date, `jatuh_tempo` date, `dicatat_oleh` FK `users`,
  `keterangan` string(500) null, timestamps
- Indeks (`buku_id`, `rombel_id`).

**`pinjaman`** (satu baris = satu eksemplar untuk satu orang)
- `id`, `buku_id` FK, `jenis` string(20) → enum `JenisPinjaman`:
  SiswaPerorangan, SiswaMassal, Ptk
- `siswa_id` FK null, `ptk_id` FK null, CHECK tepat satu terisi
- `rombel_id` FK null (rombel siswa saat dipinjam), `tahun_ajaran_id` FK
  (TA saat dipinjam), `kelompok_pinjaman_id` FK null
- `tanggal_pinjam` date, `jatuh_tempo` date
- `status` string(20) → enum `StatusPinjaman`: Dipinjam, Kembali, Hilang
- `tanggal_kembali` date null, `kondisi_kembali` string(10) null → enum
  `KondisiKembali`: Baik, Rusak
- `dinyatakan_hilang_pada` datetime null (waktu pencatatan, untuk riwayat)
  dan `revisi_total_saat_hilang` int null (salinan `buku.revisi_total` saat
  dinyatakan hilang; dasar rumus P-23). Penyimpangan dari rencana awal:
  rumus P-23 memakai penghitung revisi, bukan perbandingan waktu dengan
  `total_dicatat_pada`, supaya tidak bergantung pada jam dan hasilnya
  deterministik; artinya sama. `buku.revisi_total` naik satu setiap "Catat
  ulang total".
- `dicatat_oleh` FK `users`, `ditutup_oleh` FK `users` null (yang mencatat
  kembali atau hilang)
- `catatan` string(500) null, timestamps
- Unik (`kelompok_pinjaman_id`, `siswa_id`)
- Indeks (`buku_id`, `status`), (`siswa_id`, `status`), (`ptk_id`,
  `status`), (`rombel_id`, `status`), (`status`, `jatuh_tempo`)

**`denda_perpustakaan`** (putaran 2)
- `id`, `pinjaman_id` FK, `jenis` string(20) → enum `JenisDenda`:
  Terlambat, Hilang, Rusak
- `jumlah_hari` smallint unsigned null (hanya terlambat), `nominal` int
  unsigned (disalin saat tagihan dibuat; perubahan pengaturan tidak
  mengubah tagihan lama)
- `status` string(20) → enum `StatusDenda`: BelumDibayar, Lunas, Dibebaskan
- `alasan_dibebaskan` string(500) null, `diselesaikan_pada` datetime null,
  `diselesaikan_oleh` FK `users` null, `dibuat_oleh` FK `users`, timestamps
- Unik (`pinjaman_id`, `jenis`); indeks (`status`)

**Pengaturan** `App\Domains\Foundation\Settings\PengaturanPerpustakaan`
(grup `perpustakaan`, settings migration di `database/settings`), ditulis
hanya lewat `PengaturanPerpustakaanService` (Perpustakaan, pola
`PengaturanPresensiService`):
- `petugas_ptk_ids` list<int> `[]`
- `batas_pinjam_siswa_hari` int `7`
- putaran 2: `denda_terlambat_per_hari` 1000, `denda_hilang` 50000,
  `denda_rusak` 15000, `denda_mulai_berlaku` ?string null (Y-m-d; selama
  null tidak ada tagihan terlambat, pola `poin_mulai_berlaku`)

Enum di `app/Domains/Perpustakaan/Enums`, dengan `label()` berbahasa
Indonesia; `AksiPerpustakaan` untuk nama event log aktivitas (pola
`AksiPersuratan`).

## 2. Kontrak dan pengisinya

| Kontrak | Letak interface | Pengisi | Dipakai |
|---|---|---|---|
| `AksesPanelGuru` (sudah ada) | Foundation | kelas gabungan baru `AksesPanelGuruGabungan` (Foundation) yang membaca semua pengisi bertag `akses-panel-guru`: `AksesPanelGuruPetugasPersuratan` dan `AksesPanelGuruPetugasPerpustakaan` | `User` (tanpa perubahan) |
| `PengenalPeminjam` (baru) | Perpustakaan | Attendance `PengenalPeminjamDariKartu` (memakai `PengenalKartu`) | halaman pinjam perorangan, cek tanggungan |
| `TanggunganSebelumKeluar` (baru) | People | Perpustakaan `TanggunganPerpustakaan` | aksi Ubah status siswa dan PTK; kelak modul proses tahunan |

- `AksesPanelGuruGabungan`: benar bila salah satu pengisi benar; tanpa
  pengisi selalu false. Diikat di `AppServiceProvider` lewat
  `$this->app->tag([...], 'akses-panel-guru')` dan `bind(AksesPanelGuru::class, fn ($app) => new AksesPanelGuruGabungan($app->tagged('akses-panel-guru')))`.
  Tidak mengimpor kelas Persuratan atau Perpustakaan; test arsitektur
  diperluas ke Perpustakaan.
- `PengenalPeminjam::kenali(string $dibaca): PeminjamDikenali`. Hasilnya
  memuat siswa atau PTK, atau pesan penolakan berbahasa Indonesia:
  "Kartu tidak dikenal.", "Kartu ini sudah dinonaktifkan.", "Pemilik kartu
  tidak berstatus aktif." Kartu yang tidak `aktif()` dan pemegang yang tidak
  aktif selalu ditolak (menutup celah `PengenalKartu.php:36-47`). Syarat
  penempatan TA aktif untuk siswa diperiksa di Perpustakaan (P-3), bukan di
  Attendance.
- `TanggunganSebelumKeluar::untukSiswa(Siswa): list<string>` dan
  `untukPtk(Ptk): list<string>`: kalimat siap tampil, misalnya "2 buku
  belum dikembalikan: Matematika X (jatuh tempo 3 Januari 2027), ..." dan
  (putaran 2) "Denda belum dibayar Rp15.000". Daftar kosong berarti tidak
  ada tanggungan. Hanya peringatan: `SiswaService::ubahStatus` dan
  `PtkService::ubahStatus` TIDAK diubah dan tidak menolak. Pinjaman tidak
  dihapus atau diubah saat status keluar. Modul proses tahunan
  (kelulusan atau kenaikan massal) kelak WAJIB memakai kontrak yang sama.

## 3. Service dan aturan bisnis

Domain `app/Domains/Perpustakaan/{Models,Services,Enums,Policies}`. Tanggal
selalu dari `WaktuSekolah::hariIni()`; TA dan semester dari
`PeriodeAkademik`; rombel dari `RombelSiswa`; nama rombel dan PTK lewat
`$rombel->nama` dan `$ptk->nama_lengkap`. Setiap transaksi yang menulis
pinjaman mengunci baris `buku` lewat primary key lebih dulu, lalu baris
pinjaman (urutan kunci: buku → kelompok → pinjaman → denda), dengan
`attempts: 3`. Log aktivitas eksplisit di dalam transaksi.

**PetugasPerpustakaan** (penentu hak, hanya membaca)
- P-1 Petugas = PTK aktif (guru atau tendik) yang idnya ada di
  `petugas_ptk_ids`, akunnya aktif. Tanpa peran Spatie.
- P-2 Rekap dilihat petugas, kepala sekolah yang menjabat
  (`DokumenResmiService::akunKepalaSekolah`), operator, dan super admin.

**PengaturanPerpustakaanService**
- P-30 Petugas hanya PTK aktif, tanpa duplikat; boleh kosong (memunculkan
  peringatan dasbor admin).
- P-31 `batas_pinjam_siswa_hari` 1–30.
- P-32 (putaran 2) nominal 0–10.000.000; `denda_mulai_berlaku` tidak boleh
  tanggal lampau saat diisi.

**BukuService** dan **EbookService**
- P-20 Judul wajib; `jumlah_total` ≥ 0; mapel (bila diisi) harus mapel aktif;
  tingkat harus enum `Tingkat`.
- P-21 Mengubah `jumlah_total` hanya lewat aksi "Catat ulang total", yang
  juga mengisi `total_dicatat_pada` dan mencatat log (angka lama dan baru).
- P-22 Buku tidak pernah dihapus bila sudah punya pinjaman; hanya nonaktif.
  Buku nonaktif tidak bisa dipinjam, tetapi pinjaman terbukanya tetap bisa
  dikembalikan. Buku tanpa pinjaman boleh dihapus permanen.
- P-23 `tersedia` dihitung (bagian 0e), tidak pernah disimpan. Dibaca lewat
  `StokBuku` (query dengan subquery hitung), dipakai layar dan rekap.
- P-24 URL e-book wajib `http` atau `https`; e-book boleh dihapus permanen
  (tidak dirujuk data lain), dicatat di log.

**PeminjamanService**
- P-3 Peminjam siswa: status Aktif dan punya penempatan di TA aktif
  (`RombelSiswa::rombelTahunAjaranAktif`); `rombel_id` dan
  `tahun_ajaran_id` disalin saat itu.
- P-4 Peminjam PTK: `status === StatusPtk::Aktif`, jenis apa pun.
- P-5 Buku harus aktif.
- P-6 Seorang peminjam tidak boleh memegang dua pinjaman berstatus Dipinjam
  untuk judul yang sama.
- P-7 Stok tidak cukup (`tersedia` < jumlah yang dipinjam): lihat pertanyaan 3;
  bawaan rencana adalah peringatan, tidak menolak.
- P-8 Pinjaman perorangan siswa: jatuh tempo bawaan `tanggal_pinjam + batas`
  (pengaturan, awal 7). Petugas boleh memperpendek. Ditolak di server bila
  melebihi batas atau sebelum tanggal pinjam.
- P-9 Tanggal pinjam = hari ini (tidak bisa diisi mundur di putaran ini).
- P-10 Tidak ada perpanjangan; tidak ada aksi ubah jatuh tempo.
- P-11 Pinjaman massal: buku + rombel TA aktif + siswa terpilih (bawaan:
  semua anggota aktif rombel lewat `RombelSiswa::anggotaAktifBerurut`,
  petugas boleh menghapus centang). Satu `kelompok_pinjaman` dan satu
  baris `pinjaman` per siswa, jenis SiswaMassal. Siswa yang sudah memegang
  judul itu (P-6) dilewati dan disebut di pesan hasil. Ditolak bila rombel
  itu sudah punya kelompok untuk buku yang sama yang masih punya pinjaman
  Dipinjam (mencegah klik ganda). Jatuh tempo: lihat pertanyaan 2.
- P-12 Pinjaman PTK: jatuh tempo bawaan = `tanggal_selesai` semester Genap TA
  aktif, lewat method baru `PeriodeAkademik::akhirSemesterGenapTahunAjaranAktif()`.
  Petugas boleh memperpendek, tidak boleh melewatinya. Tanpa semester Genap,
  ditolak dengan pesan yang meminta operator melengkapi semester.

**PengembalianService**
- P-13 Kembali perorangan: status Dipinjam → Kembali dengan kondisi Baik atau
  Rusak, `tanggal_kembali` = hari ini.
- P-14 Kembali massal: semua pinjaman Dipinjam dalam satu kelompok menjadi
  Kembali (kondisi Baik) sekali klik, kecuali siswa yang ditandai
  pengecualian; pengecualian tetap Dipinjam. Pinjaman yang sudah Kembali
  atau Hilang tidak disentuh.
- P-15 Hilang: Dipinjam → Hilang dengan `dinyatakan_hilang_pada` = hari ini.
  Hilang tidak bisa diubah lagi di putaran 1.
- P-16 Batal kembali: Kembali → Dipinjam hanya pada hari yang sama dengan
  `tanggal_kembali` (untuk salah klik kembali massal), dicatat di log.
  Putaran 2: ditolak bila sudah ada tagihan denda untuk pinjaman itu.
- P-17 Baris pinjaman tidak pernah dihapus.

**PinjamanTerbuka** (pembaca, hanya membaca)
- P-18 Belum kembali per rombel (dari `rombel_id` tersimpan, dengan saringan
  TA) dan per PTK; tanda "lewat jatuh tempo" bila `jatuh_tempo` < hari ini.
- P-19 Tanggungan satu siswa atau PTK: pinjaman Dipinjam (dan putaran 2:
  denda BelumDibayar), dari semua TA.

**DendaService** (putaran 2)
- P-40 Terlambat hanya untuk jenis SiswaPerorangan. Dibuat saat pinjaman
  dikembalikan bila `tanggal_kembali` > `jatuh_tempo`. Hari = hari kalender
  dari `max(jatuh_tempo + 1, denda_mulai_berlaku)` sampai `tanggal_kembali`.
  Nominal = hari × tarif, paling besar nominal hilang. Tanpa
  `denda_mulai_berlaku` tidak ada tagihan terlambat.
- P-41 Hilang: tagihan nominal hilang dibuat saat dinyatakan hilang, untuk
  semua jenis pinjaman. Pinjaman yang hilang tidak mendapat tagihan
  terlambat.
- P-42 Rusak: tagihan nominal rusak dibuat saat kembali dengan kondisi Rusak,
  untuk semua jenis pinjaman.
- P-43 BelumDibayar → Lunas atau → Dibebaskan (alasan wajib, ≤ 500 karakter).
  Lunas dan Dibebaskan final. Tanpa pembukuan kas.
- P-44 Satu tagihan per jenis per pinjaman (indeks unik).
- P-45 Denda terlambat yang masih berjalan (pinjaman belum kembali) hanya
  dihitung untuk tampilan, tidak disimpan.

**RekapPerpustakaan** (putaran 2, hanya membaca) — isi minimal satu bulan:
- Koleksi: jumlah judul aktif dan eksemplar per jenis; tersedia pada akhir
  bulan (atau hari ini untuk bulan berjalan); hilang bulan itu.
- Sirkulasi: pinjaman bulan itu per jenis (perorangan siswa, massal dengan
  jumlah kelompok dan eksemplar, PTK); eksemplar kembali; peminjam berbeda
  (siswa, PTK); 5 judul paling sering dipinjam.
- Belum kembali pada akhir bulan: jumlah dan yang lewat jatuh tempo.
- Denda: tagihan per jenis (jumlah dan nominal), lunas, dibebaskan, belum
  dibayar.
- Tanpa nama siswa (laporan ke dinas hanya angka).
- PDF: cetakan sistem tanpa QR, kop dari `cetak/bagian/kop-surat`, blok
  tanda tangan basah "Mengetahui, Kepala Sekolah" dan "Petugas
  Perpustakaan" tanpa salinan dokumen resmi.

## 4. Layar dan izin

| Layar | Panel | Siapa | Penjaga |
|---|---|---|---|
| Daftar Buku (tambah, ubah, catat ulang total, nonaktif) | /guru | petugas | `PetugasPerpustakaan` + penanda |
| Daftar E-book | /guru | petugas | sama |
| Pinjam (perorangan: pindai kartu siswa atau PTK, cari judul) | /guru | petugas | sama |
| Pinjam massal per rombel | /guru | petugas | sama |
| Belum kembali (tab per rombel/kelompok, per PTK; aksi kembali, kembali rusak, hilang, kembali massal dengan pengecualian, batal kembali) | /guru | petugas | sama |
| Cek tanggungan (pindai kartu atau cari nama) | /guru | petugas | sama |
| Denda (putaran 2) | /guru | petugas | sama |
| Rekap bulanan + PDF (putaran 2) | /guru | petugas, kepala sekolah | P-2 |
| Pengaturan Perpustakaan (petugas, batas hari, nominal denda) | /admin | operator, super admin | izin halaman Shield |
| Peringatan "belum ada Petugas Perpustakaan" | dasbor /admin | operator, super admin | pola `PeringatanPetugasPersuratan` |
| Rekap bulanan (lihat + PDF, putaran 2) | /admin | operator, super admin | P-2 |
| Peringatan tanggungan di aksi Ubah status siswa/PTK | /admin | yang sudah boleh mengubah status | izin yang ada |

- Guru biasa dan tendik yang bukan petugas tidak melihat apa pun.
- Izin halaman admin ditambah ke `PeranDanIzinSeeder` (dijalankan
  `scripts/perbarui.sh`); dokumen uji manual menyebut seeder itu di DB dev.
- Layar hanya memanggil Service atau pembaca; tidak ada transaksi di layar.

## 5. Urutan commit

Setiap commit: test merah dulu karena perilaku (badan method kosong, bukan
kelas yang belum ada), test terkait, `pint --test`, `phpstan`.

**Putaran 1**

| # | Isi | Test merah utama | Berkas utama |
|---|---|---|---|
| L0 | CLAUDE.md: lingkup Perpustakaan, domain baru, aturan pinjaman, kontrak, penanda (seizin Riyan) | — (dokumen) | `CLAUDE.md` |
| L1 | Akses panel gabungan | pengisi kedua bertag membuka panel bagi tendik (gagal karena ikatan tunggal); tanpa pengisi false; test Persuratan tetap hijau; arsitektur Foundation tanpa Perpustakaan | `Foundation/Services/AksesPanelGuruGabungan.php`, `AppServiceProvider.php`, `AksesPanelGuru.php` (docblock), test |
| L2 | Pengaturan, PetugasPerpustakaan, pengisi akses panel, halaman Pengaturan Perpustakaan, widget peringatan, izin | P-1, P-30, P-31; tendik petugas perpustakaan membuka `/guru`; operator melihat peringatan | settings migration, `PengaturanPerpustakaan.php`, `Perpustakaan/Services/{PetugasPerpustakaan,PengaturanPerpustakaanService,AksesPanelGuruPetugasPerpustakaan}.php`, `Filament/Pages/KelolaPengaturanPerpustakaan.php`, widget, `PeranDanIzinSeeder` |
| L3 | Penanda kedua dan test tolak-bawaan per jenis petugas | tendik petugas perpustakaan mendapat 403 di semua halaman kecuali `HariIni`, `BuatKataSandi`, dan namespace Perpustakaan; test silang | `TerbukaBagiPetugasPerpustakaan.php`, `HariIni.php`, `BuatKataSandi.php`, `PenjagaBawaanPanelGuruTest.php` |
| L4 | Buku | P-20–P-23, termasuk rumus tersedia dengan hilang sebelum dan sesudah catat ulang | migration `buku`, model, factory, enum, `BukuService`, `StokBuku`, halaman Daftar Buku |
| L5 | E-book | P-24 | migration `ebook`, `EbookService`, halaman |
| L6 | Kontrak PengenalPeminjam | kartu nonaktif ditolak; pemegang nonaktif ditolak; kartu aktif dikenali sebagai siswa atau PTK | `Perpustakaan/Services/PengenalPeminjam.php`, `Attendance/Services/PengenalPeminjamDariKartu.php`, `AppServiceProvider` |
| L7 | Pinjam perorangan siswa dan PTK | P-3–P-10, P-12 | migration `pinjaman` (+`kelompok_pinjaman`), `PeminjamanService`, `PeriodeAkademik::akhirSemesterGenapTahunAjaranAktif`, halaman Pinjam |
| L8 | Pinjam massal dan kembali massal | P-11, P-14 (pengecualian tetap Dipinjam; rombel tersimpan tidak berubah sesudah siswa dipindah) | `PeminjamanService`, `PengembalianService`, halaman Pinjam massal |
| L9 | Kembali, rusak, hilang, batal kembali, Belum kembali | P-13, P-15–P-18, termasuk tampilan sesudah TA berganti | `PengembalianService`, `PinjamanTerbuka`, halaman Belum kembali |
| L10 | Kontrak tanggungan dan Cek tanggungan | P-19; modal Ubah status menampilkan peringatan; `ubahStatus` tetap berhasil dan pinjaman tidak berubah | `People/Services/TanggunganSebelumKeluar.php`, `Perpustakaan/Services/TanggunganPerpustakaan.php`, `SiswasTable.php`, `PtksTable.php`, halaman Cek tanggungan |
| L11 | Seeder data rekaan dan uji manual | — (seeder dan dokumen; seeder diuji jalan dua kali tanpa baris ganda) | `PerpustakaanContohSeeder`, `docs/uji-manual-perpustakaan.md` |

**Putaran 2**

| # | Isi | Test merah utama | Berkas utama |
|---|---|---|---|
| L12 | Pengaturan denda dan tabel denda; tagihan otomatis saat kembali, rusak, hilang | P-32, P-40–P-42, P-44; massal dan PTK tanpa terlambat; batas atas; sebelum `denda_mulai_berlaku` | settings migration, migration `denda_perpustakaan`, `DendaService`, kaitan di `PengembalianService` |
| L13 | Lunas, dibebaskan, halaman Denda, denda di tanggungan | P-43, P-45, P-16 (batal kembali ditolak bila ada tagihan) | `DendaService`, halaman Denda, `TanggunganPerpustakaan` |
| L14 | Rekap bulanan di layar | angka literal dari data rekaan per bagian rekap | `RekapPerpustakaan`, halaman /guru dan /admin |
| L15 | PDF rekap | PDF tanpa QR, satu halaman untuk data biasa, kop sama dengan surat | templat `cetak/rekap-perpustakaan.blade.php`, PNG lewat `scripts/pdf-ke-png.ps1` |
| L16 | Uji manual putaran 2 | — | `docs/uji-manual-perpustakaan.md` |

## 6. Ukuran

- Putaran 1: 12 commit (L0–L11), 4 migration + 1 settings migration, ±13
  kelas domain, 7 halaman /guru + 1 halaman /admin + 1 widget, perkiraan
  ±110 test. Paling berisiko: L1/L3 (akses panel) dan L8 (massal).
- Putaran 2: 5 commit (L12–L16), 1 migration + 1 settings migration, ±4
  kelas, 3 halaman + 1 templat PDF, perkiraan ±50 test.
- Paratest penuh sekali di akhir setiap putaran.

## 7. Risiko

1. Akses panel (L1, L3): salah tag atau penanda membuka halaman guru bagi
   tendik petugas. Dijaga test registry per jenis petugas dan test silang.
2. Angka stok lama tidak dipercaya: bila stok dipakai untuk menolak, pinjam
   massal pagi hari bisa terhalang. Bawaan rencana hanya peringatan
   (pertanyaan 3).
3. Klik ganda pinjam massal membuat dua kelompok. Dijaga P-11 dan kunci
   baris buku.
4. Pinjaman PTK tanpa semester Genap di TA aktif (P-12) menghentikan
   peminjaman guru sampai operator melengkapi semester.
5. Denda pada pinjaman yang sudah terlambat sebelum modul denda dipasang:
   dijaga `denda_mulai_berlaku`.
6. CLAUDE.md saat ini melarang tabel dan kode perpustakaan; L0 wajib lebih
   dulu.
7. DB dev tanpa `PeranDanIzinSeeder` tidak punya izin halaman admin baru
   (pelajaran dari Persuratan); dokumen uji manual menyebutnya.

## 8. Jawaban Riyan atas lima pertanyaan (dikunci di commit L0)

1. **Jumlah di pinjam massal:** satu eksemplar per siswa; siswa dipilih
   dengan centang, semua anggota aktif tercentang di awal.
2. **Jatuh tempo pinjam massal:** bawaan hari yang sama dengan tanggal
   pinjam; petugas boleh mengisi sampai akhir semester Genap TA aktif.
3. **Stok tidak cukup:** hanya peringatan, tidak ditolak (tersedia minus
   ditampilkan merah di Daftar Buku).
4. **Tempat isian Petugas Perpustakaan:** halaman Pengaturan Perpustakaan
   (bersama batas hari), bukan Pengaturan Sekolah.
5. **CLAUDE.md:** boleh diubah di L0, hanya bagian yang melarang tabel dan
   kode perpustakaan (kata "perpustakaan" dihapus dari daftar larangan).
   Tidak ada perubahan lain di CLAUDE.md.

Aturan tambahan yang dikunci di L0:
- P-23 (rumus tersedia, eksplisit): `tersedia = jumlah_total − pinjaman
  berstatus Dipinjam − pinjaman berstatus Hilang yang dinyatakan hilang
  SESUDAH total terakhir diperbarui`. Hilang yang dicatat sebelum total
  terakhir diperbarui tidak dipotong lagi karena sudah terserap hitung ulang
  rak. Diwujudkan sebagai `revisi_total_saat_hilang = buku.revisi_total`
  (lihat penyimpangan di bagian tabel `pinjaman`).
- P-8 (jatuh tempo pinjaman perorangan siswa): bawaan tanggal pinjam +
  `batas_pinjam_siswa_hari` (awal 7); petugas boleh memperpendek; DITOLAK
  di server bila melebihi batas, dengan pesan berbahasa Indonesia. Tidak
  ada perpanjangan (P-10).

## Usul di luar cakupan (bukan bagian rencana)

- Daftar e-book dibuka untuk semua guru (sekarang hanya petugas).
- "Hilang lalu ditemukan" (Hilang → Kembali) dengan tagihan hilang
  dibebaskan otomatis.
- Tanggal pinjam mundur untuk mencatat pinjaman yang terlewat dicatat.
- Ekspor rekap ke Excel.
