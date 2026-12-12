# Uji manual Daftar UID

Halaman Daftar UID (`App\Filament\Pages\DaftarUid`, menu Presensi → Daftar
UID) memasang UID kartu RFID ke siswa per rombel dan ke guru/staf lewat satu
kolom bacaan. PHPUnit (`tests/Feature/Filament/Pages/DaftarUidPageTest.php`)
sudah memeriksa sisi server: pilihan rombel, urutan siswa, QR, simpan, pindah
ke siswa berikutnya, tawaran, konfirmasi basi, pesan lama hilang, dan tab PTK.
Yang tidak bisa diperiksa PHPUnit adalah perilaku di browser: fokus kolom
bacaan, Enter dari pembaca sungguhan, tampilan besar siswa terpilih, dan
foto. Jalankan daftar ini setiap kali halaman, view-nya, atau
`KartuPresensiService::daftarkanUid` diubah, dan sebelum dipakai di sekolah.

Bagian **Tanpa kamera** di bawah bisa dijalankan sekarang. Bagian **Kamera**
menyusul.

## Persiapan (tanpa kamera)

1. Masuk sebagai operator. Siapkan satu rombel di tahun ajaran aktif dengan
   minimal empat siswa aktif: siswa A, B, C, dan D. Satu di antaranya (siswa
   A) diberi foto; yang lain tanpa foto.
2. Pastikan siswa B **sudah punya** UID aktif (mis. `0000000111`), dan siswa
   A, C, dan D belum punya UID.
3. Siapkan dua UID bebas sepuluh angka (mis. `5544332211` dan `6655443322`).
   Tanpa pembaca RFID, UID cukup diketik atau ditempel ke kolom bacaan lalu
   Enter, karena pembaca USB bekerja persis seperti itu.
4. Siapkan satu guru dengan akun biasa (tanpa izin kartu presensi) untuk
   nomor 1, dan satu guru/staf aktif yang belum punya UID untuk nomor 12.

## Daftar uji tanpa kamera

| No | Langkah | Hasil yang diharapkan |
|---:|---|---|
| 1 | **Hak akses.** Masuk sebagai guru biasa (tanpa izin kartu presensi), lalu buka alamat `/admin/daftar-uid` langsung. Lalu masuk sebagai operator (atau Petugas Presensi) dan buka lagi. | Guru biasa mendapat halaman **403** dan menu Daftar UID tidak tampil. Operator dan Petugas Presensi bisa membuka halaman. |
| 2 | Masuk sebagai operator, buka Presensi → Daftar UID, pilih rombel di kotak **Rombel**. | Tabel memuat siswa aktif rombel itu berurut, dengan kolom UID ("Belum ada UID" atau kodenya). Siswa yang sudah Lulus atau Keluar tidak tampil. Tampil tulisan petunjuk "Pindai QR stiker siswa, atau pilih dari daftar, untuk memilih siswa." |
| 3 | Tekan **Lanjut ke siswa berikutnya yang belum punya UID**. | Siswa pertama tanpa UID tampil **besar** dengan nama, rombel, dan foto (siswa A) atau huruf inisial (yang tanpa foto). Baris siswa itu berlatar biru. Kursor ada di kolom bacaan. |
| 4 | Ketik atau tempel UID bebas pertama (10 angka) di kolom bacaan, lalu tekan **Enter**. | Pesan hijau "UID … tersimpan untuk <nama>." Layar langsung pindah ke siswa berikutnya yang belum punya UID, **melompati siswa B** yang sudah punya UID. Kolom bacaan kosong dan kursor tetap di sana. Di tabel, UID siswa tadi sudah terisi. |
| 5 | **Pesan lama hilang.** Sesudah nomor 4 (pesan hijau masih tampil), ketik UID milik siswa B (`0000000111`) untuk siswa yang sedang terpilih, lalu Enter. | Muncul pesan **merah** "UID ini sudah dipakai <siswa B> (rombel …)…". Pesan hijau lama **hilang**, tidak tampil bersama pesan merah. Siswa terpilih tidak berubah dan tidak ada UID baru tersimpan. |
| 6 | **UID milik siswa aktif lain ditolak, bukan ditawarkan.** Ulangi nomor 5 dengan UID siswa aktif mana pun dari rombel lain. | Selalu **ditolak** dengan pesan merah menyebut pemiliknya dan nama rombelnya. Tidak ada tombol Konfirmasi atau tawaran pindahkan, dan kartu pemilik asli tetap aktif. |
| 7 | **Pemilik UID menjadi Lulus.** Pilih siswa lain (mis. siswa B) di Siswa, ubah statusnya menjadi **Lulus** (kartunya terlepas otomatis dengan keterangan "Dilepas otomatis karena status siswa menjadi Lulus."). Kembali ke Daftar UID, pilih siswa tanpa UID, lalu ketik UID bekas siswa B yang sudah Lulus, Enter. | UID **langsung tersimpan**, tanpa tawaran: pesan hijau "UID … tersimpan untuk …". Tawaran "Pindahkan" **tidak** muncul, karena kartu pemilik lama sudah nonaktif dan UID-nya bebas. Di Presensi → Kartu Presensi, kartu lama berstatus nonaktif dengan alasan Lulus. (Tawaran "Pindahkan" hanya muncul kalau ada kartu yang masih aktif milik siswa yang sudah tidak aktif, keadaan yang tidak terjadi lewat alur normal; itu dicakup PHPUnit, bukan uji manual.) |
| 8 | **Tawaran ganti.** Pilih siswa yang **sudah punya UID** (mis. siswa dari nomor 4; siswa B sudah Lulus di nomor 7 dan tidak tampil lagi) lewat tombol **Pilih** di tabel. Ketik UID bebas lain, lalu Enter. | Muncul kotak kuning "Ganti UID lama?" berisi nama siswa, UID baru, dan "UID lama …; akan diganti." Pesan hijau lama hilang. Belum ada yang berubah di tabel. |
| 9 | Pada tawaran nomor 8, tekan **Batal**. | Kotak tawaran hilang, kolom bacaan kosong dan terfokus, siswa tetap terpilih. UID lama masih sama di tabel. |
| 10 | Ulangi nomor 8, lalu tekan **Konfirmasi**. | Pesan hijau "UID … tersimpan untuk …". UID siswa di tabel berganti ke yang baru. Di Presensi → Kartu Presensi, kartu lama nonaktif dengan alasan Diganti. |
| 11 | **Konfirmasi basi.** Ulangi nomor 8 sampai kotak tawaran tampil. Di tab browser lain, buka Presensi → Kartu Presensi dan **nonaktifkan** kartu lama siswa itu. Kembali ke tab Daftar UID, tekan **Konfirmasi**. | Pesan merah "Keadaan kartu berubah sejak konfirmasi diminta. Tidak ada kartu yang ditutup; tempelkan kartu lagi untuk memeriksa ulang." Kotak tawaran hilang, siswa tetap terpilih, kursor kembali ke kolom bacaan, dan tidak ada kartu baru. Tidak ada pesan hijau lama. |
| 12 | **Akhir daftar.** Pilih rombel, lalu berulang kali isi UID siswa terakhir yang belum punya UID. Lalu ulangi pada rombel lain yang siswanya yang tersisa ada **di depan** siswa terpilih. | Kalau semua siswa sudah punya UID: tampil "Selesai. Semua siswa di rombel … sudah punya UID." Kalau masih ada yang di depan: tampil "Akhir daftar tercapai. Masih ada N siswa yang belum punya UID…"; tekan **Lanjut ke siswa berikutnya yang belum punya UID** untuk mulai dari awal. |
| 13 | **Ganti siswa, rombel, dan mode membersihkan pesan.** Sesudah pesan hijau tampil, pilih siswa lain lewat **Pilih**; ulangi dengan ganti rombel, dan dengan pindah ke tab **Guru dan staf**. | Pesan hijau (dan pesan merah) lama hilang pada setiap perpindahan. |
| 14 | **Tab Guru dan staf.** Tekan **Guru dan staf**, ketik sebagian nama atau NIP di kotak **Cari guru atau staf**, pilih nama dari hasil, ketik UID bebas, lalu Enter. | Hasil cari hanya memuat guru/staf aktif (maksimal 20). Guru terpilih tampil besar. Sesudah Enter tampil "UID … tersimpan untuk …"; pilihan dikosongkan (tidak pindah ke orang lain) dan kolom cari kosong. UID guru yang sama dengan milik guru aktif lain ditolak dengan pesan "UID ini sudah dipakai …". |
| 15 | **UID tidak sah.** Pilih seorang siswa, ketik `12AB345678` (berisi huruf, bacaan heksadesimal), lalu Enter; ulangi dengan `12345` (terlalu pendek). | Pesan merah "UID hanya boleh berisi angka 0–9…" untuk yang pertama dan "UID harus tepat 10 angka, bacaan ini 5 angka." untuk yang kedua. Tidak ada yang tersimpan dan kursor kembali ke kolom bacaan. |
| 16 | Tekan Enter di kolom bacaan yang kosong, dan ketik UID tanpa memilih siswa. | Kolom kosong: tidak terjadi apa-apa. UID tanpa pilihan: pesan merah "Pilih siswa dulu (pindai QR stiker atau cari)" (untuk guru: "Pilih guru atau staf dulu (cari nama atau NIP)"). |

## Kamera

Menyusul (bagian b): pindai QR stiker siswa dengan kamera untuk memilih
siswa, tombol kamera, izin kamera, dan https. Belum ada langkah yang
dijalankan; halaman saat ini dipakai tanpa kamera.

Catat hasil setiap nomor (lolos/gagal, dan apa yang terlihat kalau gagal)
di laporan tugas yang mengubah halaman ini.
