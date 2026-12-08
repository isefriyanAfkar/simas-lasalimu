# Uji manual cetak roster

Tata letak PDF roster ada di `resources/views/cetak/roster.blade.php`, digambar
`App\Domains\Academic\Services\PdfRoster` (dompdf). PHPUnit sudah memeriksa
ukuran kertas, hari yang utuh dalam satu halaman, dan tanda tangan yang
tidak terpisah dari legenda. Yang tidak bisa diperiksa PHPUnit adalah
tampilannya. Jalankan daftar ini setiap kali templat itu diubah, dan
sebelum roster pertama dicetak untuk ditempel.

## Persiapan

1. Masuk sebagai **super admin** (hanya super admin yang boleh membuka
   Pengaturan Sekolah). Di **Pengaturan Sekolah → Cetak**, isi kepala
   sekolah, tempat tanda tangan, baris kop, dan logo instansi. Pastikan logo
   sekolah juga terisi. Kepala sekolah dan tempat tanda tangan wajib; tanpa
   keduanya cetak ditolak.
2. Keluar, lalu masuk sebagai **operator** untuk langkah-langkah berikutnya.
3. Pastikan setiap guru di roster punya **kode** (nomor guru) di halaman
   Guru dan Staf.

## Daftar uji

| No | Langkah | Hasil yang diharapkan |
|---:|---|---|
| 1 | Di **Roster Pelajaran**, tekan **Cetak PDF** pada versi yang berlaku, pilih F4, lalu **Unduh PDF**. | File `roster-ganjil-…-mulai-….pdf` terunduh. Kop memuat logo instansi di kiri, logo sekolah di kanan, baris kop, nama sekolah huruf besar, alamat, dan NPSN. |
| 2 | Buka PDF dari langkah 1. | Kertas mendatar. Setiap hari utuh dalam satu halaman, dengan kepala kolom (Kelas, rombel, Pilihan) di setiap hari. Upacara dan istirahat tampil sebagai baris abu-abu bertuliskan jamnya. |
| 3 | Periksa sel di PDF yang sama. | Sel berisi kode mapel dan nomor guru ("MTK 3"); sel Pilihan berisi nama kelompok dan nomor guru ("PJOK 1·7"), satu kelompok per baris. Sel moving class berwarna ungu muda bertuliskan "MC". |
| 4 | Periksa halaman terakhir. | Legenda mapel, daftar nomor guru, keterangan MC, kotak QR kosong, dan tanda tangan (tempat, tanggal hari ini, Kepala Sekolah, nama bergelar, NIP) tidak terpisah halaman. |
| 5 | Cetak lagi dengan kertas A4, lalu cetak satu halaman ke printer. | Ukuran A4 mendatar, tulisan sel masih terbaca dari jarak satu meter. |
| 6 | Cetak sebuah **draf** dari **Lihat Jadwal**. | File `roster-…-draf.pdf`; di bawah judul tertulis "DRAF · belum diterbitkan". |
| 7 | Kosongkan kode seorang guru yang ada di roster, lalu cetak lagi. | Tidak ada unduhan; muncul notifikasi merah yang menyebut nama guru itu. |
| 8 | Sebagai super admin, kosongkan tempat tanda tangan; lalu sebagai operator cetak lagi. | Tidak ada unduhan; muncul notifikasi merah "Tempat tanda tangan belum diatur. Isi tempat tanda tangan di Pengaturan Sekolah." |
