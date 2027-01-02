# Uji manual Halaman Depan

PHPUnit sudah memeriksa aturannya: bagian mana yang tampil atau hilang,
validasi tiap isian, hak akses, arah foto, pembuangan data lokasi dari foto,
statistik, dan sambutan saat kepala sekolah berganti. Yang tidak bisa
diperiksa PHPUnit: **HP sungguhan**, kamera, perilaku slide di browser, dan
pratinjau tautan di WhatsApp.

**Cara mengisi:** setiap langkah punya kalimat **Hasil**. Bila yang tampil
berbeda, langkah itu **tidak dicentang**; catat teks yang tampil apa adanya.

## Prasyarat

- Data yang dipakai adalah database contoh `simas_lasalimu_depan` (seluruhnya
  rekaan), di folder `D:\PROJECTS\simas-lasalimu-depan`:

  ```
  cd D:\PROJECTS\simas-lasalimu-depan
  php artisan serve --port=8002
  ```
  Bila port 8002 sudah dipakai, situsnya sudah berjalan.
- Alamat: `http://localhost:8002` (publik) dan `http://localhost:8002/admin`.
- Akun: `operator-contoh` (operator) dan `admin-contoh` (super admin). Sandi
  keduanya ada di `storage\app\private\sandi-contoh.txt`.
- Untuk HP: HP dan laptop di WiFi yang sama, cari alamat IP laptop
  (`ipconfig`), lalu jalankan di PowerShell lain (tanpa mengubah `.env`;
  izinkan bila Windows Firewall bertanya):

  ```
  cd D:\PROJECTS\simas-lasalimu-depan
  $env:APP_URL = 'http://IP-LAPTOP:8003'
  php artisan serve --host=0.0.0.0 --port=8003
  ```
- Dua berkas uji untuk unggahan yang harus ditolak:

  ```
  New-Item -ItemType Directory -Force D:\backup | Out-Null
  [IO.File]::WriteAllBytes('D:\backup\uji-besar.jpg', (New-Object byte[] 17000000))
  php -d memory_limit=-1 -r '$g = imagecreatetruecolor(6000, 4500); imagejpeg($g, ''D:/backup/uji-27mp.jpg'');'
  ```

## Langkah

### A. Pengunjung (laptop)

- [ ] 1. Buka `http://localhost:8002` tanpa login. **Hasil:** slide "Belajar
  dekat rumah, siap ke mana saja", empat kartu di bawahnya (Pendaftaran siswa
  baru berwarna kuning, Kontak sekolah, Isi Buku Tamu, Masuk SIMAS),
  sambutan kepala sekolah, angka 258 siswa, 35 guru, 9 rombel, 15.137 buku
  perpustakaan, pendaftaran, enam layanan, dan kontak. Tidak ada geser ke
  samping.
- [ ] 2. Diamkan 7 detik tanpa menyentuh tetikus di atas slide. **Hasil:**
  slide berganti sendiri dan titik kuning ikut pindah.
- [ ] 3. Tekan "Jeda", tunggu 10 detik, lalu tekan "Putar" dan pindahkan
  kursor ke luar slide. **Hasil:** selama dijeda slide diam; sesudah "Putar"
  berganti lagi.
- [ ] 4. Letakkan kursor di atas slide selama 10 detik, lalu keluarkan.
  **Hasil:** diam selama kursor di dalam, berputar lagi sesudah keluar.
- [ ] 5. Muat ulang, lalu tekan Tab sampai deretan slide atau salah satu
  tombolnya bergaris fokus; tekan panah kanan atau Enter pada titik.
  **Hasil:** slide diam selama fokus di dalamnya dan bisa dipindah dengan
  papan ketik.
- [ ] 6. Matikan Pengaturan Windows > Aksesibilitas > Efek visual > Efek
  animasi, muat ulang, tunggu 10 detik. **Hasil:** tombol "Jeda" tidak ada,
  slide tidak berputar sendiri, panah dan titik tetap memindahkan. Nyalakan
  lagi sesudahnya.
- [ ] 7. Di Edge, F12 > Ctrl+Shift+P > "Disable JavaScript", muat ulang.
  **Hasil:** tombol panah, titik, dan "Jeda" tidak tampil; keempat slide
  terbaca dengan menggeser ke samping di dalam slide; tautan menu tetap
  bekerja (kecilkan jendela: tombol "Menu" juga membuka). Aktifkan lagi
  sesudahnya.

### B. Pengunjung (HP sungguhan, alamat `http://IP-LAPTOP:8003`)

- [ ] 8. Buka situsnya. **Hasil:** tombol "Menu" membuka dan menutup; tidak
  bisa digeser ke samping di luar slide; gambar tidak gepeng.
- [ ] 9. Geser slide dengan jari ke kiri dan kanan. **Hasil:** pindah satu
  slide tiap geseran dan titik mengikuti.
- [ ] 10. Tekan nomor telepon, WhatsApp, email, lalu "Buka di Google Maps".
  **Hasil:** masing-masing membuka aplikasi telepon, WhatsApp, email, dan
  peta. (Nomor dan tautan contoh tidak menuju siapa pun; yang diperiksa
  aplikasinya terbuka.)

### C. Operator mengunggah foto

Untuk **mengganti** foto yang sudah ada, tekan tanda silang pada foto itu
dulu, baru pilih berkas baru. Menyeret berkas baru ke atas foto lama lalu
berkasnya ditolak membuat isian tampak kosong dan tombol "Simpan" diam; foto
lama tetap aman, cukup muat ulang halaman.

- [ ] 11. Dari **HP**, masuk sebagai operator, buka Pengaturan > Halaman
  Depan. Pada Slide 3 isi "Keterangan foto", pada "Foto" tekan "Jelajahi" dan
  **ambil foto langsung dari kamera** (posisi HP tegak, lalu ulangi mendatar),
  tekan "Simpan". **Hasil:** "Pengaturan berhasil disimpan"; di situs foto itu
  tampil pada slide 3 dengan arah yang benar, tidak miring dan tidak
  tercermin.
- [ ] 12. Di laptop, pada Slide 3 hapus fotonya (tanda silang), lalu pilih
  `D:\backup\uji-besar.jpg`. **Hasil:** muncul "Berkas terlalu besar" dan
  "Ukuran berkas maksimum adalah 15.4 MB". Tekan "Simpan": tersimpan tanpa
  foto di Slide 3; berkas besar itu tidak terpakai.
- [ ] 13. Pada isian foto Slide 3 yang kini kosong pilih
  `D:\backup\uji-27mp.jpg`, pastikan keterangannya terisi, tekan "Simpan".
  **Hasil:** di bawah isian muncul "Resolusi foto terlalu besar. Paling besar
  25 megapiksel. Perkecil foto itu atau turunkan resolusi kamera."; tidak ada
  yang tersimpan. Muat ulang halaman sesudahnya.

### D. Kepala sekolah diganti

- [ ] 14. Sebagai **super admin**, buka Pengaturan > Pengaturan Sekolah, pada
  bagian "Cetak" ganti "Kepala sekolah" menjadi Wa Ode Sitti Contoh, simpan.
  Muat ulang situs. **Hasil:** teks dan foto sambutan hilang, judul bagiannya
  menjadi "Sekolah dalam angka", angka tetap tampil, dan nama kepala sekolah
  lama tidak ada di halaman.
- [ ] 15. Sebagai **operator**, buka Halaman Depan. **Hasil:** di atas ada
  "Sedang tidak tampil di halaman depan" yang memuat "Teks sambutan:
  Disembunyikan karena diisi saat kepala sekolahnya berbeda dari yang
  sekarang. Ganti isian ini supaya tampil lagi." dan baris serupa untuk "Foto
  sambutan"; teks lama masih ada di isian. Ubah teks sambutannya sedikit,
  simpan, muat ulang situs: sambutan tampil dengan nama Wa Ode Sitti Contoh,
  S.Pd. dan kotak merah bernama sekolah sebagai pengganti foto.
- [ ] 16. Unggah foto tegak pada "Foto sambutan", simpan. **Hasil:** foto
  baru menggantikan kotak merah. (Bila kepala sekolah dikembalikan ke orang
  lama, sambutan tersembunyi lagi sampai isiannya diubah.)

### E. Pendaftaran

- [ ] 17. Sebagai operator, isi "Tanggal mulai" besok dan "Tanggal selesai"
  bulan depan, simpan. **Hasil:** kartu, slide, dan bagian pendaftaran
  menulis "Dibuka <tanggal besok>".
- [ ] 18. Isi mulai dan selesai dengan tanggal kemarin, simpan. **Hasil:**
  bagian pendaftaran hanya menulis "Sudah ditutup"; kartu, slide, dan menu
  "Pendaftaran" hilang; tombol slide pertama menjadi "Lihat layanan".

### F. Jebakan bot Buku Tamu (langkah 16 uji Buku Tamu)

- [ ] 19. Di laptop, dari halaman depan tekan "Isi Buku Tamu", isi lengkap,
  lalu di konsol browser (F12) jalankan
  `document.querySelector('[name=situs_web]').value = 'x'` dan tekan "Kirim".
  **Hasil:** halaman terima kasih seperti biasa; di `/admin` isian itu
  **tidak** ada di Daftar Tamu maupun Rekap, tetapi ada di saringan "Tanda:
  Hanya sampah" dan bisa dipulihkan. Log Aktivitas (super admin) hanya
  menyebut `Tamu #…`.

### G. Sesudah terpasang di staging

- [ ] 20. Kirim alamat situs ke obrolan WhatsApp sendiri. **Hasil:** muncul
  pratinjau berisi nama sekolah, satu kalimat deskripsi, dan foto. Langkah ini
  tidak bisa dicoba di laptop karena WhatsApp tidak bisa membuka alamat lokal.
