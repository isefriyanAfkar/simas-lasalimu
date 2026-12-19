# Uji manual persuratan

PHPUnit sudah memeriksa aturan Service (penomoran, penghitung, kode surat,
penguncian status, surat masuk), hak akses per peran, isi templat PDF, dan
rute pindaian berizin. Yang tidak bisa diperiksa PHPUnit: tampilan layar di
HP dan laptop, perpindahan antara panel `/admin` dan `/guru` dalam satu sesi,
tampilan PDF di kertas, QR yang dipindai HP asli, unggahan berkas besar lewat
peramban, dan batas PHP di server sungguhan. Jalankan daftar ini sebelum
Persuratan dipakai di staging, dan setiap kali templat
`resources/views/cetak/surat-keluar.blade.php`, kop surat
(`resources/views/cetak/bagian/kop-surat*`), atau layar Persuratan diubah.

Daftar ini memakai alur persetujuan dokumen yang sama dengan
[uji-manual-verifikasi-dokumen.md](uji-manual-verifikasi-dokumen.md);
prasyarat APP_URL untuk QR (bagian prasyarat dokumen itu) berlaku juga di sini.

## Prasyarat

1. `APP_URL` di `.env` berisi alamat https yang bisa dibuka dari HP (bukan
   `localhost` atau `127.0.0.1`), supaya QR bisa dipindai. Untuk uji di
   laptop, HP dan laptop satu jaringan dan APP_URL memakai alamat laptop.
2. Akun uji (semuanya punya akun yang bisa masuk):
   - **super admin**;
   - **operator** yang ditautkan ke satu PTK (guru atau tendik), akan
     dipilih sebagai Petugas Persuratan;
   - **kepala sekolah**: PTK aktif bergelar yang dipilih di Pengaturan
     Sekolah, punya akun guru;
   - **guru biasa** (bukan petugas, bukan kepala sekolah);
   - **tendik biasa** (PTK tendik berakun, bukan petugas).
3. Pengaturan Sekolah: nama sekolah, kepala sekolah, **Tempat tanda
   tangan**, dan **Baris kop instansi** terisi (surat ditolak ajukan bila
   tempat tanda tangan kosong).
4. Siapkan dua berkas pindaian: satu sekitar 4 MB (PDF atau JPG) dan satu
   di atas 5 MB (mis. 6 MB), serta satu berkas bertipe lain (mis. `.docx`
   atau `.txt`).
5. HP asli dengan aplikasi kamera bawaan, untuk memindai QR.
6. **Sebelum menguji unggah** (bagian J), cek batas PHP web di laptop DAN di
   staging Hostinger (PHP 8.4), lewat halaman **Kesehatan Server**:
   **upload_max_filesize** minimal `16M` dan **post_max_size** minimal
   `20M`. Bila lebih kecil, naikkan dulu (di laptop lewat `php.ini` PHP web
   yang dipakai server lokal, lalu mulai ulang; di staging lewat hPanel,
   Advanced, PHP Configuration, PHP Options), baru uji unggah. Batas PHP
   baris perintah bisa berbeda dari PHP web, jadi jangan membaca nilainya
   dari `php -i`.
7. **Cadangkan database dev sebelum `php artisan migrate`** (bagian A langkah
   1). Jangan menjalankan migrate bila file cadangan belum ada dan tidak
   kosong.

## A. Persiapan database dev

Langkah ini dijalankan Riyan sendiri; pelaksana tidak pernah menjalankan
`migrate` di database dev.

1. Cadangkan database dev lebih dulu (kata sandi diketik saat diminta,
   jangan ditulis di perintah):

   ```bash
   mkdir -p /d/backup
   mysqldump -u root -p --single-transaction --routines --triggers <nama_database> > /d/backup/dev-sebelum-persuratan.sql
   ```

   Hasil: file `/d/backup/dev-sebelum-persuratan.sql` tidak kosong dan
   baris terakhirnya `-- Dump completed on ...`. Bila di laptop dipakai
   `mariadb-dump`, perintahnya sama. Jangan lanjut bila file kosong.
2. Sebelum migrate, periksa daftar yang menunggu (hanya baca):
   `php artisan migrate:status --pending`. Di database dev ini harus tepat
   enam baris, urut:
   1. `2026_12_19_100000_tambah_petugas_persuratan_ke_pengaturan_sekolah`
      (settings migration di folder `database/settings`; tercatat di daftar
      yang sama dan dijalankan perintah `migrate` yang sama oleh
      spatie/laravel-settings);
   2. `2026_12_19_154458_create_kode_surat_table`;
   3. `2026_12_19_161116_create_penghitung_nomor_surat_table`;
   4. `2026_12_19_161117_create_surat_keluar_table`;
   5. `2026_12_19_195456_create_surat_masuk_table`;
   6. `2026_12_19_214812_tambah_disalin_dari_id_ke_surat_keluar_table`
      (kolom `disalin_dari_id` di `surat_keluar`, asal "Salin ke draf
      baru").

   Migration dokumen resmi (`create_dokumen_resmi_table`,
   `create_persetujuan_dokumen_table`) sudah berjalan di database dev ini
   dan tidak ada di daftar. Di database lain yang belum pernah menjalankannya
   keduanya ikut menunggu, jadi daftarnya lebih panjang dua baris. Bila
   daftar berbeda dari ini, berhenti dan periksa dulu.
   Lalu jalankan `php artisan migrate`. Hasil: keenam baris itu berjalan
   tanpa galat, dan `php artisan migrate:status --pending` sesudahnya
   kosong ("Nothing to migrate" atau tanpa baris Pending).
3. Jalankan kedua seeder berikut, **sesudah migrate** (migration hanya
   membuat tabel; izin dan kode awal datang dari seeder):
   - `php artisan db:seed --class=PeranDanIzinSeeder`: memberi **operator**
     izin Daftar Kode Surat (`ViewAny/View/Create/Update/Delete:KodeSurat`).
     Tanpa seeder ini menu **Daftar Kode Surat** tidak muncul untuk
     operator, hanya untuk super admin (yang melewati pemeriksaan izin).
   - `php artisan db:seed --class=KodeSuratSeeder`: satu kode surat `421.3`
     dengan nama sementara "Nama klasifikasi belum diisi (ubah lewat Daftar
     Kode Surat)".

   Jalankan keduanya sekali lagi: tidak ada izin atau kode ganda, tidak ada
   galat, dan nama yang sudah diubah operator tidak tertimpa. Di staging dan
   produksi langkah ini tidak perlu dilakukan sendiri:
   `scripts/perbarui.sh` menjalankan `PeranDanIzinSeeder`, `AturanPoinSeeder`,
   dan `KodeSuratSeeder` sesudah `migrate --force`, dan ketiganya aman
   diulang.
4. Periksa isi tabel kode surat (hanya baca):

   ```
   mariadb -u root -p simas_lasalimu_dev -e "SELECT kode, nama, aktif FROM kode_surat;"
   ```

   Hasil: tepat satu baris `421.3` dengan `aktif` = 1.

> **Penting untuk seluruh uji hak akses:** uji WAJIB dilakukan dengan masuk
> sebagai **operator**, bukan super admin. Super admin melewati semua
> pemeriksaan izin (Gate::before), jadi menu atau tombol yang hilang untuk
> operator tidak akan kelihatan bila hanya diuji dengan super admin.

## B. Petugas Persuratan dan perpindahan panel

1. Masuk sebagai **super admin**, buka **Pengaturan Sekolah**. Di
   **Petugas Persuratan** (pilihan ganda, PTK aktif guru maupun tendik)
   pilih PTK yang tertaut ke akun operator uji, lalu simpan. Hasil:
   tersimpan; bantuan di bawah isian menyebut boleh lebih dari satu.
2. Keluar. Masuk sebagai **operator** tadi dengan mencentang **Ingat saya**.
   Hasil: masuk ke panel admin (`/admin`); menu **Surat Keluar** dan **Surat
   Masuk** (panel guru) tidak ada di sana, tetapi grup menu **Persuratan**
   memuat **Daftar Kode Surat**, **Register Surat Keluar**, dan **Register
   Surat Masuk**.
3. Buka alamat `/guru` di tab yang sama. Hasil: panel guru terbuka (tanpa
   diminta masuk lagi), dengan menu **Surat Keluar**, **Surat Masuk**, dan
   **Register Surat Keluar**. Kembali ke `/admin`: terbuka tanpa masuk lagi.
   Berpindah bolak-balik beberapa kali tidak mengeluarkan akun.
4. Tutup peramban sepenuhnya, buka lagi, dan buka `/guru` serta `/admin`:
   keduanya masih masuk (karena **Ingat saya**).
5. Akun **kepala sekolah** (panel guru): menu **Register Surat Keluar** dan
   **Persetujuan Dokumen** terlihat.

## C. Peringatan dasbor tanpa petugas

1. Masuk sebagai **super admin**, buka **Pengaturan Sekolah**, kosongkan
   **Petugas Persuratan**, simpan.
2. Buka dasbor admin (`/admin`) sebagai super admin dan sebagai operator.
   Hasil: kotak peringatan kuning **"Petugas Persuratan belum ada"** dengan
   keterangan "Belum ada Petugas Persuratan yang aktif, sehingga surat
   keluar belum bisa disusun dan surat masuk belum bisa dicatat. Pilih
   petugas di Pengaturan Sekolah."
3. Masuk sebagai guru biasa, buka dasbor `/guru`: peringatan itu tidak
   muncul.
4. Pilih kembali petugas (langkah B1). Muat ulang dasbor admin: peringatan
   hilang.

## D. Daftar Kode Surat

Masuk sebagai **operator**, buka **Persuratan → Daftar Kode Surat**.

1. Ada baris `421.3` berstatus aktif. Ubah **Nama klasifikasi** menjadi
   "Surat keterangan" lalu simpan. Hasil: tersimpan.
2. Tambah kode baru `421.5` dengan nama "Surat undangan". Hasil: tampil di
   daftar, aktif. Coba tambah `421.5` lagi: ditolak (kode sudah dipakai).
3. Hapus `421.5` yang belum dipakai: berhasil ("Kode surat 421.5 dihapus").
   Tambah lagi sebagai kode untuk uji berikutnya.
4. Nonaktifkan `421.5`: status berubah Tidak aktif, notifikasi "Kode surat
   421.5 dinonaktifkan". Aktifkan lagi: "diaktifkan".
5. Operator tidak punya tombol untuk menyusun surat di panel admin (hanya
   mengelola kode).
6. Sesudah bagian E selesai (ada surat bernomor memakai `421.3`), kembali
   ke sini: ubah **Kode** `421.3` menjadi `421.4` ditolak dengan pesan
   "Kode 421.3 tidak bisa diubah karena sudah dipakai oleh N surat
   bernomor...". Ubah **Nama** tetap boleh. Menghapus `421.3` ditolak
   ("Kode surat tidak bisa dihapus": sudah dipakai ... nonaktifkan saja).

## E. Surat keluar: draf, ajukan, setujui, PDF dan QR

1. Masuk sebagai **petugas** (akun operator yang ditautkan, di `/guru`),
   menu **Surat Keluar**. Daftar ini bawaannya hanya menampilkan filter
   **Tampilkan** = Draf; pilih **Semua status** (kosongkan filter) atau
   status lain untuk melihat surat yang sudah diajukan, ditolak, atau
   dicabut di langkah berikutnya. Tekan **Susun surat**. Dialog "Susun surat
   keluar" berisi **Kode surat** (hanya kode aktif), **Hal**, **Kepada
   Yth.**, **Isi surat**, **Lampiran**, dan **Sifat**. Isi: kode `421.3`,
   hal "Undangan rapat", kepada dua baris alamat, isi dua paragraf (pisahkan
   dengan baris kosong; sisipkan satu baris `<b>tebal</b>` untuk memeriksa
   bahwa tag tampil sebagai teks), lalu **Simpan draf**. Hasil: baris baru
   berstatus draf, kolom **Nomor surat** "Belum bernomor".
2. Tekan **Lihat PDF** pada draf. Hasil: PDF terbuka, bertanda **"DRAF —
   belum disetujui"**, nomor tertulis "(nomor diberikan saat diajukan)",
   tanggal "(tanggal diberikan saat diajukan)", **tanpa QR**, tanpa
   bingkai. Baris `<b>tebal</b>` tampil apa adanya sebagai teks. Kop
   instansi dan nama sekolah tampil.
3. Tekan **Ubah**, ganti hal, **Simpan**. Hasil: tersimpan. Buka kembali
   Register Surat Keluar: draf belum ada di sana (register hanya memuat
   surat bernomor).
4. Tekan **Ajukan**, konfirmasi di dialog "Ajukan surat ke kepala sekolah".
   Hasil: notifikasi "Surat diajukan ke kepala sekolah. Nomor surat:
   421.3/001/<bulan Romawi>/<tahun>" (mis. `421.3/001/XII/2026`). Kolom
   nomor terisi, tombol **Ubah** hilang.
5. Buka **Register Surat Keluar**: baris dengan nomor urut 001, status
   Menunggu, hal, dan penerima. Tidak ada tautan PDF di register panel
   admin (lihat bagian I).
6. Masuk sebagai **kepala sekolah** di `/guru`, menu **Persetujuan Dokumen**
   (lencana angka). Kartu surat keluar tampil. Tekan **Lihat PDF**: PDF
   berstatus draf, nomor sudah terisi, **tanpa QR**.
7. Tekan **Setujui**, isi **Kata sandi Anda** bila diminta (kata sandi salah
   ditolak). Hasil: "Dokumen disetujui". Kembali sebagai petugas, **Lihat
   PDF**: PDF final, nomor sama, tanggal = hari persetujuan, nama, NIP
   ("NIP. <nip>" atau "NIP. -"), dan jabatan kepala sekolah di bawah ruang
   tanda tangan, **QR** ~20 mm dengan teks "Pindai untuk memeriksa
   keaslian dokumen". Tanda "DRAF" tidak ada.
8. Pindai QR dengan HP. Hasil: halaman verifikasi publik berstatus **Sah**,
   dengan kolom publik: jenis dokumen, nomor, tanggal, dan penanda tangan.
   **Tanpa** hal, alamat penerima, atau isi surat.
9. Buat surat dengan isi panjang (sekitar tiga halaman). Hasil: PDF
   beberapa halaman; blok tanda tangan (jabatan, nama, NIP, QR) tidak
   terpotong antar halaman.
10. Bandingkan dengan contoh render bawaan: berkas
    `C:\Users\acer\AppData\Local\Temp\claude\c864c3b5c2b38523\54b782a4-28ba-4875-b3c1-c4e04a4263f2\scratchpad\persuratan\png-surat-keluar\`
    (`final-1.png`, `draf-1.png`, `panjang-1.png` sampai `panjang-3.png`).
    Tata letaknya harus mirip; folder ini bisa hilang dari scratchpad, dan
    bila hilang cukup nilai langkah 2 dan 7 secara visual.
11. Surat Disetujui tidak bisa diubah: di **Surat Keluar** baris itu tidak
    punya tombol **Ubah** maupun **Ajukan**. Koreksi isi sesudah disetujui
    hanya lewat cabut (bagian G).

## F. Tolak lalu Salin ke draf baru

1. Susun dan ajukan surat kedua (mis. hal "Permohonan data"). Nomor
   berikutnya: `421.3/002/<bulan>/<tahun>` (urutan lintas kode, bukan per
   kode).
2. Sebagai kepala sekolah, **Persetujuan Dokumen → Tolak**, isi **Catatan
   penolakan**, kirim. Hasil: surat hilang dari daftar menunggu.
3. Sebagai petugas, **Surat Keluar**: surat berstatus **Ditolak**, nomor
   002 tetap tertulis. Tidak ada tombol **Ubah** atau **Ajukan** (Ditolak
   final). Di **Register Surat Keluar**: status **"Ditolak (tidak
   terpakai)"**.
4. Tekan **Salin ke draf baru** pada baris itu, konfirmasi **Salin**.
   Hasil: notifikasi "Surat disalin ke draf baru. Nomor diberikan saat
   diajukan." Draf baru memuat isi yang sama, tanpa nomor.
5. Ajukan draf baru itu. Hasil: nomor `421.3/003/...`. Nomor 002 tidak
   dipakai ulang dan tetap tampil "tidak terpakai" di register.

## G. Cabut lalu Salin ke draf baru

1. Setujui surat nomor 003 (langkah E6 dan E7).
2. Sebagai kepala sekolah, **Persetujuan Dokumen**, ubah filter
   **Tampilkan** ke **Disetujui (bisa dicabut)**, tekan **Cabut**, isi **Alasan pencabutan**,
   kirim. Hasil: dokumen berstatus Dicabut.
3. Sebagai petugas: status **Dicabut**; register menampilkan **"Dicabut
   (tidak terpakai)"**; tidak ada **Ubah** atau **Ajukan**; ada **Salin ke
   draf baru**. Salin, ubah isi, ajukan: mendapat nomor 004.
4. Pindai kembali QR surat nomor 003 (cetakan lama): halaman verifikasi
   berstatus **Dicabut**.

## H. Kode nonaktif saat ajukan

1. Sebagai petugas, susun draf dengan kode `421.5` (aktif), **Simpan draf**.
2. Sebagai operator di panel admin, **Daftar Kode Surat**: nonaktifkan
   `421.5`.
3. Sebagai petugas, tekan **Ajukan** pada draf itu. Hasil: ditolak dengan
   notifikasi "Kode surat 421.5 sudah tidak aktif. Pilih kode surat yang
   aktif." Tidak ada nomor yang terpakai (nomor berikutnya tidak melompat).
4. **Ubah** draf, pilih kode aktif `421.3`, ajukan: berhasil dengan nomor
   urut berikutnya tanpa lompatan.
5. Aktifkan lagi `421.5` bila perlu.

## I. Register surat keluar dan hak melihat PDF

1. Sebagai **petugas** dan **kepala sekolah** di `/guru`, **Register Surat
   Keluar**: kolom **No. urut**, **Tanggal**, **Nomor surat**, **Penerima**,
   **Hal**, **Status**. Filter **Tahun**, **Kode surat**, **Status**. Cari
   sebagian hal dan alamat penerima: baris tersaring. Hanya surat bernomor
   yang muncul. Tidak ada tombol ekspor.
2. Sebagai **operator** dan **super admin** di `/admin`, **Persuratan →
   Register Surat Keluar**: isi tabel sama, **tanpa** tautan atau tombol
   PDF.
3. Sebagai operator yang **bukan** petugas dan sebagai super admin yang
   bukan petugas, buka alamat PDF langsung `/dokumen/<id>/pdf` surat
   keluar. Hasil: **403**. Sebagai petugas (akun operator yang ditautkan
   di bagian B): PDF terbuka.
4. Sebagai **guru biasa**, buka `/dokumen/<id>/pdf` surat keluar: 403.
5. Sebagai kepala sekolah, PDF surat berstatus Menunggu bisa dibuka dari
   **Persetujuan Dokumen → Lihat PDF** (E6).

## J. Surat masuk

Sebagai **petugas**, `/guru`, menu **Surat Masuk**.

1. Tekan **Catat surat masuk**. Isi **Tanggal terima**, **Nomor surat**,
   **Tanggal surat**, **Instansi pengirim**, **Hal**, **Sifat**, dan isian
   pengantar bila ada, lalu lampirkan **Pindaian** ~4 MB (PDF). **Simpan**.
   Hasil: tercatat dengan **No. agenda** 1 untuk tahun ini; kolom **Pindaian**
   menandai ada berkas.
2. Catat surat kedua dengan pindaian >5 MB. Hasil: ditolak di isian dengan
   pesan "Pindaian terlalu besar. Paling besar 5 MB." Tidak ada baris baru
   dan nomor agenda tidak terpakai.
3. Coba lampirkan berkas `.docx` atau `.txt`: ditolak ("Pindaian tidak
   valid. Unggah PDF, JPG, atau PNG paling besar 5 MB."). Lampirkan JPG
   dan PNG kecil: diterima (catat dua surat, agenda 2 dan 3).
4. Catat satu surat **tanpa** pindaian: diterima. Pasang filter **Belum ada
   pindaian**: hanya surat itu yang tampil.
5. Tekan **Lihat pindaian** pada surat bernomor agenda 1. Hasil: berkas
   terbuka di tab baru lewat alamat `/surat-masuk/<id>/pindaian` (bukan
   alamat `storage/...` publik), sebagai PDF atau gambar sesuai isinya.
6. Salin alamat itu, buka di jendela privat tanpa masuk: diarahkan ke
   halaman masuk. Masuk sebagai **guru biasa** lalu buka alamat itu: **403**.
   Masuk sebagai **operator**, **kepala sekolah**: berkas terbuka (mereka
   boleh melihat register).
7. Tekan **Koreksi** pada surat agenda 1, ubah **Hal**, **Simpan**. Hasil:
   tersimpan; **No. agenda tetap 1**. Koreksi tercatat di log aktivitas.
8. Tekan **Ganti pindaian**, pilih berkas lain: tersimpan; berkas lama tidak
   lagi bisa dibuka. Tekan **Lepas pindaian** (dialog "Lepas pindaian",
   tombol **Lepas**) pada surat yang punya berkas: kolom pindaian kosong
   dan surat itu muncul di filter **Belum ada pindaian**.
9. Tekan **Batalkan** pada salah satu surat. Isi **Alasan pembatalan**,
   tekan **Batalkan surat**. Hasil: status batal dengan keterangan "Alasan
   batal: ...", nomor agenda tetap terpakai (catat surat baru: agenda
   melanjutkan, tidak mengisi nomor yang batal). Surat batal tidak bisa
   dikoreksi, dibatalkan lagi, atau diganti pindaiannya.
10. Tidak ada tombol hapus untuk surat masuk.
11. Sebagai **operator** dan **super admin** di `/admin`, **Persuratan →
    Register Surat Masuk**: isi tabel sama, tanpa tombol catat, koreksi,
    atau batal. Sebagai kepala sekolah di `/guru` juga hanya melihat.

## K. Hak akses dan pencabutan petugas

1. Masuk sebagai **tendik biasa** (bukan petugas). Buka `/guru`: **403**
   (tidak punya akses ke panel). Ini berlaku juga untuk alamat
   `/guru/surat-keluar`, `/guru/surat-masuk`, dan
   `/guru/register-surat-keluar`.
2. Pilih tendik itu sebagai **Petugas Persuratan** di Pengaturan Sekolah
   (super admin). Sebagai tendik, buka `/guru` pada permintaan berikutnya:
   dasbor terbuka dan hanya menu persuratan yang ada (tanpa menu jurnal,
   presensi kelas, atau E-POIN). Alamat halaman guru lain (mis.
   halaman **Isi Jurnal**) memberi 403.
3. Biarkan tendik masuk dengan sesi aktif. Sebagai super admin, **cabut**
   tendik itu dari **Petugas Persuratan**, simpan. Sebagai tendik, muat
   ulang halaman mana pun: **langsung 403** pada permintaan berikutnya,
   tanpa menunggu sesi habis.
4. Guru biasa yang dicabut atau tidak pernah jadi petugas: menu **Surat
   Keluar** dan **Surat Masuk** tidak tampil, dan alamatnya memberi 403.
5. Akun yang wajib membuat kata sandi: tetap dibawa ke halaman **Buat kata
   sandi** sebelum bisa membuka panel mana pun, termasuk bila ia petugas.

## L. Kop surat tindak lanjut E-POIN tidak berubah

Kop surat keluar dan surat tindak lanjut kini berasal dari satu partial.
Pastikan kop surat tindak lanjut tidak berubah.

1. Bandingkan gambar PDF surat tindak lanjut sebelum dan sesudah
   perubahan, berkas di folder
   `C:\Users\acer\AppData\Local\Temp\claude\c864c3b5c2b38523\54b782a4-28ba-4875-b3c1-c4e04a4263f2\scratchpad\persuratan\png-kop\sebelum\`
   dan `...\png-kop\sesudah\` (`final-1.png` dan `draf-1.png`).
   Hasil: kop (baris instansi, logo, nama dan alamat sekolah, garis) sama
   di kedua folder. Bila folder sudah tidak ada, lewati langkah ini dan
   lakukan langkah 2.
2. Di aplikasi, susun dan ajukan surat tindak lanjut E-POIN (lihat
   [uji-manual-verifikasi-dokumen.md](uji-manual-verifikasi-dokumen.md)
   bagian B), buka **Pratinjau**. Kop sama dengan kop surat keluar; nomor,
   isi, dan blok tanda tangan surat tindak lanjut tidak berubah dari
   biasanya.

## M. Batas unggah PHP web di staging

Pindaian surat masuk paling besar 5 MB. Batas itu dijaga aplikasi, tetapi
bisa tidak tercapai bila batas PHP web lebih kecil, dan batas PHP web bisa
berbeda dari PHP baris perintah.

1. Di staging, masuk sebagai super admin, buka **Kesehatan Server**. Baris
   **upload_max_filesize** harus minimal `16M` dan **post_max_size**
   minimal `20M` (keduanya bertanda baik). Baris **Batas foto** menyebut
   "15 MB (unggahan sementara Livewire 15 MB)": 15 MB adalah batas unggahan
   sementara Livewire, di atas batas pindaian 5 MB, jadi pindaian 5 sampai
   15 MB ditolak oleh aturan aplikasi dengan pesan "Pindaian terlalu
   besar. Paling besar 5 MB.", bukan oleh PHP.
2. Bila halaman itu menampilkan nilai lebih kecil, atau pindaian ~4 MB
   gagal diunggah, periksa nilai asli yang dipakai web: ubah di hPanel
   (Advanced, PHP Configuration, PHP Options). Bila perlu bukti
   tambahan, pasang file `phpinfo.php` sementara di `public`, buka lewat
   peramban, baca `upload_max_filesize` dan `post_max_size`, lalu **hapus
   file itu segera**.
3. Ulangi bagian J langkah 1 dan 2 di staging dengan pindaian ~4 MB (harus
   diterima) dan >5 MB (harus ditolak dengan pesan 5 MB, bukan pesan
   kegagalan kirim).
4. Uji yang sama di laptop dan di staging, dan bandingkan hasilnya:
   - Pindaian ±4 MB: **lolos**, surat tercatat dan pindaian bisa dibuka.
   - Pindaian lebih dari 5 MB: **ditolak** dengan pesan bahasa Indonesia
     ("Pindaian terlalu besar. Paling besar 5 MB.") di bawah isian
     pindaian, tanpa baris baru dan tanpa nomor agenda terpakai.
   - Yang **tidak boleh** muncul: halaman galat 413 ("Request Entity Too
     Large") atau 500, atau kegagalan unggah tanpa pesan. Bila muncul,
     batas PHP web atau server (mis. `client_max_body_size`) lebih kecil
     dari yang diperlukan: catat nilainya di halaman Kesehatan Server dan
     laporkan, jangan lanjut.
