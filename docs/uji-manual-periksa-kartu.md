# Uji manual Periksa Kartu

Halaman Periksa Kartu (`App\Filament\Pages\PeriksaKartu`, menu Presensi →
Periksa Kartu) mencocokkan kartu RFID atau stiker QR dengan pemiliknya lewat
satu kolom bacaan. PHPUnit (`tests/Feature/Filament/Pages/PeriksaKartuPageTest.php`)
sudah memeriksa sisi server: hak akses, isi hasil untuk setiap keadaan,
hasil lama hilang, kolom dikosongkan, event `fokus-bacaan`, dan layar tidak
menulis apa pun. Yang tidak bisa diperiksa PHPUnit adalah perilaku di
browser: pendengar `x-on:fokus-bacaan.window` yang memindahkan kursor,
Enter dari pembaca sungguhan, dan tampilan foto. Jalankan daftar ini setiap
kali halaman atau view-nya diubah, dan sebelum dipakai di sekolah. Halaman
ini tidak memakai kamera.

## Persiapan

1. Masuk sebagai operator. Siapkan: satu siswa aktif berkartu RFID aktif dan
   berfoto (siswa A); satu siswa aktif berkartu RFID aktif tanpa foto
   (siswa B); satu guru berkartu RFID aktif; satu kartu RFID yang
   nonaktif (mis. milik siswa yang sudah Lulus); satu stiker QR siswa aktif.
2. Siapkan satu UID sepuluh angka yang belum terdaftar (mis. `5544332211`).
   Tanpa pembaca RFID, UID cukup diketik atau ditempel ke kolom bacaan lalu
   Enter, karena pembaca USB bekerja persis seperti itu.
3. Siapkan satu guru dengan akun biasa (tanpa izin kartu presensi) untuk
   nomor 1.

## Daftar uji

| No | Langkah | Hasil yang diharapkan |
|---:|---|---|
| 1 | **Hak akses.** Masuk sebagai guru biasa, lalu buka `/admin/periksa-kartu` langsung. Lalu masuk sebagai operator (atau Petugas Presensi) dan buka lagi. | Guru biasa mendapat halaman **403** dan menu Periksa Kartu tidak tampil. Operator dan Petugas Presensi bisa membuka halaman; menunya tampil di grup Presensi sesudah Daftar UID. |
| 2 | **Fokus saat dibuka.** Buka Presensi → Periksa Kartu. | Kursor sudah ada di kolom bacaan tanpa diklik. |
| 3 | Ketik UID kartu siswa A, lalu Enter. | Tulisan hijau "Kartu aktif"; nama siswa besar dengan **foto**, rombel, status (Aktif), jenis RFID, dan UID. Kolom bacaan kosong dan kursor tetap di sana. |
| 4 | Ulangi dengan UID siswa B (tanpa foto). | Hasil siswa A hilang, diganti hasil siswa B dengan **huruf inisial** di tempat foto. |
| 5 | Ulangi dengan kartu guru, lalu kartu staf kalau ada. | Nama lengkap dengan gelar; keterangan "Guru" atau "Tendik"; status. |
| 6 | Pindai stiker QR siswa lewat kolom bacaan. | "Kartu aktif", jenis QR, kode hanya tampil empat karakter terakhir (diawali ****), tidak pernah utuh. |
| 7 | **Kartu nonaktif.** Ketik UID kartu yang sudah nonaktif. | Tulisan merah "Kartu TIDAK aktif" dengan pemilik terakhir, statusnya sekarang (mis. Lulus), alasan nonaktif, dan tanggal dinonaktifkan. |
| 8 | **Belum terdaftar.** Ketik UID sepuluh angka yang tidak ada kartunya. | Tulisan kuning "Kartu belum terdaftar" dan kode yang dibaca. |
| 9 | **Bacaan tidak sah.** Ketik `12AB345678`, lalu `12345`, lalu `1234 56789`. | Tulisan merah "Bacaan tidak sah" dengan alasan: huruf/heksadesimal, panjang bukan 10 angka, dan spasi di tengah. Hasil sebelumnya hilang. |
| 10 | **Hasil lama hilang.** Bergantian periksa kartu aktif dan bacaan tidak sah. | Setiap bacaan baru menghapus hasil sebelumnya; tidak pernah dua hasil tampil bersamaan. |
| 11 | Tekan Enter di kolom bacaan yang kosong. | Tidak terjadi apa-apa; hasil terakhir tetap tampil. |
| 12 | **Tidak menulis.** Buka Presensi → Kartu Presensi dan Log Aktivitas sebelum dan sesudah beberapa kali memeriksa. | Tidak ada kartu baru, tidak ada perubahan pada kartu, tidak ada entri log baru. |

Catat hasil setiap nomor (lolos/gagal, dan apa yang terlihat kalau gagal)
di laporan tugas yang mengubah halaman ini.
