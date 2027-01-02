# Uji manual Buku Tamu

PHPUnit sudah memeriksa aturannya: isian wajib, pilihan tak dikenal, batas
kiriman per jaringan, jebakan bot, kiriman ganda, formulir ditutup, dua
alamat lama, sesi kedaluwarsa, hak akses, tanda sampah, rekap, dan isian
HTML atau SQL yang tampil sebagai teks. Yang tidak bisa diperiksa PHPUnit:
**HP sungguhan**, pemindaian QR, dan tampilan poster serta PDF saat dicetak.

**Cara mengisi:** setiap langkah punya kalimat **Hasil**. Bila yang tampil
berbeda, langkah itu **tidak dicentang**; catat teks yang tampil apa adanya.

## Prasyarat

- Backup database dev ke luar folder repo, migrate (satu migration tabel dan
  satu settings migration), lalu seeder izin:

  ```
  mariadb-dump -u root -p simas_lasalimu_dev > /d/backup/dev-sebelum-buku-tamu.sql
  php artisan migrate
  php artisan db:seed --class=PeranDanIzinSeeder
  ```
- Supaya HP bisa membuka laptop: HP dan laptop di WiFi yang sama, cari alamat
  IP laptop (`ipconfig`), lalu jalankan di PowerShell (tanpa mengubah `.env`;
  izinkan bila Windows Firewall bertanya):

  ```
  $env:APP_URL = 'http://IP-LAPTOP:8001'
  php artisan serve --host=0.0.0.0 --port=8001
  ```
  Buka aplikasi di laptop juga lewat alamat itu. Peringatan "APP_URL belum
  berupa alamat https" di halaman pengaturan wajar pada uji lokal.
- Pengaturan Sekolah sudah berisi nama, logo, dan kepala sekolah (guru aktif
  yang punya akun). Siapkan akun operator, kepala sekolah, dan guru biasa.

## Langkah

### A. Tamu (HP sungguhan)

- [ ] 1. Masuk sebagai **operator**, buka Buku Tamu > Pengaturan Buku Tamu,
  tekan "Poster QR (PDF)". **Hasil:** satu halaman, memuat nama dan logo
  sekolah, QR, petunjuk empat langkah, dan alamat yang berakhir `/tamu`.
- [ ] 2. Pindai QR (dari cetakan atau layar) dengan kamera HP. **Hasil:**
  formulir terbuka tanpa login, tidak bisa digeser ke samping.
- [ ] 3. Pilih "Orang tua/wali siswa". **Hasil:** muncul "Nama siswa" dan
  "Kelas siswa", kolom "Asal atau instansi" hilang. Tekan "Kirim" dengan
  kolom kosong: pesan merah berbahasa Indonesia di bawah tiap kolom wajib.
- [ ] 4. Lengkapi; di "Keperluan" ketik `<b>rapor</b> ' OR 1=1 --`, kirim.
  **Hasil:** halaman terima kasih tanpa data tamu lain.
- [ ] 5. Tekan tombol kembali HP lalu "Kirim" lagi (isian sama). **Hasil:**
  halaman terima kasih; di Daftar Tamu tetap **satu** baris.
- [ ] 6. Di HP buka `/tamu/khusus`, lalu `/tamu/umum`. **Hasil:** yang pertama
  membuka formulir dengan "Dinas atau pengawas" terpilih; yang kedua membuka
  formulir biasa. Kirim satu isian Dinas.

### B. Operator

- [ ] 7. Buka Buku Tamu > Daftar Tamu di laptop, jendela selebar 1280 px.
  **Hasil:** tabel tidak perlu digeser ke samping; tiap baris punya satu
  tombol menu (tiga titik). Isian langkah 4 tampil apa adanya sebagai teks
  (tag `<b>` terbaca, tidak menebalkan huruf); golongan Dinas "Khusus",
  lainnya "Umum". Menu > "Lihat" memuat "Nomor tamu" (`Tamu #…`), nomor HP,
  dan saran.
- [ ] 8. Saring menurut tanggal hari ini dan golongan Khusus. **Hasil:** hanya
  baris Khusus hari ini; "Filter aktif" menyebut kedua tanggal dan golongan,
  dan angka di ikon saringan ikut menghitungnya. Ganti tanggalnya ke bulan
  depan: pesannya "Tidak ada tamu yang cocok dengan saringan".
- [ ] 9. Menu > "Ubah golongan" satu baris, lalu "Tandai sampah" satu baris
  lain. Baris sampah hilang dari daftar; di saringan pilih "Tanda: Hanya
  sampah", lalu "Batalkan tanda sampah" baris itu. **Hasil:** ketiga dialog
  menyebut nama tamu, tanggal, dan jam (WITA); golongan dan tanda berubah, dan
  baris yang dipulihkan kembali ke daftar biasa.
  Log Aktivitas (super admin) menampilkan `golongan: umum → khusus` (atau
  sebaliknya) pada objek `Tamu #…` yang sama dengan "Nomor tamu", tanpa nama,
  nomor HP, atau isi formulir.
- [ ] 10. Buka Rekap Buku Tamu, unduh PDF. **Hasil:** jumlah kunjungan dan
  orang per golongan cocok dengan Daftar Tamu tanpa baris sampah; PDF memuat
  daftar tamu tanpa nomor HP dan saran (paling banyak 300 tamu, dengan
  catatan bila lebih; keperluan dipotong 150 huruf).
- [ ] 11. Di Pengaturan Buku Tamu tekan "Tutup formulir", muat ulang di HP.
  **Hasil:** pesan sopan bahwa buku tamu ditutup. Buka kembali: formulir
  tampil lagi.

### C. Hak akses dan sesi

- [ ] 12. Masuk sebagai **kepala sekolah** (panel guru). **Hasil:** menu Daftar
  Tamu dan Rekap Buku Tamu ada, tanpa aksi ubah golongan atau sampah; PDF
  bisa diunduh.
- [ ] 13. Masuk sebagai **guru biasa**, buka `/guru/daftar-tamu` dan
  `/guru/rekap-buku-tamu`. **Hasil:** 403; menunya tidak ada.
- [ ] 14. Biarkan formulir terbuka di HP lebih dari 2 jam, lalu kirim.
  **Hasil:** isian tersimpan, atau formulir tampil lagi dengan pesan bahasa
  Indonesia dan isian yang tadi diketik; tekan "Kirim" sekali lagi, lalu
  halaman terima kasih. Tidak pernah halaman "419" atau formulir kosong tanpa
  pesan.
- [ ] 15. Di laptop, lewat alamat `http://IP-LAPTOP:8001`: buka `/tamu` di satu
  tab dan isi lengkap **tanpa** mengirim. Di tab lain (browser yang sama),
  masuk sebagai operator dan biarkan dasbor `/admin` terbuka. Kembali ke tab
  tamu, tekan "Kirim". **Hasil:** pesan "Halaman sudah terlalu lama
  terbuka…" dengan seluruh isian masih ada, dan belum ada baris baru di
  Daftar Tamu. Tekan "Kirim" lagi: halaman terima kasih, tepat **satu** baris.

### D. Jebakan bot

- [ ] 16. Di laptop, buka `/tamu`, isi lengkap, lalu di konsol browser (F12)
  jalankan `document.querySelector('[name=situs_web]').value = 'x'` dan tekan
  "Kirim". **Hasil:** halaman terima kasih seperti biasa; isian itu **tidak**
  ada di Daftar Tamu maupun Rekap, tetapi ada di saringan "Tanda: Hanya
  sampah" dan bisa dipulihkan. Log Aktivitas hanya menyebut `Tamu #…`.
