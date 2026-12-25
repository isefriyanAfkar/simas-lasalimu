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

- [ ] 7. Buka Buku Tamu > Daftar Tamu. **Hasil:** isian langkah 4 tampil apa
  adanya sebagai teks (tag `<b>` terbaca, tidak menebalkan huruf); golongan
  Dinas "Khusus", lainnya "Umum". "Lihat" memuat nomor HP dan saran.
- [ ] 8. Saring menurut tanggal hari ini dan golongan Khusus. **Hasil:** hanya
  baris Khusus hari ini.
- [ ] 9. "Ubah golongan" satu baris, lalu "Tandai sampah" satu baris lain.
  **Hasil:** golongan berubah; baris kedua bertanda "Sampah" dengan aksi
  "Batalkan tanda sampah". Log aktivitas (super admin) mencatat keduanya
  tanpa isi formulir.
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
  **Hasil:** isian tersimpan, atau kembali ke formulir dengan pesan bahasa
  Indonesia. Tidak pernah halaman "419".
