# Uji manual kios presensi

Logika browser kios (antrean scan, penyembunyian hasil lama, nada, jam,
penanganan sesi dan galat, fokus) ada di `resources/views/filament/pages/kios-presensi/skrip.blade.php`
dan tidak tercakup PHPUnit. Jalankan daftar ini setiap kali file itu, view kios,
atau `App\Filament\Pages\KiosPresensi` diubah, dan sebelum kios dipasang di
sekolah.

## Persiapan

1. Masuk sebagai operator. Pastikan **Presensi berlaku mulai** sudah terisi
   (hari ini atau sebelumnya) dan jam presensi hari ini sedang berjalan
   (sesudah *Mulai masuk*).
2. Daftarkan dua kartu RFID untuk dua siswa berbeda (siswa A dan siswa B),
   dan buat satu kartu QR untuk siswa C. Keduanya di Presensi → Kartu Presensi.
3. Siapkan satu kartu RFID yang **tidak** terdaftar.
4. Masuk di laptop kios dengan akun Perangkat Presensi (akun perangkat selalu
   diingat, walaupun kotak **Ingat saya** tidak dicentang),
   lalu tekan **Layar penuh**. Nyalakan pengeras suara.

Setiap hasil seharusnya tampil sekitar 6 detik, lalu layar kembali ke
"Tempelkan kartu atau pindai QR".

## Daftar uji

| No | Langkah | Hasil yang diharapkan |
|---:|---|---|
| 1 | Tempelkan kartu siswa A. | Kartu hijau berisi nama, foto (kalau ada), rombel, status "Tepat waktu" atau "Terlambat N menit", dan jam. Terdengar dua nada tinggi naik. |
| 2 | Tempelkan kartu siswa A sekali lagi. | Kartu **biru** "Sudah tercatat". Terdengar **satu nada sedang**, berbeda dari langkah 1. Tidak ada catatan baru di Presensi Harian. |
| 3 | Tempelkan kartu yang tidak terdaftar. | Kartu merah "Ditolak", dengan pesan "Kartu tidak dikenal." Terdengar tiga dengung rendah. |
| 4 | **Scan cepat beruntun:** tempelkan kartu siswa B, lalu segera (dalam 1 detik) pindai QR siswa C. | Kedua scan tercatat, berurutan. Hasil B tampil minimal sekitar 1,5 detik, lalu hasil C. Tidak ada scan yang hilang; periksa Presensi Harian: B dan C sama-sama ada. |
| 5 | Saat hasil siswa A dari langkah 2 masih tampil, tempelkan kartu siswa B. | Kartu hasil A langsung hilang dan tampil "Memproses…", lalu hasil B. Hasil A tidak pernah tampil bersama atau sesudah scan B dikirim. |
| 6 | Klik di luar layar (misalnya di bilah atas), lalu tempelkan kartu siswa A. | Scan tetap masuk (kolom tersembunyi mengambil fokus kembali dalam 1 detik). |
| 7 | **Sesi habis (uji cepat).** (a) Muat ulang kios dengan **Ctrl+Shift+R**. (b) Tekan **F12** → tab **Console**, ketik `document.documentElement.dataset.kiosSesi` lalu Enter. (c) Pindah ke tab **Application** → **Storage** → **Cookies** → alamat situs; klik kanan baris yang namanya berakhiran **`-session`** (di lokal `simas-session`) → **Delete**. Jangan hapus `remember_web_…` dan jangan pilih *Clear all*. (d) Tutup F12, klik halaman kios sekali, lalu tempelkan kartu siswa A. | (b) menampilkan `"aktif"`; kalau `undefined`, penanganan sesi tidak terpasang: catat dan hentikan uji ini. Di **HTTP** (situs lokal `http://…`): halaman memuat ulang sendiri dalam 1–2 detik **tanpa** jendela "This page has expired", tetap masuk sebagai perangkat, dan menampilkan "Sesi diperbarui. Ulangi scan."; scan berikutnya tercatat normal. Di **HTTPS** (staging/produksi): tidak ada muat ulang; scan langsung tercatat, karena Laravel 13 meloloskan permintaan dari situs yang sama lewat header `Sec-Fetch-Site`, dan cookie `remember_web_…` memulihkan sesi. Kartu yang ditempelkan selama halaman memuat ulang, termasuk yang masih mengantre, **tidak** tercatat dan harus ditempelkan lagi; itulah arti pesan "Ulangi scan". |
| 7b | **Laptop tertidur lalu bangun.** Tutup layar laptop lebih lama dari masa sesi (`SESSION_LIFETIME`, mis. 2 jam lebih), buka kembali, lalu tempelkan kartu. | Sama dengan nomor 7. Selain itu, begitu halaman terlihat lagi, kios langsung menghubungi server, jadi muat ulang (di HTTP) biasanya sudah terjadi sebelum kartu ditempelkan. |
| 8 | **Server dimatikan sebentar:** hentikan web server (atau putuskan jaringan laptop kios), tempelkan kartu siswa B, lalu nyalakan lagi dan tempelkan kartu siswa B. | Saat server mati: kartu merah "Gagal" dengan pesan "Tidak terhubung ke server. Ulangi scan." dan nada tolak. **Tidak ada** jendela galat Livewire yang menutupi layar. Setelah server hidup: scan tercatat normal tanpa perlu menyentuh laptop. |
| 9 | **Jam saat jendela tidak dilihat.** (a) Catat jam di pojok kanan atas kios dan jam sekolah sebenarnya (mis. jam HP). (b) Buka jendela atau tab lain sehingga kios **tidak terlihat sama sekali** (di dua layar: jendela lain dimaksimalkan di atas kios, atau kios diminimalkan), lalu tunggu **2 menit**. (c) Tampilkan kios lagi dan langsung lihat jam. (d) Biarkan kios terlihat 1 menit lagi. | (a) jam kios sama dengan jam sekolah (WITA/WIB/WIT sesuai Pengaturan Sekolah), walaupun jam atau zona waktu laptop berbeda. (c) begitu kios terlihat, jam langsung menunjukkan menit yang benar (paling lambat 1 detik), tidak tertinggal 2 menit. (d) menit berganti tepat waktu sambil kios terlihat. Tidak ada galat. |
| 10 | Tekan **Keluar**. | Kembali ke halaman masuk. |

Catat hasil setiap nomor (lolos/gagal, dan apa yang terlihat kalau gagal)
di laporan tugas yang mengubah kios.
