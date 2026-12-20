# Uji manual perpustakaan (putaran 1)

PHPUnit sudah memeriksa aturan Service (stok dan buku hilang, pinjam
perorangan dan massal, jatuh tempo, kembali, kontrak tanggungan), hak akses
per peran, dan isi halaman. Yang tidak bisa diperiksa PHPUnit: tampilan layar
di HP dan laptop, perpindahan panel `/admin` dan `/guru` dalam satu sesi,
pembaca kartu RFID atau QR sungguhan, dan akun yang benar-benar masuk lewat
peramban. Jalankan daftar ini sebelum modul dipakai di staging.

Putaran 1 mencakup buku, e-book, pinjam perorangan, pinjam massal, kembali,
belum kembali, cek tanggungan, dan akses panel. Denda, rekap bulanan, dan PDF
(putaran 2) belum ada.

Bagian I memuat perilaku yang ditambahkan sesudah L11 (K2, K4, K5, K7, M1,
M2); bagian D2 menguji kamera QR (K8) dengan perangkat dan kartu sungguhan.

**Cara mengisi:** setiap langkah bernomor punya kalimat **Hasil** yang
diharapkan. Bila yang tampil berbeda, langkah itu **tidak dicentang**;
catat teks yang tampil apa adanya sebagai temuan. Teks dalam tanda kutip
pada bagian D2 dan I adalah pesan persis dari kode.

**Data rekaan:** `PerpustakaanContohSeeder` hanya mengisi judul buku dan
e-book berawalan "Contoh: " (mis. "Contoh: Matematika Paket Kelas X",
total 40; "Contoh: Fisika Paket Kelas XI", total 30; "Contoh: Buku Pegangan
Guru Matematika", total 3). Siswa, rombel, kartu, dan akun uji berasal dari
Prasyarat di bawah, bukan dari seeder.

## Prasyarat

1. Akun uji (semuanya punya akun yang bisa masuk), masing-masing di jendela
   samaran sendiri supaya sesinya tidak bercampur:
   - **petugas perpustakaan guru**: PTK guru aktif yang akan dipilih sebagai
     Petugas Perpustakaan;
   - **petugas perpustakaan tendik**: PTK tendik aktif (bukan guru) yang juga
     dipilih sebagai Petugas Perpustakaan;
   - **petugas persuratan**: PTK tendik aktif yang dipilih sebagai Petugas
     Persuratan (bukan Petugas Perpustakaan);
   - **operator**;
   - **kepala sekolah**: PTK yang dipilih di Pengaturan Sekolah;
   - **guru biasa** (bukan petugas), **tendik biasa** (bukan petugas), dan
     satu **siswa** berakun.
2. Tahun ajaran aktif dengan paling sedikit satu rombel berisi siswa aktif
   (sekitar 5 siswa cukup), dan semester Genap tercipta di tahun ajaran itu.
3. Kartu presensi: satu kartu aktif untuk satu siswa dan satu untuk satu PTK
   guru, untuk uji pindai (pembaca RFID atau QR yang bertindak seperti
   papan ketik, atau ketik kodenya sendiri di kolom kartu).

## A. Persiapan database dev

Langkah ini dijalankan Riyan sendiri; pelaksana tidak pernah menjalankan
`migrate` atau seeder di database dev.

1. Cadangkan database dev lebih dulu (kata sandi diketik saat diminta,
   jangan ditulis di perintah):

   ```bash
   mkdir -p /d/backup
   mysqldump -u root -p --single-transaction --routines --triggers <nama_database> > /d/backup/dev-sebelum-perpustakaan.sql
   ```

   Hasil: file tidak kosong dan baris terakhirnya `-- Dump completed on ...`.
   Jangan lanjut bila file kosong.
2. Periksa daftar yang menunggu (hanya baca):
   `php artisan migrate:status --pending`. Harus tepat lima baris, urut:
   1. `2026_12_20_100000_create_pengaturan_perpustakaan` (settings migration
      di `database/settings`; dijalankan perintah `migrate` yang sama oleh
      spatie/laravel-settings);
   2. `2026_12_20_110000_create_buku_table`;
   3. `2026_12_20_110100_create_kelompok_pinjaman_table`;
   4. `2026_12_20_110200_create_pinjaman_table`;
   5. `2026_12_20_120000_create_ebook_table`.

   Bila daftar berbeda, berhenti dan periksa dulu. Lalu jalankan
   `php artisan migrate`. Hasil: kelima baris berjalan tanpa galat.
3. Jalankan seeder izin **sesudah migrate**:
   `php artisan db:seed --class=PeranDanIzinSeeder`. Operator mendapat izin
   halaman Pengaturan Perpustakaan (`Update:PengaturanPerpustakaan`). Tanpa
   seeder ini menu itu tidak muncul untuk operator, hanya untuk super admin.
   Di staging dan produksi `scripts/perbarui.sh` menjalankannya sendiri.
4. Isi data rekaan untuk mencoba (hanya dev, tidak pernah di staging atau
   produksi dan tidak dipanggil `scripts/perbarui.sh`):
   `php artisan db:seed --class=PerpustakaanContohSeeder`. Hasil: 8 judul
   dan 3 e-book berawalan "Contoh: ". Jalankan sekali lagi: tidak ada baris
   ganda dan perubahan total yang sudah dibuat petugas tidak tertimpa.

> **Penting untuk seluruh uji hak akses:** uji WAJIB dilakukan dengan masuk
> sebagai peran yang diuji, bukan super admin. Super admin melewati semua
> pemeriksaan izin (Gate::before), jadi menu yang hilang untuk operator atau
> guru tidak akan kelihatan bila hanya diuji dengan super admin.

## B. Petugas Perpustakaan dan akses panel

1. Masuk sebagai **operator**. Sebelum ada petugas, dasbor `/admin` menampilkan
   peringatan "belum ada Petugas Perpustakaan".
2. Buka **Perpustakaan, Pengaturan Perpustakaan**. Pilih dua PTK (guru dan
   tendik) di **Petugas Perpustakaan** dan simpan. Periksa **Batas hari
   pinjam siswa** (bawaan 7). Hasil: peringatan di dasbor hilang.
3. Masuk sebagai **petugas perpustakaan tendik** di jendela samaran. Hasil:
   `/guru` terbuka; menu hanya dasbor dan grup **Perpustakaan** (Daftar Buku,
   Daftar E-book, Pinjam, Pinjam Massal, Belum Kembali, Cek Tanggungan),
   tanpa halaman guru lain dan tanpa halaman Persuratan.
4. Masuk sebagai **petugas perpustakaan guru**. Hasil: menu guru biasa
   tetap ada, ditambah grup Perpustakaan.
5. Masuk sebagai **petugas persuratan** (bukan petugas perpustakaan). Buka
   `/guru/daftar-buku`, `/guru/pinjam`, `/guru/pinjam-massal`,
   `/guru/belum-kembali`, dan `/guru/cek-tanggungan`. Hasil: semuanya 403 dan
   tidak ada grup Perpustakaan di menu. Sebaliknya, petugas perpustakaan
   tendik membuka halaman Persuratan: 403.
6. Masuk sebagai **guru biasa** dan **tendik biasa**: tidak ada menu atau
   akses perpustakaan. Tendik biasa tetap ditolak di `/guru`. **Siswa** tidak
   melihat apa pun.
7. Dasbor `/guru` (Hari Ini) petugas perpustakaan tendik hanya memuat jam
   mengajar yang kosong; tidak ada blok atau tautan modul Persuratan. Hal yang
   sama berlaku untuk dasbor petugas persuratan terhadap modul Perpustakaan.
8. Di Pengaturan Perpustakaan, kosongkan petugas yang sedang masuk di
   jendela lain, lalu muat ulang halaman di jendela itu. Hasil: akses hilang
   pada permintaan berikutnya, tanpa keluar lalu masuk lagi.

## C. Buku dan e-book

Masuk sebagai petugas perpustakaan.

1. **Daftar Buku**: 8 judul rekaan tampil dengan kolom total, dipinjam,
   hilang, dan tersedia. Tambah buku baru (jenis Paket siswa, total 30) dan
   ubah keterangannya. Hasil: baris baru, stok tersedia 30.
2. **Catat ulang total** buku baru menjadi 25. Hasil: total 25 dan tersedia 25.
3. **Nonaktifkan** sebuah buku. Hasil: tidak muncul di pencarian judul pada
   halaman Pinjam dan Pinjam Massal. **Aktifkan** lagi.
4. **Hapus** sebuah buku yang belum pernah dipinjam: berhasil. Coba hapus
   buku yang pernah dipinjam (setelah bagian D): ditolak dengan pesan yang
   menyebut pemakainya.
5. **Daftar E-book**: tambah tautan `https://contoh.test/ebook/uji`. Hasil:
   tersimpan. Tautan tanpa `http://` atau `https://` ditolak. Nonaktifkan,
   aktifkan, dan hapus berfungsi.

## D. Pinjam perorangan

1. **Pinjam**: pindai kartu siswa, cari judul paket, simpan. Hasil:
   pemberitahuan nama dan jatuh tempo; jatuh tempo otomatis **7 hari**
   sesudah hari ini; baris muncul di tabel pinjaman hari ini.
2. Ulangi dengan **jatuh tempo lebih pendek** (mis. 3 hari): berhasil.
3. Ulangi dengan jatuh tempo **8 hari atau lebih**. Hasil: ditolak di kolom
   jatuh tempo dengan pesan bahasa Indonesia yang menyebut batas hari
   siswa; tidak ada baris baru.
4. Pindai kartu siswa yang **sudah memegang judul itu**. Hasil: ditolak di
   kolom Kartu atau pemberitahuan dengan pesan `Peminjam ini masih memegang
   "<judul>". Catat kembali dulu sebelum meminjam judul yang sama.`; tidak
   ada baris baru.
5. Pindai kartu **PTK guru**: jatuh tempo bawaan akhir semester Genap tahun
   ajaran aktif. Hasil: tercatat sebagai pinjaman PTK.
6. Pindai kartu yang **dinonaktifkan** dan kartu siswa yang statusnya bukan
   aktif: ditolak dengan pesan kartu; tidak ada baris baru.
7. Pinjam judul yang stoknya habis: hanya peringatan stok, pinjaman tetap
   tercatat (aturan sekolah: stok tidak menolak).
8. Tidak ada kolom untuk memindai barcode buku (judul dipilih lewat
   pencarian).

### D2. Kamera QR di dialog Pinjam (K8)

Logika browsernya (scripts/uji-kamera-pinjam.ps1) sudah diuji otomatis di
Edge headless dengan kamera palsu; langkah ini menguji sambungan ke
Livewire yang asli, yang tidak tercakup skrip itu.

**Perangkat dan kartu:** pakai **perangkat yang sebenarnya dipakai di meja
perpustakaan** (komputer, HP, atau tablet beserta peramban dan kameranya)
dan **kartu presensi FISIK** satu siswa (kartu bercetak QR) yang akunnya
aktif dan punya rombel di tahun ajaran aktif. Bukan layar monitor atau
gambar kartu. Butuh alamat **https** (izin kamera), jadi di staging atau
alamat dev ber-https. Masuk sebagai **petugas perpustakaan**. Judul:
"Contoh: Matematika Paket Kelas X".

1. Buka **Pinjam**, tekan **Pinjam**. Hasil: dialog "Catat pinjaman"
   memuat kolom **Kartu (pindai)**, tombol **Nyalakan kamera** di
   bawahnya, lalu kolom Judul buku dan Jatuh tempo; kolom Kartu bisa
   diketik.
2. Tekan **Nyalakan kamera**, izinkan kamera bila diminta. Hasil: gambar
   kamera tampil; tombol berubah menjadi **Matikan kamera**; bila perangkat
   punya lebih dari satu kamera, muncul pilihan kamera.
3. Arahkan **kartu fisik** ke kamera. Hasil: kolom **Kartu (pindai)**
   **terisi kode kartu itu di layar** (teks terlihat di kolom), kursor
   kembali ke kolom Kartu, dan belum ada pinjaman baru di tabel "Pinjaman
   hari ini" (kamera tidak mencatat sendiri).
4. Pilih judul "Contoh: Matematika Paket Kelas X", tekan **Catat**. Hasil:
   dialog tertutup, pemberitahuan `Pinjaman dicatat` dengan nama siswa dan
   jatuh tempo 7 hari dari hari ini, satu baris baru di "Pinjaman hari
   ini". Hasilnya sama dengan mengetik kode itu sendiri (bagian D langkah 1).
5. Buka dialog Pinjam lagi, nyalakan kamera, arahkan kartu **siswa yang
   sama** lagi, pilih judul yang sama, Catat. Hasil: ditolak dengan pesan
   bagian D langkah 4 (jalur validasi yang sama); tidak ada baris baru.
6. Arahkan **kartu lain** (siswa kedua) ke kamera saat kolom Kartu masih
   berisi kode pertama. Hasil: isi kolom Kartu **berganti** ke kode kedua.
7. Tekan **Matikan kamera**. Hasil: gambar hilang, lampu kamera padam,
   tombol kembali **Nyalakan kamera**. Nyalakan lagi lalu **tutup dialog**
   (Batal): lampu kamera padam.
8. **Langkah gagal, izin ditolak:** nyalakan kamera lalu tolak izin (atau
   cabut izin kamera situs di pengaturan peramban dan muat ulang). Hasil:
   pesan `Izin kamera ditolak. Izinkan kamera untuk situs ini di
   pengaturan browser, lalu tekan Nyalakan kamera lagi. Kartu dan pemindai
   tetap bisa dipakai.`; kamera tetap mati; **kolom Kartu tetap bisa
   diketik**: ketik kode kartu, pilih judul, Catat berhasil seperti bagian
   D langkah 1. Kembalikan izin kamera sesudahnya.
9. Pembaca RFID USB (bila meja punya) tetap mengisi kolom Kartu, dengan
   kamera menyala maupun mati. Hasil: kode terketik di kolom dan Catat
   berhasil. Bila meja tidak punya pembaca, tulis "tidak ada perangkat"
   dan langkah ini tidak dicentang.

## E. Pinjam massal dan kembali massal

1. **Pinjam Massal**: pilih judul paket dan rombel. Hasil: semua siswa aktif
   rombel tampil **tercentang semua**. Hapus centang satu siswa, simpan.
   Hasil: pemberitahuan jumlah siswa yang dicatat; baris kelompok muncul
   dengan kolom Belum kembali = jumlah itu; jatuh tempo bawaan hari ini.
2. Isi **jatuh tempo** sampai akhir semester Genap. Hasil: berhasil. Isi
   tanggal sesudahnya. Hasil: ditolak di kolom jatuh tempo dengan pesan
   `Jatuh tempo paling lama akhir semester Genap (<tanggal>).`; tidak ada
   kelompok baru.
3. Ulangi pinjam massal judul yang sama ke rombel yang sama (dengan
   kelompok pertama belum dikembalikan semua). Hasil: ditolak di kolom
   rombel dengan pesan `Rombel <nama> masih punya pinjam massal "<judul>"
   yang belum dikembalikan semua. Kembalikan dulu atau tandai
   pengecualiannya.` Lalu pinjamkan satu judul lain secara perorangan ke
   siswa X (bagian D), dan pinjam massal judul itu ke rombel X yang belum
   punya kelompok untuk judul itu. Hasil: X dilewati dan disebut di
   pemberitahuan `Dilewati karena sudah memegang judul ini: <nama X>.`
4. Aksi **Kembalikan** pada kelompok: centang satu siswa sebagai
   **pengecualian**. Hasil: sisanya kembali, yang dicentang tetap dipinjam
   (kolom Belum kembali = 1).
5. Pindahkan siswa pengecualian itu ke rombel lain (Penempatan Rombel).
   Hasil: pinjamannya tetap tercatat di rombel lama pada halaman Belum
   Kembali.

## F. Belum kembali, kembali, rusak, hilang, batal

1. **Belum Kembali**: semua pinjaman Dipinjam tampil, siswa dan PTK, dari
   semua tahun ajaran. Saring per rombel, tahun ajaran, jenis, dan "hanya
   yang lewat jatuh tempo". Jatuh tempo yang terlewat berwarna merah.
2. **Kembali** satu pinjaman: hilang dari daftar, stok tersedia naik.
3. **Kembali rusak**: hilang dari daftar dengan kondisi rusak; stok naik.
4. **Hilang** (ada konfirmasi): hilang dari daftar; **tersedia turun** dan
   kolom hilang di Daftar Buku naik.
5. Di Daftar Buku, **Catat ulang total** buku itu (mis. dari hitungan fisik
   baru). Hasil: hilang yang dicatat sebelum pencatatan ulang **tidak
   dipotong lagi** dari tersedia; hilang yang dicatat sesudahnya tetap
   memotong.
6. Beralih ke **Lihat yang dikembalikan hari ini**: pinjaman yang ditutup hari
   ini tampil dengan aksi **Batal kembali**. Hasil: status kembali ke
   Dipinjam. Pinjaman yang dikembalikan **kemarin** tidak punya aksi itu.
7. Pinjaman yang berstatus Hilang tidak bisa dibatalkan dan tidak punya
   aksi kembali.
8. Ganti tahun ajaran aktif (di dev dengan dua tahun ajaran): pinjaman tahun
   ajaran lama **tetap tampil** di Belum Kembali dengan rombel lamanya.

## G. Cek tanggungan dan ubah status

1. **Cek Tanggungan**, pindai kartu siswa yang masih meminjam: tampil
   pinjamannya saja dengan ringkasan "N buku belum dikembalikan: ...
   (jatuh tempo ...)". Siswa tanpa pinjaman: "Tidak ada tanggungan
   perpustakaan."
2. Cari lewat **nama** seorang siswa yang sudah **Lulus** dan masih punya
   pinjaman: tampil. Kartu siswa yang sudah keluar tidak bisa dipindai (kartu
   dilepas saat status berubah), jadi nama adalah satu-satunya cara.
3. Masuk sebagai **operator**. Buka **Siswa**, aksi **Ubah status** pada siswa
   yang masih meminjam. Hasil: modal menampilkan "Perhatian: N buku belum
   dikembalikan ..." dan "Pinjaman tidak ikut berubah". Pilih **Lulus**,
   isi tanggal dan keterangan, simpan. Hasil: **berhasil** (peringatan tidak
   menghalangi); pinjaman tetap Dipinjam dan masih ada di Belum Kembali.
4. Ulangi untuk **PTK** yang meminjam (Ubah status ke Pensiun atau Mutasi).
   Siswa atau PTK tanpa pinjaman: modal tanpa kalimat Perhatian.
5. Aktifkan kembali siswa tadi: pinjamannya tidak berubah.

## H. Hak akses ringkas (login per peran)

| Peran | Halaman perpustakaan di /guru | Pengaturan Perpustakaan di /admin |
|---|---|---|
| Petugas perpustakaan (guru atau tendik) | semua | tidak, kecuali juga operator |
| Operator | tidak | ya |
| Kepala sekolah | tidak | tidak |
| Petugas persuratan | 403 | tidak |
| Guru atau tendik biasa, siswa | 403 atau tidak ada menu | tidak |

Catat setiap baris yang berbeda dari tabel ini sebagai temuan.

## I. Perilaku yang ditambahkan sesudah L11

Siswa dan rombel di bagian ini berasal dari Prasyarat 2: sebut **Siswa A,
B, dan C** (tiga siswa aktif dalam satu rombel tahun ajaran aktif,
**Rombel contoh**, masing-masing dengan kartu presensi aktif) dan **Siswa
D** (siswa aktif yang **belum ditempatkan** di rombel mana pun pada tahun
ajaran aktif; dipakai bagian I1). Judul dari
`PerpustakaanContohSeeder`: "Contoh: Matematika Paket Kelas X",
"Contoh: Bahasa Indonesia Paket Kelas X", "Contoh: Fisika Paket Kelas XI",
dan "Contoh: Buku Pegangan Guru Matematika". Setiap peran di jendela
samaran sendiri (petugas perpustakaan, operator).

### I1. Hapus rombel yang dirujuk pinjaman (K2)

1. **Operator**: menu **Rombel**, buat rombel baru di tahun ajaran aktif
   dengan tingkat X dan penanda "UJI" (nama tampil "X-UJI"). Hasil: rombel
   X-UJI tampil di daftar.
2. **Operator**: menu **Siswa**, aksi **Tempatkan** pada Siswa D ke rombel
   X-UJI. Hasil: Siswa D tercatat di X-UJI.
3. **Petugas perpustakaan**: **Pinjam Massal**, judul "Contoh: Fisika Paket
   Kelas XI", rombel X-UJI, Siswa D tercentang, Simpan. Hasil:
   pemberitahuan `1 siswa dicatat meminjam`; satu baris kelompok dengan
   kolom Siswa 1.
4. **Operator**: pada Siswa D pilih **Hapus penempatan** dan konfirmasi.
   Hasil: Siswa D tidak lagi di X-UJI (supaya hapus rombel tidak berhenti
   di pemeriksaan siswa).
5. **Operator**: menu **Rombel**, baris X-UJI, aksi **Hapus**, konfirmasi.
   Hasil: **pemberitahuan merah** (bukan halaman galat dan tidak ada teks
   SQL) berisi `Rombel X-UJI sudah dipakai oleh 1 pinjaman perpustakaan dan
   1 kelompok pinjam massal dan tidak bisa dihapus.` Rombel X-UJI masih ada
   di daftar.
6. Pembersihan: petugas **Kembalikan** kelompok itu. Rombel X-UJI tidak
   bisa dihapus lagi (pinjaman tidak pernah dihapus); biarkan sebagai
   rombel uji di dev.

### I2. Hapus tahun ajaran yang dirujuk pinjaman PTK (K2)

Mengubah tahun ajaran aktif di dev; lakukan paling akhir dan kembalikan di
langkah 6. Satu-satunya cara memakai tahun ajaran tanpa rombel adalah
pinjaman **PTK** (siswa butuh rombel). Hasil kasus ini juga dijaga test
PHPUnit `PemakaianPerpustakaanTest`.

1. **Operator**: menu **Tahun Ajaran**, buat tahun ajaran "2027/2028"
   (mis. 2027-07-12 sampai 2028-06-24; tanggal tidak boleh bertumpang
   tindih dengan tahun ajaran lain) tanpa rombel apa pun. Hasil: tahun
   ajaran tersimpan.
2. Aksi **Aktifkan** pada 2027/2028, konfirmasi. Hasil: pemberitahuan
   `Tahun ajaran 2027/2028 diaktifkan`.
3. **Petugas perpustakaan**: **Pinjam**, pindai kartu **PTK guru**, judul
   "Contoh: Buku Pegangan Guru Matematika", Catat. Hasil: pemberitahuan
   `Pinjaman dicatat`. Bila yang tampil `Semester Genap tahun ajaran aktif
   belum ada...` atau `...sudah berakhir (...)`, kasus ini tidak bisa
   dibuat di tanggal ini: tulis "dilewati", jangan dicentang, dan lanjut
   ke langkah 6.
4. **Operator**: aktifkan kembali tahun ajaran **2026/2027** (aksi
   **Aktifkan**).
5. **Operator**: baris 2027/2028, aksi **Hapus**, konfirmasi. Hasil:
   pemberitahuan merah `Tahun ajaran 2027/2028 sudah dipakai oleh 1
   pinjaman perpustakaan dan tidak bisa dihapus.` (bukan galat database).
   Tahun ajaran masih ada.
6. Pembersihan: pastikan **2026/2027 aktif**; petugas mengembalikan
   pinjaman PTK itu di **Belum Kembali**. Tahun ajaran 2027/2028 tetap ada
   (tidak bisa dihapus lagi).

### I3. Batal kembali ditolak bila judul yang sama dipegang lagi (K4)

Perorangan, masuk sebagai **petugas perpustakaan**:

1. **Pinjam**: kartu Siswa A, judul "Contoh: Bahasa Indonesia Paket Kelas
   X", Catat. Hasil: `Pinjaman dicatat`.
2. **Belum Kembali**: aksi **Kembali** pada baris itu. Hasil: baris
   hilang dari daftar.
3. **Pinjam** lagi kartu Siswa A, judul yang sama. Hasil: berhasil,
   pinjaman kedua berstatus Dipinjam.
4. **Belum Kembali**, **Lihat yang dikembalikan hari ini**, pada
   pinjaman pertama Siswa A aksi **Batal kembali**, konfirmasi. Hasil:
   pemberitahuan merah `<nama Siswa A> masih memegang pinjaman "Contoh:
   Bahasa Indonesia Paket Kelas X" yang belum dikembalikan; pengembalian
   ini tidak bisa dibatalkan. Kembalikan pinjaman yang baru lebih dulu
   bila perlu.` Pinjaman pertama tetap berstatus dikembalikan.
5. **Lihat yang belum kembali**, **Kembali** pada pinjaman kedua, lalu
   **Lihat yang dikembalikan hari ini** dan **Batal kembali** pada
   pinjaman pertama. Hasil: `Pengembalian dibatalkan`; pinjaman pertama
   kembali Dipinjam. Kembalikan lagi sebagai pembersihan.

Massal, masih sebagai petugas perpustakaan:

6. **Pinjam Massal**: judul "Contoh: Matematika Paket Kelas X", Rombel
   contoh, semua tercentang, Simpan. Hasil: `3 siswa dicatat meminjam`
   (Siswa A, B, C).
7. Aksi **Kembalikan** pada kelompok itu tanpa pengecualian. Hasil:
   `3 pinjaman dikembalikan`.
8. **Pinjam Massal** lagi dengan judul dan rombel yang sama. Hasil:
   berhasil (kelompok pertama sudah tidak punya pinjaman Dipinjam);
   kelompok kedua dengan 3 siswa.
9. **Belum Kembali**, **Lihat yang dikembalikan hari ini**, pada
   pinjaman Siswa B dari kelompok pertama aksi **Batal kembali**. Hasil:
   pemberitahuan merah `<nama Siswa B> masih memegang pinjaman "Contoh:
   Matematika Paket Kelas X" yang belum dikembalikan; pengembalian ini
   tidak bisa dibatalkan. Kembalikan pinjaman yang baru lebih dulu bila
   perlu.` Tidak ada perubahan status.
10. Pembersihan: **Kembalikan** kelompok kedua.

### I4. Pinjam massal melewati siswa yang tidak boleh meminjam (K5)

Aturannya sama dengan pinjam perorangan: siswa yang statusnya bukan Aktif
atau akunnya nonaktif ditolak dengan alasan `Siswa tidak berstatus
aktif.`. Pada pinjam massal siswa itu **dilewati**, kelompok tetap
dibuat untuk yang lain, dan nama beserta alasannya disebut. Daftar
centang hanya memuat siswa berstatus Aktif, jadi kasus yang bisa dicoba
dari layar adalah siswa **berstatus Aktif tetapi akunnya nonaktif**.

1. **Operator**: menu **Kelola Pengguna**, ganti saringan ke **Siswa**,
   baris **Siswa C**, aksi **Nonaktifkan**, konfirmasi. Hasil:
   pemberitahuan `Pengguna dinonaktifkan`. (Bila ditolak, catat pesannya;
   langkah 2 sampai 4 tidak bisa dijalankan.)
2. **Petugas perpustakaan**: **Pinjam Massal**, judul "Contoh: Fisika
   Paket Kelas XI", Rombel contoh. Hasil: Siswa A, B, dan C tampil
   **tercentang semua** (Siswa C masih berstatus Aktif). Simpan. Hasil:
   pemberitahuan sukses berjudul `2 siswa dicatat meminjam` dengan isi
   `Tidak dipinjami: <nama Siswa C> (Siswa tidak berstatus aktif.).`;
   baris kelompok baru dengan kolom Siswa 2; tidak ada pinjaman Siswa C.
3. Aksi **Kembalikan** pada kelompok langkah 2 (tanpa pengecualian;
   hasil `2 pinjaman dikembalikan`), supaya rombel tidak ditolak sebagai
   klik ganda. Lalu **Pinjam Massal** lagi dengan judul dan rombel yang
   sama, **hanya Siswa C** tercentang (hapus centang A dan B). Hasil:
   ditolak di kolom **Siswa** dengan pesan `Tidak ada siswa yang
   bisa dipinjami. Ditolak: <nama Siswa C> (Siswa tidak berstatus
   aktif.).`; **tidak ada kelompok baru** di tabel.
4. Pembersihan: **Operator**, **Kelola Pengguna**, saringan Siswa, baris
   Siswa C, aksi **Aktifkan**, konfirmasi. Hasil: `Pengguna diaktifkan`.
   Ulangi langkah 2 dengan hanya Siswa C: `1 siswa dicatat meminjam`
   tanpa baris "Tidak dipinjami"; **Kembalikan** kelompok itu.

### I5. Peringatan bila satu-satunya petugas akunnya nonaktif (K7 dan M2)

Masuk sebagai **operator**. Peringatan tampil di dasbor `/admin`.

Perpustakaan (K7):

1. **Pengaturan Perpustakaan**: pilih **hanya satu** Petugas Perpustakaan
   (petugas perpustakaan tendik), simpan. Hasil: dasbor **tidak**
   menampilkan peringatan petugas perpustakaan.
2. **Kelola Pengguna**, cari akun tendik itu, aksi **Nonaktifkan**,
   konfirmasi. Hasil: `Pengguna dinonaktifkan`.
3. Muat ulang dasbor `/admin`. Hasil: peringatan `Belum ada Petugas
   Perpustakaan yang aktif, sehingga buku belum bisa dikelola dan belum
   ada yang bisa meminjamkan. Pilih petugas di Pengaturan Perpustakaan.`
   tampil.
4. Pulihkan: **Kelola Pengguna**, akun tendik tadi, aksi **Aktifkan**,
   konfirmasi. Hasil: `Pengguna diaktifkan`; muat ulang dasbor:
   peringatan hilang.

Persuratan (M2):

5. **Pengaturan Sekolah**: pilih **hanya satu** Petugas Persuratan (PTK
   tendik), simpan. Hasil: dasbor tanpa peringatan petugas persuratan.
6. **Kelola Pengguna**, akun PTK itu, **Nonaktifkan**. Muat ulang dasbor.
   Hasil: peringatan `Belum ada Petugas Persuratan yang aktif, sehingga
   surat keluar belum bisa disusun dan surat masuk belum bisa dicatat.
   Pilih petugas di Pengaturan Sekolah.` tampil.
7. Pulihkan: **Aktifkan** akun itu. Hasil: peringatan hilang pada muat
   ulang berikutnya. Kembalikan pilihan petugas di kedua pengaturan sesuai
   kebutuhan uji lain.

### I6. Batas tahun terbit buku (M1)

Masuk sebagai **petugas perpustakaan**, **Daftar Buku**, aksi tambah buku
(judul "Contoh: Uji Tahun Terbit", jenis bebas, total 1). "Tahun depan"
adalah tahun sekarang ditambah satu; contoh ini untuk tahun sekarang 2026.

1. Isi **Tahun terbit** 2027 (tahun depan), simpan. Hasil: buku tersimpan.
2. Tambah lagi dengan Tahun terbit **2028** (tahun depan + 1). Hasil:
   ditolak di kolom tahun terbit dengan pesan `Tahun terbit tidak boleh
   lebih dari tahun depan.`; tidak ada baris baru.
3. Tambah dengan Tahun terbit **999**. Hasil: ditolak dengan pesan `Tahun
   terbit tidak masuk akal.`
4. Pembersihan: **Hapus** buku "Contoh: Uji Tahun Terbit" (belum pernah
   dipinjam). Hasil: buku hilang dari daftar.
