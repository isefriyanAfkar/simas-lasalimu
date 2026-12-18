# Uji manual persetujuan dan verifikasi dokumen resmi

PHPUnit sudah memeriksa mesin status (susun, ajukan, setujui, tolak,
cabut, gugur), hak kepala sekolah, sidik salinan, kode verifikasi,
konfirmasi kata sandi, isi halaman verifikasi publik, pembatas 30 per
menit, dan tautan lama tanpa query. Yang tidak bisa diperiksa PHPUnit:
tampilan di HP, letak dan ukuran QR di kertas, apakah QR bisa dipindai
HP asli, dan alur utuh antarperan. Jalankan daftar ini setiap kali
templat `resources/views/cetak/*`, `resources/views/verifikasi/*`,
`PdfDokumenResmi`, atau halaman Persetujuan Dokumen diubah.

## Prasyarat

1. Di database dev, `php artisan migrate` dijalankan Riyan sendiri
   (migration dokumen resmi belum pernah dijalankan oleh pelaksana).
2. `APP_URL` di `.env` berisi alamat https yang bisa dibuka dari HP
   (bukan `localhost` atau `127.0.0.1`), mis. `https://simas.sekolah.id`.
   Di lingkungan produksi, persetujuan ditolak bila APP_URL bukan https
   atau mengarah ke localhost. Untuk uji di laptop, HP dan laptop harus
   satu jaringan dan APP_URL memakai alamat laptop; QR yang dibuat dengan
   `localhost` tidak bisa dipindai HP.
3. Pengaturan Sekolah: nama sekolah, **Kepala sekolah** (PTK aktif yang
   punya akun guru), dan tempat tanda tangan terisi. Kepala sekolah
   punya akun yang bisa masuk ke panel guru (`/guru`).
4. Akun uji: kepala sekolah, satu guru BK (penugasan mapel berlayanan BK
   di semester aktif), operator, satu guru biasa, dan super admin.
5. Data: satu versi roster berstatus **Terbit**; satu siswa dengan
   tindak lanjut poin tahap 50, 70, atau 80 berstatus Menunggu (nama
   siswa dibuat khas, mis. "Zainuddin Uji", agar mudah dicari di halaman
   publik).
6. HP asli (Android atau iPhone) dengan aplikasi kamera bawaan.

## A. Kesehatan Server menampilkan alamat QR

1. Masuk sebagai admin, buka **Kesehatan Server**. Ada baris **Alamat QR
   verifikasi dokumen** berisi APP_URL. Dengan https dan bukan localhost:
   tanda baik, dan keterangan menyebut alamat contoh
   `…/verifikasi/kode`.
2. Ubah APP_URL sementara ke `http://localhost` (lalu
   `php artisan config:clear` bila konfigurasi di-cache). Muat ulang
   halaman: baris yang sama menampilkan peringatan (bukan https atau
   localhost). Kembalikan APP_URL.

## B. Alur BK: susun, ajukan, kepala sekolah setujui, cetak

1. Masuk di HP atau laptop sebagai guru BK, buka **/guru**, menu
   **Tindak Lanjut**. Pada baris tahap yang Menunggu ada tombol **Susun
   surat** (tidak ada tombol Cetak surat).
2. Tekan **Susun surat**. Dialog berjudul "Susun surat <tahap>". Isian
   **Nomor surat** wajib; bila kolom nomor surat tindak lanjut itu sudah
   terisi, isian terisi otomatis. Untuk tahap 50, 70, dan 80 ada
   tanggal pertemuan, pukul, dan tempat. Kosongkan Nomor surat lalu
   tekan **Ajukan**: ditolak dengan pesan di kolom. Isi nomor, tekan
   **Ajukan**: notifikasi "Surat diajukan ke kepala sekolah untuk
   disetujui."
3. Baris itu kini punya **Pratinjau** dan **Ubah isian**. Tekan
   **Pratinjau**: PDF terunduh bertanda "DRAF — belum disetujui",
   memuat nama kepala sekolah yang menjabat, dan **tanpa QR**.
4. Masuk sebagai operator atau super admin, coba buka alamat
   `/dokumen/<id>/pdf` surat itu: ditolak (403). Surat hanya boleh
   dibuka BK dan kepala sekolah.
5. Masuk sebagai kepala sekolah, menu **Persetujuan Dokumen** (ada
   lencana angka 1). Kartu surat tampil dengan jenis, ringkasan (nomor
   surat, penanda tangan; tanpa nama siswa), penyusun, dan tanggal
   diajukan. Tekan **Lihat PDF**: tab baru terbuka, PDF berstatus
   DRAF tanpa QR.
6. Pastikan **Lihat PDF** pada langkah 5 sudah dibuka di sesi yang sama
   (persetujuan hanya sah untuk isi PDF yang dibuka; lihat langkah 10).
   Tekan **Setujui**. Bila belum konfirmasi dalam 15 menit terakhir
   diminta **Kata sandi Anda**; kata sandi salah ditolak ("Kata sandi
   salah."); lima kali salah dalam semenit: "Terlalu banyak percobaan…".
   Dengan kata sandi benar: notifikasi "Dokumen disetujui". Lencana
   menu hilang.
7. Kembali sebagai BK, muat ulang **Tindak Lanjut**. Tombol **Cetak
   surat** muncul. Tekan: PDF terunduh, nomor surat sama dengan yang
   diajukan, tanggal surat = hari persetujuan, nama dan jabatan kepala
   sekolah tercetak, dan **QR ada** dekat tanda tangan.
8. Tekan **Ubah isian**, ganti nomor surat. Dialog memperingatkan
   persetujuan akan gugur; tombolnya "Ubah dan gugurkan persetujuan".
   Setelah disimpan, tombol Cetak surat hilang dan surat kembali ke
   kepala sekolah (lencana 1). QR pada PDF lama kini berstatus Dicabut
   (lihat bagian E).
9. Keadaan gagal: ajukan surat tahap 50/70/80 dengan tanggal pertemuan
   yang kemudian lewat; kepala sekolah membuka **Lihat PDF** (bila
   tanggal sudah lewat, PDF pun ditolak dengan pesan itu; buka PDF
   sebelum tanggal lewat), lalu setelah tanggal lewat menekan
   **Setujui**: ditolak dengan pesan bahwa tanggal pertemuan sudah
   lewat.
10. Persetujuan terikat ke PDF yang dibuka (sidik dicatat server di
    sesi kepala sekolah saat **Lihat PDF** dibuka):
    1. Ajukan surat baru. Sebagai kepala sekolah, buka **Lihat PDF**,
       lalu tekan **Setujui** (isi kata sandi bila diminta): berhasil,
       notifikasi "Dokumen disetujui".
    2. Ajukan surat lain. Sebagai kepala sekolah, TANPA membuka
       **Lihat PDF**, tekan **Setujui**: ditolak dengan pesan "Buka PDF
       dokumen ini dulu sebelum menyetujui." Dokumen tetap Menunggu.
       Membuka PDF surat lain tidak membuka izin untuk surat ini.
    3. Pada surat yang sama: kepala sekolah buka **Lihat PDF**; lalu
       BK mengubah isian (**Ubah isian**, mis. nomor surat) tanpa
       mengajukan ulang; lalu kepala sekolah menekan **Setujui**:
       ditolak dengan pesan "Isi dokumen berubah sejak dibuka. Buka
       PDF-nya lagi." Buka **Lihat PDF** lagi (isi baru tampil), tekan
       **Setujui**: berhasil.
    4. Buka PDF surat Menunggu sebagai BK (bukan kepala sekolah),
       lalu minta kepala sekolah menekan **Setujui** tanpa membukanya
       sendiri: tetap ditolak dengan pesan "Buka PDF dokumen ini dulu…".
    5. Di HP Android asli (Chrome), masuk sebagai kepala sekolah, buka
       **Persetujuan Dokumen**, ajukan satu surat Menunggu, lalu tekan
       **Lihat PDF**. Perhatikan apa yang terjadi, lalu kembali ke
       halaman Persetujuan Dokumen (tombol kembali atau pindah tab) dan
       tekan **Setujui** (isi kata sandi bila diminta). Catat hasilnya:
       - **PDF tampil di tab baru**: setelah kembali, **Setujui**
         berhasil, notifikasi "Dokumen disetujui".
       - **PDF terunduh, tidak tampil** (Chrome Android sering begitu):
         server tetap mencatat sidik begitu PDF disajikan, jadi
         **Setujui** tetap berhasil walau berkas belum dibaca. Buka
         berkas yang terunduh dan pastikan isinya sama dengan yang
         disetujui. Perilaku ini batas bawaan desain ("PDF disajikan =
         dibuka"), bukan kegagalan.
       - Dalam kedua kemungkinan, bila BK mengubah isian sesudah
         **Lihat PDF** dan sebelum **Setujui**, hasilnya tetap ditolak
         dengan pesan "Isi dokumen berubah sejak dibuka. Buka PDF-nya
         lagi."; hanya hasil membuka ulang PDF yang membuka izin.

## C. Alur roster operator: ajukan, setujui, cetak

1. Masuk sebagai operator, buka **Roster Pelajaran** (atau **Susun
   Roster**). Pada versi **Draf** tombol **Cetak PDF** membuat
   pratinjau DRAF tanpa QR.
2. Pada versi **Terbit** tombol berubah menjadi **Ajukan persetujuan**.
   Dialog meminta **Kertas** (F4 tegak, dan lainnya); kertas yang tidak
   muat dinonaktifkan dengan alasan. Pilih kertas, tekan **Ajukan**.
3. Tombol kini **Pratinjau** (PDF DRAF tanpa QR). Kepala sekolah
   membuka **Persetujuan Dokumen**, **Lihat PDF**, lalu **Setujui**.
4. Operator: tombol menjadi **Cetak PDF**; PDF memuat QR di kotak
   legenda dan kertas sesuai pilihan saat diajukan.
5. Hak: guru biasa tidak punya akses menyusun. Roster dapat dibuka
   kepala sekolah dan operator/super admin (izin lihat roster).

## D. Letak dan ukuran QR di PDF

Cetak di kertas asli dengan skala 100% (bukan "Sesuaikan dengan
halaman").

1. **Roster F4 tegak**: QR berada di kotak 16 x 16 mm pada legenda,
   tidak terpotong, tidak menimpa tulisan atau sel jadwal, tidak
   mengubah jumlah halaman dibanding pratinjau DRAF.
2. Ulangi untuk setiap kertas lain yang ditawarkan (A4, F4 lanskap, dan
   seterusnya): QR tetap utuh dan tidak menggeser tabel ke halaman lain.
3. **Surat tindak lanjut**: QR dekat tanda tangan kepala sekolah, tidak
   menimpa nama atau nomor, tidak membuat surat jadi dua halaman.
4. Cetak hitam putih: QR tetap bisa dipindai.

## E. Pemindaian QR dan halaman publik

Gunakan HP asli, tanpa masuk (buka dalam jendela pribadi bila perlu).

1. **Sah**: pindai QR surat atau roster yang baru disetujui. Halaman
   terbuka di HP (lebar 360–500 px tampil rapi, tidak perlu geser
   samping) dengan nama sekolah, label hijau **Sah**, dan kolom: jenis
   dokumen, nomor surat atau semester/tahun ajaran, tanggal, penanda
   tangan. Tidak ada nama siswa, NIS, rombel, tahap, total poin, NIK,
   atau alamat. Tidak ada tombol **Buka dokumen**.
2. **Dicabut**: kepala sekolah menekan **Cabut** pada dokumen
   Disetujui (alasan wajib; kata sandi bila konfirmasi 15 menit habis).
   Pindai QR yang sama: label merah **Dicabut**; alasan pencabutan
   **tidak** tampil.
3. **Gugur**: pada surat yang sudah disetujui, BK mengubah isian
   (bagian B langkah 8). Pindai QR PDF lama: **Dicabut** dengan teks
   "Tidak berlaku — diganti versi yang lebih baru". Setelah kepala
   sekolah menyetujui ulang, PDF baru punya kode baru dan berstatus Sah;
   QR lama tetap Dicabut.
4. **Tidak ditemukan**: buka `/verifikasi/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa`
   dan `/verifikasi/abc`: label kuning **Tidak ditemukan**.
5. **Tombol Buka dokumen**: masuk di HP yang sama sebagai BK atau kepala
   sekolah, pindai QR surat: tombol **Buka dokumen** muncul dan
   membuka PDF. Masuk sebagai operator: tombol tidak muncul untuk
   surat; untuk roster tombol muncul.
6. **Pembatas**: muat ulang halaman verifikasi lebih dari 30 kali dalam
   semenit dari satu jaringan: percobaan berikutnya mendapat "Too Many
   Requests" (429). Tunggu semenit: normal kembali.

## F. Tautan lama

1. Buka `/verifikasi/laporan/3f2504e0-4f89-41d3-9a0c-0305e82c3301`
   (uuid apa saja). Halaman menampilkan persis: "Dokumen ini diterbitkan
   aplikasi SIMAS lama sebelum Juli 2027 dan tidak dapat diverifikasi
   lagi. Hubungi sekolah." Status 200, tanpa pembatas, tampil rapi di
   HP.
2. Pastikan halaman ini tetap terbuka bila database sedang mati
   (hentikan MariaDB sebentar): halaman statis ini tidak memerlukan
   database. Nyalakan MariaDB lagi.

## G. Konfirmasi kata sandi 15 menit

1. Sebagai kepala sekolah, buka **Lihat PDF** lalu tekan **Setujui** pada
   dokumen pertama: diminta kata sandi. Isi benar; disetujui.
2. Dalam 15 menit, buka **Lihat PDF** dokumen lain, lalu tekan **Setujui**
   atau **Cabut** pada dokumen itu:
   kolom kata sandi **tidak** muncul.
3. Tunggu lewat 15 menit (atau majukan jam server uji): kolom muncul
   lagi.
4. Isi kata sandi salah 5 kali dalam semenit: percobaan ke-6, termasuk
   kata sandi yang benar, ditolak "Terlalu banyak percobaan. Coba lagi
   dalam N detik." Setelah semenit, kata sandi benar diterima.
5. Pastikan batas sesi umum (kata sandi untuk halaman lain) tidak
   berubah.

## H. Tampilan Persetujuan Dokumen di HP

Buka `/guru/persetujuan-dokumen` sebagai kepala sekolah di HP, lalu di
laptop dengan jendela diperkecil ke lebar 360, 414, dan 500 px.

1. Kartu satu kolom, tidak ada geser samping, teks tidak terpotong.
2. Tombol **Lihat PDF**, **Setujui**, **Tolak**, **Cabut** cukup besar
   untuk disentuh (tidak berdempetan); **Setujui** dan **Tolak** hanya
   pada dokumen Menunggu, **Cabut** hanya pada dokumen Disetujui.
3. Dialog Setujui, Tolak (catatan wajib), dan Cabut (alasan wajib) muat di
   layar HP dengan papan ketik terbuka.
4. Filter **Tampilkan** mengganti antara Menunggu dan Disetujui. Tidak
   ada persetujuan massal.
5. Akun selain kepala sekolah (BK, operator, guru biasa, super admin)
   tidak melihat menu **Persetujuan Dokumen**; membuka alamatnya
   langsung ditolak.
6. Setelah kepala sekolah diganti di Pengaturan Sekolah: dokumen
   Menunggu dapat disetujui kepala sekolah baru; dokumen yang sudah
   Disetujui tetap memuat nama kepala sekolah lama; kepala sekolah lama
   tidak lagi melihat menu.
