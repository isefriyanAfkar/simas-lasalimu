# Uji manual kartu akun

PHPUnit sudah memeriksa siapa yang diberi kartu, siapa yang dilewati dan
alasannya, penggantian kata sandi, batas berlaku 7 hari, wajib membuat kata
sandi sendiri saat pertama masuk, isi teks PDF, dan log aktivitas. Yang
tidak bisa diperiksa PHPUnit adalah tampilan kartu di kertas dan apakah QR
bisa dipindai HP. Jalankan daftar ini setiap kali templat
`resources/views/cetak/kartu-akun.blade.php` atau `PdfKartuAkun` diubah.

## Persiapan

1. Siapkan beberapa guru dan staf aktif yang belum pernah masuk, termasuk
   satu nama panjang bergelar (misalnya "Dra. Hj. Sitti Nurhaliza
   Rahmawati, S.Pd., M.Pd., Gr."), dan satu guru yang sudah pernah masuk.
2. Masuk sebagai operator.

## Langkah

1. Buka **Guru dan Staf**, tekan **Cetak kartu akun**. Pilihan bawaannya
   "Yang belum pernah masuk", tanpa peringatan merah. Ringkasan menyebut
   jumlah akun dan daftar "Dilewati" (misalnya tendik tanpa panel).
2. Pilih **Semua guru dan staf aktif**. Muncul peringatan merah
   "1 akun sudah aktif dipakai. Pemiliknya akan keluar dari semua perangkat
   dan tidak bisa masuk sampai menerima kartu baru."
3. Kembali ke "Yang belum pernah masuk", pilih kertas **A4**, tekan
   **Buat kartu dan unduh PDF**. PDF terunduh.
4. Cetak PDF di kertas A4 dengan skala 100% (bukan "Sesuaikan dengan
   halaman"). Satu lembar berisi 8 kartu (2 kolom × 4 baris), garis potong
   putus-putus terlihat, dan tidak ada kartu yang terpotong ke lembar
   berikutnya.
5. Nama panjang bergelar tetap terbaca utuh di dalam kartunya. Kata sandi
   (tiga kata dan dua angka, misalnya `melati-pagi-sungai-27`) terbaca
   jelas dan tidak terpotong.
6. Pindai QR salah satu kartu dengan kamera HP. Alamat yang terbuka sama
   dengan alamat masuk yang tertulis di kartu (`…/guru/login` untuk guru,
   `…/admin/login` untuk staf yang punya peran panel).
7. Ulangi langkah 3–4 dengan kertas **F4**: 10 kartu per lembar
   (2 × 5), tidak ada yang terpotong.
8. Di HP, masuk dengan nama pengguna dan kata sandi dari satu kartu.
   Halaman **Buat kata sandi** terbuka. Coba kata sandi dari kartu itu
   sendiri: ditolak. Isi kata sandi baru: tersimpan, lalu dibawa ke
   halaman awal panel.
9. Di **Pengguna**, tekan **Buat kartu akun** pada guru yang sudah pernah
   masuk. Dialog menampilkan peringatan "Akun ini sudah aktif dipakai…".
   PDF berisi satu kartu.
10. Di **Pengguna**, akun perangkat presensi (laptop gerbang) tidak punya
    **Buat kartu akun**, hanya **Atur ulang kata sandi** yang diketik.
11. Masuk dengan kata sandi dari kartu sesudah lewat 7 hari (atau ubah jam
    server uji): ditolak dengan pesan "Kata sandi sementara sudah tidak
    berlaku. Minta operator membuat kartu akun baru."
12. Masuk dengan kartu sambil mencentang **Ingat saya**, lalu jangan buat
    kata sandi. Sesudah lewat 7 hari, buka panel lagi: Anda dibawa ke
    halaman masuk, tidak ke Buat kata sandi.
13. Cetak kartu untuk guru yang kartunya belum dipakai. Dialog menyebut
    "1 akun punya kartu yang masih berlaku (dicetak …). Kartu itu tidak bisa
    dipakai lagi."

## Catatan data

`terakhir_masuk_pada` baru diisi sejak kolom itu ada, dan masuk dengan
kartu baru dihitung saat pemiliknya membuat kata sandi sendiri. Akun hasil
migrasi data lama nanti mulai dengan `terakhir_masuk_pada` kosong, sehingga
ikut pilihan "Yang belum pernah masuk". Itu memang yang diinginkan: semua
guru dan staf dari data lama menerima kartu pertama mereka lewat pilihan
bawaan.
