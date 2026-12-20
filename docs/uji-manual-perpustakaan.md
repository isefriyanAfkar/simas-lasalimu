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
3. Ulangi dengan jatuh tempo **8 hari atau lebih**: ditolak di kolom jatuh
   tempo dengan pesan bahasa Indonesia; tidak ada baris baru.
4. Pindai kartu siswa yang **sudah memegang judul itu**: ditolak.
5. Pindai kartu **PTK guru**: jatuh tempo bawaan akhir semester Genap tahun
   ajaran aktif. Hasil: tercatat sebagai pinjaman PTK.
6. Pindai kartu yang **dinonaktifkan** dan kartu siswa yang statusnya bukan
   aktif: ditolak dengan pesan kartu; tidak ada baris baru.
7. Pinjam judul yang stoknya habis: hanya peringatan stok, pinjaman tetap
   tercatat (aturan sekolah: stok tidak menolak).
8. Tidak ada kolom untuk memindai barcode buku (judul dipilih lewat
   pencarian).

### D2. Kamera QR di dialog Pinjam

Logika browsernya (scripts/uji-kamera-pinjam.ps1) sudah diuji otomatis di
Edge headless dengan kamera palsu; langkah ini menguji sambungan ke
Livewire yang asli, yang tidak tercakup skrip itu. Butuh alamat **https**
atau localhost (izin kamera), jadi di staging atau Herd dengan https.

1. Buka **Pinjam**, tekan **Pinjam**. Di bawah kolom Kartu ada tombol
   **Nyalakan kamera**; kolom Kartu tetap ada dan bisa diketik.
2. Nyalakan kamera, izinkan kamera. Hasil: gambar kamera tampil.
3. Arahkan ke **QR kartu siswa**. Hasil: kolom Kartu **terisi kode itu**
   (terlihat di kolom), fokus kembali ke kolom Kartu, **belum tercatat**
   apa pun sampai Catat ditekan.
4. Pilih judul, tekan **Catat**. Hasil: sama dengan langkah 1 bagian D
   (satu jalur validasi, termasuk penolakan kartu nonaktif).
5. Arahkan ke QR **lain**: isi kolom Kartu berganti.
6. Tekan **Matikan kamera**: gambar hilang, lampu kamera padam. Tutup
   dialog saat kamera menyala: lampu kamera padam.
7. Tolak izin kamera: muncul pesan, kolom Kartu tetap bisa diketik.
8. Pembaca RFID USB tetap bekerja di kolom Kartu, dengan atau tanpa kamera.

## E. Pinjam massal dan kembali massal

1. **Pinjam Massal**: pilih judul paket dan rombel. Hasil: semua siswa aktif
   rombel tampil **tercentang semua**. Hapus centang satu siswa, simpan.
   Hasil: pemberitahuan jumlah siswa yang dicatat; baris kelompok muncul
   dengan kolom Belum kembali = jumlah itu; jatuh tempo bawaan hari ini.
2. Isi **jatuh tempo** sampai akhir semester Genap: berhasil. Isi tanggal
   sesudahnya: ditolak.
3. Ulangi pinjam massal judul yang sama ke rombel yang sama: siswa yang
   sudah memegang dilewati dan disebut di pemberitahuan.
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
