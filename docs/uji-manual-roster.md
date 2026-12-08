# Uji manual cetak roster

Tata letak PDF roster ada di `resources/views/cetak/roster.blade.php` (dengan
`roster-legenda.blade.php` dan `roster-keterangan.blade.php`), digambar
`App\Domains\Academic\Services\PdfRoster` (dompdf). PHPUnit sudah memeriksa
ukuran kertas, ukuran huruf, satu halaman atau pecah per hari, kertas yang
tidak muat, dan tanda tangan yang tidak terpisah dari legenda. Yang tidak
bisa diperiksa PHPUnit adalah tampilannya. Jalankan daftar ini setiap kali
templat itu diubah, dan sebelum roster pertama dicetak untuk ditempel.

## Pratinjau cepat tanpa data

Untuk melihat tata letak tanpa menyiapkan data, jalankan di komputer lokal
(ditolak di production, tidak menyentuh database):

```
php artisan simas:contoh-cetak-roster --kertas=f4-tegak
```

Perintah ini menggambar tiruan roster kertas sekolah (9 rombel, 6 hari,
moving class XI dan XII, P5 hari Sabtu, 25 guru bernama rekaan, 21 mapel)
dengan templat dan PdfRoster yang sungguhan, lalu mencetak path PDF-nya
(`storage/app/private/contoh/roster-contoh-f4-tegak.pdf`), ukuran huruf,
dan jumlah halaman. Pilihan `--kertas`: `f4-tegak`, `a4-tegak`,
`f4-mendatar`, `a4-mendatar`. Pratinjau ini tidak menggantikan daftar uji
di bawah, yang memakai roster sungguhan.

## Persiapan

1. Masuk sebagai **super admin** (hanya super admin yang boleh membuka
   Pengaturan Sekolah). Di **Pengaturan Sekolah → Cetak**, isi kepala
   sekolah, tempat tanda tangan, baris kop, dan logo instansi. Pastikan logo
   sekolah juga terisi. Kepala sekolah dan tempat tanda tangan wajib; tanpa
   keduanya cetak ditolak.
2. Keluar, lalu masuk sebagai **operator** untuk langkah-langkah berikutnya.
3. Pastikan setiap guru di roster punya **kode** (nomor guru) di halaman
   Guru dan Staf, dan mapel punya **urutan** di halaman Mata Pelajaran
   (kode huruf cetak mengikuti urutan itu).
4. Siapkan roster yang memuat kelompok mapel pilihan dan satu mapel
   berjenis Kegiatan (misalnya P5) di beberapa rombel dan jam berurutan.

## Daftar uji

| No | Langkah | Hasil yang diharapkan |
|---:|---|---|
| 1 | Di **Roster Pelajaran**, tekan **Cetak PDF** pada versi yang berlaku. | Pilihan kertas berurutan F4 tegak, A4 tegak, F4 mendatar, A4 mendatar; yang terpilih adalah kertas pertama yang muat. |
| 2 | Tekan **Unduh PDF** dengan F4 tegak. | File `roster-ganjil-…-mulai-….pdf` terunduh. Kop memuat logo instansi di kiri, logo sekolah di kanan, baris kop, nama sekolah huruf besar, alamat, dan NPSN. |
| 3 | Buka PDF dari langkah 2. | Kertas tegak, satu tabel seminggu dalam satu halaman, tidak keluar dari tepi kertas. Nama hari ditulis tegak (diputar) di kolom paling kiri; jam ke- dalam angka Romawi (I, II, …). Upacara dan istirahat menjadi baris dengan pukul dan labelnya. Kepala kolom "KELAS X" dan seterusnya di atas rombelnya. |
| 4 | Periksa sel di PDF yang sama. | Sel pelajaran berisi kode huruf dan nomor guru ("D20"). Kelompok mapel pilihan tertulis "nama (nomor guru)", misalnya "BIO 1 (25)", di kolom rombel yang siswanya ikut; kolom rombel lain di jam itu yang siswanya juga ikut kelompok bertuliskan "MC". Kegiatan menjadi kotak gabungan bertuliskan kode SIMAS-nya ("P5") tanpa nomor guru, menutup rombel dan jam yang dicakupnya. |
| 5 | Periksa kolom kanan. | KODE MAPEL berisi huruf pelajaran urut ("A. Pendidikan Agama", …) lalu kode Kegiatan ("P5. …"), disusul KODE GURU, kotak QR kosong, dan tanda tangan (tempat, tanggal hari ini, Kepala Sekolah, nama bergelar, NIP). |
| 6 | Periksa keterangan di bawah tabel. | Keterangan menjelaskan "D20", kelompok, "MC", dan kotak Kegiatan dengan kata-kata, lalu kotak warna per kelas. |
| 7 | Cetak satu halaman ke printer **hitam-putih** (atau fotokopi hasil cetak berwarna). | Semua teks hitam tetap terbaca di atas warna. Jenis sel (pelajaran, kelompok, MC, Kegiatan) tetap bisa dibedakan dari isinya tanpa melihat warna. |
| 8 | Cetak lagi dengan A4 tegak, lalu cetak ke printer. | Ukuran A4 tegak, satu halaman, tulisan sel masih terbaca dari jarak satu meter. |
| 9 | Cetak roster yang sangat panjang (banyak jam per hari) dengan F4 tegak. | Kalau seminggu tidak muat satu halaman, setiap hari menjadi tabel sendiri yang utuh dalam satu halaman dengan kepala kolomnya; kode mapel, kode guru, dan tanda tangan berdampingan di bawah tabel terakhir. |
| 10 | Pada data uji dengan sangat banyak rombel (misalnya 27), buka modal **Cetak PDF**. | Kertas tegak tampil nonaktif dengan alasannya, misalnya "F4 tegak: terlalu lebar untuk 27 rombel", dan tidak bisa dipilih; yang terpilih adalah kertas mendatar pertama yang muat. |
| 11 | Cetak sebuah **draf** dari **Lihat Jadwal**. | File `roster-…-draf.pdf`; di bawah judul tertulis "DRAF · belum diterbitkan". |
| 12 | Kosongkan kode seorang guru yang ada di roster, lalu cetak lagi. | Semua kertas aktif di modal; setelah **Unduh PDF** tidak ada unduhan dan muncul notifikasi merah yang menyebut nama guru itu. |
| 13 | Sebagai super admin, kosongkan tempat tanda tangan; lalu sebagai operator cetak lagi. | Tidak ada unduhan; muncul notifikasi merah "Tempat tanda tangan belum diatur. Isi tempat tanda tangan di Pengaturan Sekolah." |
