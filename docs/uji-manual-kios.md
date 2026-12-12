# Uji manual kios presensi

Logika browser kios (antrean scan, penyembunyian hasil lama, nada, jam,
penanganan sesi dan galat, fokus) ada di `resources/views/filament/pages/kios-presensi/skrip.blade.php`,
dan logika kamera ada di `resources/views/filament/kamera-qr/skrip.blade.php`
(`window.kameraQr`, dipakai bersama kios dan halaman Isi jurnal).
Keduanya tidak tercakup PHPUnit. Jalankan daftar ini setiap kali file itu, view kios,
`App\Filament\Pages\KiosPresensi`, atau isi `public/vendor/kios-qr/` diubah, dan
sebelum kios dipasang di sekolah.

Sebagian bagian kamera juga diuji otomatis di Edge headless dengan kamera
palsu yang menampilkan QR: `scripts/uji-kamera-kios.ps1` (jalankan dengan
`powershell -ExecutionPolicy Bypass -File scripts\uji-kamera-kios.ps1`;
`-Sumber <commit>` menjalankan uji yang sama terhadap skrip di commit itu).
Skrip itu membuktikan kamera menyala dan QR terbaca lalu masuk antrean
dengan kode yang benar (K2, K3, K4, K6), Matikan menghentikan semua track
(K14 sebagian), izin ditolak (K8), dan pembaca `.wasm` gagal dimuat (K9).
Uji otomatis itu **tidak menggantikan** daftar di bawah: hanya yang manual
yang menguji kamera sungguhan, HP, https, dan tampilan.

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

## Kamera QR

Kamera hanya bisa dipakai di alamat **https://** (staging/produksi) atau
`localhost`. Di situs lokal `http://…` jalankan hanya nomor K7. Siapkan kartu
QR siswa C yang dicetak atau ditampilkan di HP lain.

| No | Langkah | Hasil yang diharapkan |
|---:|---|---|
| K1 | **Jenis file pembaca (sekali per server, dan sesudah setiap deploy yang mengubah `public/.htaccess`).** Di staging, buka F12 → tab **Network**, centang **Disable cache**, muat ulang halaman, tekan **Nyalakan kamera**, lalu klik baris `zxing-wasm-3.1.8.reader.wasm`. **Disable cache** wajib karena respons lama disimpan browser sampai 86400 detik (24 jam), sehingga tanpa itu yang terlihat bisa jenis file sebelum deploy. | Status **200** dan *Response Headers* `Content-Type: application/wasm` (dari aturan `AddType` di `public/.htaccess`). Kalau berbeda (mis. `text/plain` atau `application/octet-stream`), pastikan dulu `public/.htaccess` di server sudah memuat blok `<IfModule mod_mime.c>` (lihat langkah 4 `docs/pemasangan-hostinger.md`), lalu catat dan laporkan. |
| K2 | Tekan **Nyalakan kamera**, izinkan kamera kalau ditanya. | Tampil "Menyiapkan kamera…", lalu gambar kamera. Tombol berubah menjadi **Matikan kamera**. |
| K3 | Tunjukkan QR siswa C ke kamera, tahan diam ±1 detik. | Hasil siswa C tampil seperti scan biasa (nama, foto kalau ada, rombel, status), dengan nada yang sama. Sesudah hasil tampil, tombol **Matikan kamera** masih ada dengan tulisan yang sama, gambar kamera tetap jalan, dan (kalau ada dua kamera) daftar kamera masih berisi semua kamera. |
| K4 | Biarkan QR yang sama tetap di depan kamera 15 detik. | Tidak ada scan baru selama QR tetap terlihat. Di Presensi Harian hanya ada satu scan siswa C. |
| K5 | Jauhkan QR selama lebih dari 3 detik, lalu tunjukkan lagi, setidaknya 10 detik sesudah scan pertama. | Terbaca lagi dan tampil kartu biru "Sudah tercatat". |
| K6 | **Bersamaan:** saat kamera menyala, tempelkan kartu RFID siswa A, lalu segera tunjukkan QR siswa C (yang belum tercatat hari ini) ke kamera. | Keduanya tercatat, berurutan, lewat antrean yang sama. |
| K7 | Buka kios di alamat **http://** (bukan https, bukan localhost), lalu tekan **Nyalakan kamera**. | Pesan kuning "Kamera hanya bisa dipakai di alamat https://…". Kartu dan pemindai tetap bisa dipakai. |
| K8 | Di pengaturan situs browser, blokir kamera untuk alamat kios, muat ulang, lalu tekan **Nyalakan kamera**. | Pesan "Izin kamera ditolak…". Tidak ada gambar kamera. Scan RFID tetap jalan. |
| K9 | **Pembaca gagal dimuat.** F12 → tab **Network** → klik kanan baris `zxing-wasm-3.1.8.reader.wasm` → **Block request URL**, muat ulang, lalu tekan **Nyalakan kamera**. Sesudah selesai, buka lagi blokirnya. | Pesan "Pembaca QR gagal dimuat dari server, jadi kamera tidak dinyalakan…". Kamera **tidak** tampil menyala, dan lampu kamera tidak menyala. |
| K10 | **Ingat per perangkat.** Dengan kamera menyala, muat ulang halaman. Lalu Matikan kamera dan muat ulang lagi. | Kamera menyala sendiri sesudah muat ulang pertama, dan tetap mati sesudah muat ulang kedua. |
| K11 | **Hemat daya.** Dengan kamera menyala, buka tab atau jendela lain sampai kios tidak terlihat sama sekali, tunggu 10 detik, lalu tampilkan kios lagi. | Selama kios tidak terlihat, lampu kamera mati. Saat terlihat lagi, kamera menyala sendiri. |
| K12 | **Dua kamera** (laptop dengan kamera USB, atau HP): (a) pilih kamera lain di daftar sebelah tombol kamera, lalu segera tempelkan kartu RFID siswa A. (b) Klik daftar kamera tanpa memilih apa pun, tunggu 12 detik, lalu tempelkan kartu RFID siswa A lagi. (c) Muat ulang. | (a) Gambar berpindah ke kamera yang dipilih, dan scan RFID tercatat (fokus sudah kembali ke kolom kartu). (b) Sesudah ±10 detik daftar menutup sendiri dan scan RFID tercatat. (c) Pilihan kamera tetap dipakai. Daftar tidak muncul kalau hanya ada satu kamera. |
| K13 | **HP tegak.** Buka kios di HP (https), nyalakan kamera, lalu scan QR. Ketuk bagian kosong layar dan tombol **Layar penuh**. | Semua tombol terlihat tanpa geser ke samping. Keyboard layar **tidak** muncul. Gambar kamera, kartu hasil, dan petunjuk "Kartu ketinggalan? Catat lewat Presensi Harian dengan akun Anda." terbaca utuh. |
| K14 | **Matikan dari pesan galat.** Di alamat http:// (seperti K7) tekan **Nyalakan kamera**, lalu tekan tombol yang kini bertulisan **Matikan kamera**, lalu muat ulang. | Pesan kuning hilang dan tombol kembali **Nyalakan kamera**. Sesudah muat ulang pesan tidak muncul lagi. |
| K15 | **Matikan-nyalakan cepat.** Di staging, F12 → tab **Network** → *Throttling* **Slow 4G**, centang *Disable cache*, muat ulang. Tekan tombol kamera cepat 5 kali (berakhir "Matikan kamera"), tunggu 20 detik. Lalu tekan sekali lagi (berakhir mati), tunggu 5 detik. | Sesudah 5 kali: satu gambar kamera, QR terbaca. Sesudah 6 kali: lampu kamera mati. |

Catat hasil setiap nomor (lolos/gagal, dan apa yang terlihat kalau gagal)
di laporan tugas yang mengubah kios.
