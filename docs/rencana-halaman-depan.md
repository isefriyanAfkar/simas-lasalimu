# Rencana Halaman Depan publik

Disusun 2 Januari 2027 di cabang `halaman-depan`, dari `main` a89db5b.
Rencana saja; belum ada kode. Halaman ini menggantikan beranda aplikasi lama
saat pindah Juli 2027.

## 1. Yang perlu diketahui lebih dulu

**Berkas desain acuan tidak ada.** `docs/desain/beranda-merah.html` tidak
ditemukan di cabang mana pun, di riwayat git, maupun di folder proyek.
Akibatnya empat hal ini tidak diketahui, dan tidak dikarang di sini:

- tata letak dan warna merah yang tepat;
- isi dan urutan tiga slide selain slide pendaftaran;
- nama dan teks enam layanan digital;
- isi kartu akses cepat, dan angka statistik mana saja yang tampil.

Untuk layanan, akses cepat, dan statistik, bagian 4 dan 6 memuat **usul** dari
modul V2 yang sudah ada. Usul itu diganti begitu berkasnya tersedia. Langkah
H1–H5 tidak menunggu desain; H6–H8 menunggu.

**Ukuran: muat dalam 2–4 hari kerja**, asalkan berkas desain tersedia sebelum
H6. Perkiraannya 3.250 baris termasuk test, setara modul Buku Tamu (46
berkas, 3.299 baris), yang commit pertamanya 25 Desember 23.13 dan perbaikan
uji manual terakhirnya 26 Desember 22.35. Urutan yang dipotong bila ternyata
lebih besar ada di bagian 12.

**Akibat bagi pengguna sekarang.** Sejak digabung, guru dan petugas yang biasa
membuka alamat utama melihat halaman depan dulu, lalu menekan "Masuk SIMAS".

## 2. Keadaan sekarang

| Hal | Sekarang | Tempat |
|---|---|---|
| Alamat `/` | dialihkan ke login admin | `routes/web.php:20`, dijaga `tests/Feature/Routes/HalamanAwalTest.php:9` |
| Halaman publik lain | `/tamu`, `/verifikasi/{kode}`, `/verifikasi/laporan/{uuid}` | `routes/web.php:22-27`, `:46-52` |
| Gaya halaman publik | HTML mandiri, CSS sebaris, selalu `noindex, nofollow` | `resources/views/tamu/kerangka.blade.php:6-36`, `resources/views/verifikasi/kerangka.blade.php:6-30` |
| Login | satu halaman untuk semua akun; guru dibawa ke `/guru` | `app/Filament/Pages/Auth/Login.php:81-85`, `:177-188` |
| Siswa dan wali | tidak bisa membuka panel mana pun | `app/Domains/Foundation/Enums/Peran.php:20-25`, `app/Domains/Foundation/Models/User.php:91-100` |
| Pengaturan Sekolah | hanya super admin yang boleh menyimpan | `app/Domains/Foundation/Settings/PengaturanSekolah.php:39-73`, `app/Domains/Foundation/Services/PengaturanSekolahService.php:103-105` |
| Baca pengaturan dengan aman | nama dan logo tidak gagal bila pengaturan belum ada | `PengaturanSekolahService.php:245-255`, `:437-444` |
| Halaman pengaturan untuk operator | izin `Update:Pengaturan…` per modul | `app/Filament/Pages/KelolaBukuTamu.php:39-49`, `config/filament-shield.php:285-304` |
| Unggah logo | berkas asli langsung masuk folder publik | `app/Filament/Pages/KelolaPengaturanSekolah.php:94-102` |
| Pemroses foto | JPG, PNG, WebP menjadi JPEG 1280 px, metadata dibuang | `app/Domains/Foundation/Services/PemrosesFoto.php:34-88` |
| Folder publik | disk `public`, alamat `/storage` | `config/filesystems.php:41-51`, `:79-81`; tautannya dibuat sekali saat pemasangan (`docs/pemasangan.md:128`) |
| Build CSS dan JS | tidak ada di server; `@vite` tidak dipakai di mana pun | `scripts/perbarui.sh:313-335` |
| Cache dan sesi | disimpan di database | `config/cache.php:18`, `.env.example:30`, `:40` |
| Staging | memakai `APP_ENV=production`, sama seperti produksi | `docs/pemasangan-hostinger.md:159` |
| Kolom jebakan bot | kiriman dibuang, pengirim melihat terima kasih | `app/Http/Controllers/FormulirTamuController.php:59-61` |

Tiga akibatnya untuk rencana ini:

1. CSS dan skrip ditulis sebaris seperti `/tamu`: tanpa Tailwind, font luar,
   atau paket baru.
2. Rute `/` dibuat tanpa sesi, memakai pola `routes/web.php:46-48`. Kalau
   tidak, setiap pengunjung dan bot menambah satu baris di tabel sesi.
3. Staging tidak bisa dikenali dari `APP_ENV`, jadi noindex butuh penanda
   sendiri (bagian 8).

## 3. Isian pengaturan

Kelas baru `PengaturanHalamanDepan` di `app/Domains/Foundation/Settings`, grup
`halaman_depan`. Semua isian awalnya kosong dan pendaftaran awalnya mati, jadi
tidak ada teks contoh yang bisa tampil.

### Isian baru, diubah operator

| Isian | Jenis dan batas | Wajib | Akibat bila kosong |
|---|---|---|---|
| Slide 1, 2, 3: judul | teks satu baris, 80 huruf | bila teks atau foto slide itu terisi | slide itu tidak tampil |
| Slide 1, 2, 3: teks | teks, 200 huruf | tidak | hanya judul |
| Slide 1, 2, 3: foto | JPG, PNG, WebP, 15 MB | tidak | panel merah |
| Slide 1, 2, 3: keterangan foto | teks, 150 huruf | bila ada foto | tidak berlaku |
| Sambutan: teks | teks beberapa paragraf, 2.000 huruf | tidak | bagian sambutan hilang |
| Sambutan: foto | seperti foto slide | tidak | panel merah berisi nama |
| Pendaftaran: diaktifkan | ya atau tidak, awalnya tidak | — | menu, slide, kartu, dan bagian hilang |
| Pendaftaran: tanggal mulai dan selesai | tanggal; selesai tidak sebelum mulai | bila diaktifkan | keempatnya hilang |
| Pendaftaran: keterangan | teks, 1.000 huruf | tidak | hanya tanggal yang tampil |
| Pendaftaran: tautan informasi | http atau https, 2.048 huruf | tidak | tanpa tombol |
| Pendaftaran: foto dan keterangannya | seperti foto slide | tidak | panel merah |
| Tautan Google Maps | https, alamat Google Maps saja, 2.048 huruf | tidak | tombol peta hilang |

- Slide memakai tiga tempat tetap, bukan daftar bebas, karena hero berisi
  empat slide dan satu di antaranya milik Pendaftaran.
- Mengaktifkan pendaftaran tanpa tanggal ditolak saat simpan, supaya operator
  tidak mengira sudah tampil. Pembaca halaman tetap memeriksa kedua syarat.
- Satu nilai lagi disimpan tanpa menjadi isian: kepala sekolah pemilik
  sambutan, diisi sistem (keputusan 4 di bagian 16).
- Bila desain ternyata punya tombol di tiap slide, tambah dua isian per slide
  (tulisan tombol dan tautannya) di H2 dan H4.

### Isian yang dipakai ulang dari Pengaturan Sekolah

Jenis dan batasnya tidak berubah (`PengaturanSekolahService.php:302-321`;
ukuran logo di `KelolaPengaturanSekolah.php:98`).

| Isian | Jenis dan batas | Wajib | Dipakai untuk | Akibat bila kosong |
|---|---|---|---|---|
| Nama sekolah | teks, 255 huruf | ya | header, hero, judul tab, kaki halaman | "SIMAS" (hanya bila pengaturan belum pernah diisi) |
| Logo | PNG, JPG, WebP, 1 MB | tidak | header | nama saja |
| Alamat | teks, 1.000 huruf | tidak | kontak | baris itu hilang |
| Telepon | teks, 30 huruf | tidak | kontak | baris itu hilang |
| Email | alamat email, 255 huruf | tidak | kontak | baris itu hilang |
| Kepala sekolah | pilihan guru aktif | tidak | nama di sambutan | seluruh sambutan hilang, juga bila PTK-nya tidak lagi aktif |

### Siapa yang boleh mengubah

| Isian | Boleh mengubah |
|---|---|
| Halaman Depan (isian baru) | operator dan super admin, lewat izin baru `Update:PengaturanHalamanDepan` |
| Isian Pengaturan Sekolah | tetap hanya super admin; operator melihatnya baca saja di halaman Halaman Depan |
| Buka atau tutup Buku Tamu | operator, seperti sekarang |
| Izin mesin pencari | hanya lewat `.env` di server |

Perubahan dicatat di Log Aktivitas. Tanggal dan tautan dicatat nilai lama dan
barunya; teks panjang dan foto cukup "diubah", "diganti", atau "dihapus".

## 4. Isi tiap bagian

- **Header:** logo, nama sekolah, menu, dan tombol "Masuk SIMAS" ke
  `/admin/login`. Menu hanya memuat bagian yang sedang tampil.
- **Hero:** slide operator, ditambah slide Pendaftaran bila syaratnya
  terpenuhi. Tanpa slide sama sekali, tampil satu panel merah berisi nama
  sekolah dan "Masuk SIMAS".
- **Akses cepat (usul):** Masuk SIMAS, Isi Buku Tamu, Pendaftaran (bersyarat),
  Kontak (bila ada isinya).
- **Sambutan:** foto, teks, nama kepala sekolah. Keputusan 9 dibaca sebagai
  larangan data siswa; nama kepala sekolah tetap tampil karena berasal dari
  Pengaturan Sekolah. Nama guru lain tidak pernah tampil.
- **Pendaftaran:** "Dibuka mulai …", "Dibuka sampai …", atau "Sudah ditutup",
  dihitung dari `WaktuSekolah::hariIni`. Sesudah tanggal selesai bagian ini
  tetap tampil sebagai "Sudah ditutup" sampai operator mematikannya; halaman
  pengaturan mengingatkan operator.
- **Kontak:** alamat, telepon (`tel:`), email (`mailto:`), tombol "Buka di
  Google Maps".

**Layanan digital (usul nama dan teks).** Di atas kartu tertulis "Akun SIMAS
saat ini untuk guru dan petugas."

| Layanan | Teks | Tombol |
|---|---|---|
| Presensi Gerbang | Kehadiran datang dan pulang dicatat dengan kartu di gerbang. | Masuk SIMAS |
| Jurnal dan Presensi Kelas | Guru mencatat pelajaran dan kehadiran siswa di kelas. | Masuk SIMAS |
| E-POIN | Guru BK dan pembina mencatat tata tertib dan prestasi siswa. | Masuk SIMAS |
| Perpustakaan | Petugas mencatat peminjaman dan pengembalian buku. | Masuk SIMAS |
| Persuratan dan Dokumen | Surat resmi sekolah ber-QR. Keasliannya diperiksa dengan memindai QR di dokumen. | Masuk SIMAS |
| Buku Tamu | Terbuka untuk umum. Tamu mengisi sendiri dari HP. | Isi Buku Tamu |

Selama operator menutup formulir, kartu Buku Tamu bertuliskan "Sedang ditutup
sementara" tanpa tombol.

## 5. Tampilan saat kosong, sebagian, dan lengkap

| Bagian | Semua kosong | Sebagian terisi | Lengkap |
|---|---|---|---|
| Header | nama sekolah, menu Layanan, Masuk SIMAS | menu hanya bagian yang tampil | semua menu dan logo |
| Hero | satu panel merah berisi nama sekolah | hanya slide berjudul; satu slide tampil tanpa kendali; tanpa foto memakai panel merah | tiga slide dan slide pendaftaran |
| Akses cepat | Masuk SIMAS, Isi Buku Tamu | ditambah Kontak | empat kartu |
| Sambutan | hilang | teks dengan panel merah | foto, teks, nama |
| Statistik | hilang bila semua nol | hanya angka di atas nol | empat angka |
| Pendaftaran | hilang | tanggal saja | tanggal, keterangan, tombol |
| Layanan | enam kartu | enam kartu | enam kartu |
| Kontak | hilang | hanya baris yang terisi | semua baris dan tombol peta |

## 6. Statistik

| Angka (usul) | Rumus | Tidak dihitung |
|---|---|---|
| Siswa | `Siswa` berstatus `aktif` | lulus, mutasi keluar, keluar |
| Guru | `Ptk` berjenis `guru`, berstatus `aktif` | mutasi, pensiun, berhenti |
| Tenaga kependidikan | `Ptk` berjenis `tendik`, berstatus `aktif` | sama |
| Rombel | rombel tahun ajaran aktif, lewat `RombelSiswa::opsiRombelTahunAjaranAktif` (`RombelSiswa.php:136`) | tahun ajaran lain |

Siswa sengaja tidak dihitung dari penempatan rombel. Di awal tahun ajaran,
tepat saat pindah Juli 2027, penempatan baru terisi sebagian, sehingga
angkanya akan tampil terlalu kecil.

- Keempat angka disimpan di cache selama satu jam. Kunjungan berikutnya hanya
  membaca cache, tanpa menghitung; test menjaganya. Pembaruan server
  mengosongkan cache, jadi angka dihitung ulang sesudahnya.
- Yang tetap dibaca di setiap kunjungan hanya pengaturan (halaman depan dan
  buku tamu; pengaturan sekolah memang sudah dibaca di setiap permintaan) dan
  nama kepala sekolah.
- Bila penghitungan atau cache gagal, bagian statistik hilang, galatnya
  dilaporkan, dan halaman tetap terbuka. Kegagalan tidak disimpan di cache.

## 7. Gambar

- **Diterima:** JPG, PNG, WebP sampai 15 MB, sama dengan batas unggahan
  sementara (`config/livewire.php:136`).
- **Hasil:** satu JPEG dengan sisi terpanjang 1280 px lewat `PemrosesFoto`.
  Lebar hero dibatasi 1280 px, jadi foto tidak diperbesar di layar lebar.
- **Berkas asli tidak pernah masuk folder publik**, karena foto HP bisa memuat
  lokasi GPS. `FileUpload::storeFiles(false)` membiarkannya di unggahan
  sementara yang privat, lalu Service memprosesnya. Filament 5.12.4 memakai
  cara yang sama di `ImportAction.php:151`.
- **Penyimpanan:** disk `public`, `halaman-depan/<uuid>.jpg`. Ganti foto
  berarti nama baru, jadi browser tidak menampilkan foto lama.
- **Urutan simpan:** periksa semua teks, proses foto, tulis dalam transaksi,
  lalu hapus foto lama sesudah commit. Bila gagal di tengah, foto baru dihapus
  dan foto lama tetap.
- **Penghapusan** hanya di dalam `halaman-depan/`. Path yang dikirim form harus
  sama persis dengan yang tersimpan di tempat itu; selain itu ditolak. Ini juga
  menangkap dua operator yang mengganti foto yang sama.
- **Foto yang berkasnya hilang di server** dianggap kosong dan diganti panel
  merah, supaya tidak ada gambar rusak sesudah pindah server.
- Backup database tidak memuat foto. Dokumen pemasangan ditambah: cadangkan
  `storage/app/public/halaman-depan`.
- Petunjuk di form: "Foto mendatar. Pastikan orang di dalam foto setuju fotonya
  tampil di internet."

## 8. Keamanan dan mesin pencari

- **Isian selalu teks biasa.** Ditampilkan dengan `{{ }}`; baris baru lewat CSS.
  Test memastikan tidak ada `{!! !!}` di folder view ini, dan isian berisi
  `<script>` tampil sebagai tulisan.
- **Tautan hanya http dan https**, dengan aturan yang sama seperti e-book
  (`EbookService.php:165`).
- **Tautan peta** hanya menerima `maps.app.goo.gl`, `goo.gl/maps`,
  `maps.google.com`, `google.com/maps`, dan `google.co.id/maps`. Alamat
  `google.com/url?…` ditolak karena bisa mengalihkan ke situs lain.
- **Halaman tetap terbuka bila pengaturan belum terisi.** Setiap sumber dibaca
  terpisah; pengaturan yang belum ada atau database yang gagal dianggap
  kosong. Jawabannya tetap 200, dengan header, Masuk SIMAS, dan layanan.
- **Tanpa data siswa.** Halaman hanya menerima angka statistik. Test mengisi
  database dengan siswa dan guru, lalu memastikan nama dan NIS-nya tidak ada
  di halaman.

**Noindex.** Kunci baru `SIMAS_IZINKAN_MESIN_PENCARI` di `.env`, dibaca lewat
`config/simas.php`. Selama belum diisi `true`, `/` mengirim
`noindex, nofollow` di meta dan header `X-Robots-Tag`.

- Bawaannya menolak, karena lupa mengisinya di staging tidak berakibat apa-apa.
  Lupa di produksi terlihat di halaman pengaturan: "Mesin pencari belum
  diizinkan di server ini."
- Penandanya di `.env`, bukan sakelar di layar, karena `.env` tidak ikut
  tersalin saat database produksi disalin ke staging.
- `public/robots.txt` tidak diubah. Mesin pencari harus bisa membuka halaman
  untuk membaca noindex.
- Yang ditandai hanya `/`. `/tamu` dan `/verifikasi` sudah selalu noindex.
  Halaman login tidak diubah; `nofollow` membuat mesin pencari tidak
  mengikutinya dari `/`.

## 9. HP, aksesibilitas, dan tanpa JavaScript

- Dirancang dari lebar 320 px, satu kolom. Tombol minimal 44 × 44 px, huruf isi
  16 px.
- **Tanpa JavaScript** semuanya tetap terbaca: menu HP memakai `<details>`, dan
  slide berupa deretan yang digeser dengan CSS.
- **Dengan JavaScript** ditambah putar otomatis tiap 7 detik, tombol Jeda dan
  Putar, tombol sebelum dan sesudah, dan titik penunjuk. Putaran berhenti saat
  slide disentuh, disorot, atau mendapat fokus keyboard, dan tidak pernah mulai
  sendiri bila perangkat meminta gerakan dikurangi.
- Foto slide wajib punya keterangan untuk pembaca layar. Ada satu `h1`, tautan
  "Langsung ke isi", dan `lang="id"`.
- Hanya foto slide pertama yang langsung dimuat; lainnya saat dibutuhkan.

**Kontras**, dihitung dengan rumus WCAG (batas teks biasa 4,5:1):

| Teks putih di atas | Rasio | Lolos |
|---|---|---|
| `#b91c1c` | 6,47:1 | ya |
| `#dc2626` | 4,83:1 | ya, tipis |
| `#ef4444` | 3,76:1 | tidak |
| foto putih polos dengan lapisan `#7f1d1d` 75% | 5,35:1 | ya |
| foto putih polos dengan lapisan `#7f1d1d` 60% | 3,61:1 | tidak |

Jadi teks di atas foto selalu memakai lapisan merah tua `#7f1d1d` minimal 75%;
merah yang lebih terang butuh lapisan lebih pekat (`#b91c1c` 75% hanya
4,24:1). Bila merah di desain tidak mencapai 4,5:1, warnanya digelapkan di
tempat yang berisi teks.

## 10. Kolom jebakan Buku Tamu (keputusan 10)

Kiriman yang mengisi `situs_web` disimpan lewat jalur yang sama dengan tamu
biasa, tetapi langsung bertanda sampah. Kolomnya sudah ada, jadi tanpa
migration.

- **Jawaban ke pengirim sama dengan tamu biasa** di semua keadaan. Berhasil:
  terima kasih. Isian kurang: pesan validasi. Formulir ditutup: pesan ditutup.
- **Log** ditulis ke Log Aktivitas dengan pelaku "Sistem" dan nomor tamu saja.
  Berkas log tidak cocok, karena produksi memakai `LOG_LEVEL=error` sehingga
  catatan biasa tidak tertulis.
- **Kiriman bersih sesudahnya tetap diterima.** Sidik kiriman jebakan dibedakan,
  supaya tamu yang terkena isi-otomatis lalu mengirim ulang tidak dianggap
  kiriman ganda.
- **Memulihkan** memakai aksi "Batalkan tanda sampah" yang sudah ada
  (`app/Filament/Support/TabelBukuTamu.php:145`).
- **Akibatnya, kiriman bot kini muncul di Daftar Tamu**, paling banyak 60 per 10
  menit per alamat. Karena itu ditambah satu saringan "Tanda: Tanpa sampah /
  Hanya sampah". Bawaannya tetap menampilkan semua, seperti sekarang. Saringan
  ini tambahan dari keputusan 10; coret bila tidak diinginkan.

## 11. Langkah

Setiap langkah satu commit, dengan test merah lebih dulu, lalu test terkait,
pint, dan phpstan. Angka baris adalah perkiraan, termasuk test.

**H1. Jebakan Buku Tamu** (kecil, 150 baris, tidak menunggu langkah lain)
- Berkas: `FormulirTamuController.php`, `BukuTamuService.php`,
  `TabelBukuTamu.php`, `FormulirTamuTest.php`, `BukuTamuPagesTest.php`,
  `docs/uji-manual-buku-tamu.md`.
- Test: tersimpan bertanda sampah dengan jawaban yang sama (mengganti test di
  `FormulirTamuTest.php:187`); log hanya nomor, tanpa pelaku dan isian;
  kiriman bersih yang sama tetap tersimpan; isian kurang dijawab pesan
  validasi; tidak masuk rekap sampai dipulihkan; saringan Tanda.

**H2. Pengaturan dan Service** (besar, 550 baris)
- Berkas: `PengaturanHalamanDepan.php`, settings migration,
  `app/Domains/HalamanDepan/Services/PengaturanHalamanDepanService.php`,
  `PeranDanIzinSeeder.php`, test Service.
- Test: nilai awal kosong; hak simpan per peran; setiap batas huruf tepat di
  batas dan lewat satu; judul wajib bila teks atau foto ada; syarat tanggal
  pendaftaran; tautan `javascript:`, `data:`, `ftp:`, dan tanpa skema ditolak;
  alamat peta palsu seperti `google.com.penipu.id` ditolak; pemilik sambutan
  hanya berganti bila teksnya diganti; isi log; simpan tanpa perubahan tidak
  mencatat.

**H3. Foto** (sedang, 350 baris)
- Berkas: `app/Domains/HalamanDepan/Services/FotoHalamanDepan.php`, Service H2,
  docblock `PemrosesFoto.php` (kini menyebut folder privat saja), test.
- Test: hasil JPEG paling besar 1280 px tanpa metadata; berkas bukan gambar
  ditolak di isian yang benar; gagal simpan tidak meninggalkan berkas dan foto
  lama tetap; ganti dan hapus menghapus berkas lama; path buatan (`../`, folder
  lain, slide lain) ditolak; keterangan foto wajib; foto kepala sekolah lama
  harus diganti atau dihapus saat sambutan baru disimpan.

**H4. Halaman `/admin/pengaturan-halaman-depan`** (sedang, 450 baris)
- Berkas: `app/Filament/Pages/KelolaHalamanDepan.php` (grup Pengaturan, urutan
  60), `config/filament-shield.php`, `NavigasiPanelTest.php`, test halaman.
- Test: akses per peran; galat menempel di isian yang benar; berkas asli tidak
  pernah ada di folder publik; isian Pengaturan Sekolah baca saja; peringatan
  kepala sekolah kosong atau berganti, pendaftaran sudah lewat, dan mesin
  pencari.

**H5. Statistik** (kecil, 200 baris)
- Berkas: `app/Domains/HalamanDepan/Services/StatistikSekolah.php`, test.
- Test: rumus dan pengecualian tiap angka; nol dibuang; kunjungan kedua tanpa
  hitungan; dihitung ulang sesudah satu jam; gagal berarti kosong.

**H6. Halaman `/` dasar** (besar, 650 baris, menunggu desain)
- Berkas: `routes/web.php`, `HalamanDepanController.php`,
  `app/Domains/HalamanDepan/Services/IsiHalamanDepan.php`,
  `resources/views/halaman-depan/` (kerangka, header, akses cepat, layanan,
  kontak), `config/simas.php`, `.env.example`, `HalamanAwalTest.php`,
  `FormulirTamuTest.php`.
- Test: 200 dengan tautan login; tetap 200 saat pengaturan atau database gagal;
  tanpa cookie sesi; setiap tautan `#…` punya sasaran; Buku Tamu terbuka dan
  ditutup; isian berisi skrip tampil sebagai tulisan; noindex menurut kunci;
  tanpa nama siswa.
- `FormulirTamuTest.php:170` dan `:300` memakai `/` sebagai permintaan penyela
  dalam sesi yang sama. Karena `/` menjadi tanpa sesi, keduanya dipindah ke
  `/admin/login` supaya tetap menguji hal yang sama.

**H7. Hero, sambutan, statistik, pendaftaran** (besar, 550 baris, menunggu desain)
- Berkas: view tiap bagian, `IsiHalamanDepan.php`, `HalamanAwalTest.php`.
- Test: nol, satu, dan empat slide; tanpa foto dan foto hilang; keterangan
  foto; sambutan tanpa kepala sekolah dan sesudah kepala sekolah diganti;
  statistik nol; pendaftaran tampil atau hilang bersamaan di empat tempat;
  statusnya sebelum, selama, dan sesudah.

**H8. Skrip slide dan uji manual** (kecil, 250 baris, menunggu desain)
- Berkas: `resources/views/halaman-depan/skrip-slide.blade.php`,
  `docs/uji-manual-halaman-depan.md`.
- **Tidak bisa test-dulu.** PHPUnit tidak menjalankan JavaScript browser.
  Penggantinya uji Edge tanpa layar dan uji manual: HP 320 dan 360 px,
  JavaScript dimatikan, gerakan dikurangi, keyboard saja, dan tombol Jeda.

**H9. Penutup** (kecil, 100 baris)
- Berkas: `docs/pemasangan.md`, `docs/pemasangan-hostinger.md`, `CLAUDE.md` bila
  diizinkan, perbaikan temuan tinjauan. Lalu paratest penuh sekali.

## 12. Urutan kerja, bentrok, dan yang dipotong

**Urutan yang disarankan:** tunggu `permohonan` masuk `main`, gabungkan `main`
ke `halaman-depan`, lalu mulai H2. Dengan urutan ini tidak ada bentrok. H1
boleh lebih dulu. Worktree ini belum punya `vendor` dan `.env`, dan database
ujinya sama dengan folder utama, jadi test tidak boleh berjalan bersamaan di
kedua folder.

Bila keduanya tetap dikerjakan bersamaan:

| Berkas | Diubah `permohonan` | Diubah rencana ini | Bentrok |
|---|---|---|---|
| `database/seeders/PeranDanIzinSeeder.php` | konstanta izin, akhir daftar operator, baris `foreach` panjang | tempat yang sama | pasti; simpan kedua tambahan |
| `CLAUDE.md` | lingkup, skorsing, permohonan, acuan paratest | lingkup, struktur, aturan baru | mungkin |
| `routes/web.php` | satu `use`, satu rute di tengah | satu `use`, baris 20 | kecil |
| `config/filament-shield.php` | satu `use`, satu resource | satu `use`, satu halaman | kecil |
| `tests/Feature/Filament/NavigasiPanelTest.php` | baris Presensi | baris Pengaturan | kecil |
| berkas Buku Tamu (H1) | tidak disentuh | H1 | tidak ada |

**Dipotong lebih dulu bila melebihi batas**, berurutan:
1. putar otomatis slide (H8); slide tetap bisa digeser;
2. foto slide pendaftaran; cukup panel merah;
3. penanda kepala sekolah pada sambutan (keputusan 4 di bagian 16); diganti
   peringatan di halaman pengaturan.

## 13. Sengaja tidak dibuat

- Prestasi, berita, dan galeri.
- Formulir SPMB dan unggah berkas pendaftar.
- Peta tertanam, tautan media sosial, dan kartu pratinjau saat dibagikan.
- Akun atau panel untuk siswa dan orang tua.
- Halaman pencarian dokumen; verifikasi tetap lewat pindai QR.
- Sakelar untuk mematikan halaman depan.
- Teks berformat (tebal, daftar) dan beberapa ukuran foto per layar.
- Pengalihan alamat aplikasi lama. Tautan lama ke berita atau galeri akan
  menjadi "tidak ditemukan" sesudah pindah.
- Perubahan `public/.htaccess`, `public/robots.txt`, dan `scripts/perbarui.sh`.

## 14. Usulan teks CLAUDE.md (menunggu izin)

- Lingkup, sesudah Buku Tamu: "dan Halaman Depan (beranda publik `/`, isinya
  dari Pengaturan Halaman Depan)".
- Struktur: `HalamanDepan` ditambahkan ke daftar domain. Domain sendiri
  diperlukan karena membaca People dan Academic, sedangkan Foundation dilarang
  punya ketergantungan baru ke sana.
- Aturan baru: "Halaman depan. Isinya hanya ditulis lewat
  PengaturanHalamanDepanService dan dibaca lewat IsiHalamanDepan; angkanya lewat
  StatistikSekolah. Tidak pernah menampilkan nama, foto, atau data siswa. Isian
  operator selalu teks biasa, tautan hanya http/https, dan foto selalu lewat
  PemrosesFoto ke folder halaman-depan di disk public. Rute / tanpa sesi dan
  tetap terbuka bila pengaturan belum ada."

## 15. Yang tidak diperiksa

- Server staging: apakah tautan `public/storage` sudah ada, dan apakah hosting
  menyimpan halaman di cache sendiri. Keduanya masuk uji manual di staging.
- Isi database dev. Tidak ada test, migration, atau perintah artisan yang
  dijalankan untuk menyusun rencana ini.
- Beranda aplikasi lama.

## 16. Keputusan yang perlu diambil

1. **Berkas desain.** Kirim `beranda-merah.html`, atau setujui usul layanan,
   akses cepat, dan statistik di bagian 4 dan 6. *Usul: kirim berkasnya sebelum
   H6; H1–H5 jalan dulu.*
2. **Penanda noindex di `.env`.** *Usul: `SIMAS_IZINKAN_MESIN_PENCARI`, bawaan
   menolak, diisi `true` di produksi saat pindah.*
3. **Izin mengubah CLAUDE.md** dan membuat folder `app/Domains/HalamanDepan`.
   *Usul: ya, dengan teks di bagian 14.*
4. **Sambutan saat kepala sekolah diganti.** Nama diambil dari Pengaturan
   Sekolah, jadi tanpa pencegahan, teks dan foto kepala sekolah lama tampil
   dengan nama yang baru. *Usul: sistem mencatat sambutan itu milik siapa, lalu
   menyembunyikannya sampai teksnya diganti dan foto lamanya diganti atau
   dihapus. Bila tidak disetujui, operator hanya diberi peringatan.*
