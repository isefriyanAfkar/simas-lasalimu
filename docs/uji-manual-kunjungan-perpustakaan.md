# Uji manual kunjungan perpustakaan

PHPUnit sudah memeriksa aturannya: hak akses, jeda 30 menit (sebelum dan
tepat sesudah), kartu tidak dikenal atau nonaktif, siswa dan guru/staf,
rombel dan tahun ajaran yang disalin, pembatalan beserta log, rekap, dan
"Belum dicatat". Yang tidak bisa diperiksa PHPUnit: tampilan di layar meja
petugas, **pembaca RFID sungguhan**, fokus kolom kartu, dan perilaku yang
butuh waktu berjalan sungguhan.

**Cara mengisi:** setiap langkah punya kalimat **Hasil**. Bila yang tampil
berbeda, langkah itu **tidak dicentang**; catat teks yang tampil apa adanya
sebagai temuan.

## Prasyarat

- Backup database dev ke luar folder repo, lalu migrate (satu migration baru:
  `create_kunjungan_perpustakaan_table`; tidak ada seeder baru):

  ```
  mariadb-dump -u root -p simas_lasalimu_dev > /d/backup/dev-sebelum-kunjungan.sql
  php artisan migrate
  ```
- Tahun ajaran aktif. Siapkan **Siswa A** dan **Siswa B** (aktif, punya
  rombel di tahun ajaran aktif, kartu presensi aktif), **Guru G** (PTK aktif
  dengan kartu aktif), dan satu kartu yang sudah **dinonaktifkan**.
- Petugas Perpustakaan sudah diatur di Pengaturan Perpustakaan. Masuk di
  jendela samaran: petugas (tendik), guru biasa, dan kepala sekolah.

## Langkah

### A. Akses

- [ ] 1. Masuk sebagai **petugas**. Menu Perpustakaan memuat "Kunjungan".
  Buka. **Hasil:** halaman terbuka; pilihan tujuan "Membaca buku" sudah
  terpilih dan kolom kartu langsung bisa diketik tanpa diklik.
- [ ] 2. Masuk sebagai **guru biasa** (bukan petugas) lalu buka alamat
  `/guru/kunjungan` langsung. **Hasil:** 403 (dilarang); menunya tidak ada.

### B. Mencatat

- [ ] 3. Sebagai petugas, pilih tujuan "Belajar atau mengerjakan tugas", tempel
  kartu **Siswa A**. **Hasil:** kotak hijau dengan nama Siswa A besar,
  keterangan "Siswa" + nama rombelnya, dan "Tercatat pukul HH.MM"; kolom
  kartu kosong dan fokus kembali sendiri; tujuan tetap "Belajar...".
- [ ] 4. **Tanpa mengklik kolom kartu:** klik tujuan "Meminjam atau
  mengembalikan buku", lalu langsung tempel kartu **Siswa B** (kartu fisik
  atau tempel dari papan klip). **Hasil:** kolom kartu sudah menyala (terfokus)
  tepat sesudah klik tujuan; kartu langsung tercatat dengan tujuan "Meminjam
  atau mengembalikan buku" (cek kolom Tujuan di tabel), tanpa angka kartu yang
  hilang. Lalu klik kolom "cari nama atau NIS" dan ketik beberapa huruf:
  fokus **tidak** dirampas kembali ke kolom kartu selama mengetik.
- [ ] 5. Pilih kembali tujuan "Belajar atau mengerjakan tugas", lalu tempel
  kartu **Guru G** dan **Siswa B** berturut-turut tanpa menyentuh tetikus.
  **Hasil:** keduanya tercatat dengan tujuan "Belajar..." tanpa memilih ulang;
  keterangan Guru G "Guru/staf". (Siswa B yang tadi tercatat di langkah 4
  belum 30 menit: kotak kuning "Sudah tercatat pukul ..." dan tidak ada baris
  baru; itu benar.)
- [ ] 6. Tempel kartu Siswa A lagi (belum 30 menit). **Hasil:** kotak kuning
  "Sudah tercatat pukul HH.MM" (pukul tap pertama); tabel di bawah **tidak**
  bertambah.
- [ ] 7. Tempel kartu yang dinonaktifkan, lalu ketik `0000000001`.
  **Hasil:** kotak merah "Kartu ini sudah dinonaktifkan." dan "Kartu tidak
  dikenal."; tidak ada baris baru.
- [ ] 8. Tanpa kartu: ketik sebagian nama atau NIS siswa di kolom cari, klik
  hasilnya. **Hasil:** tercatat dengan tujuan yang sedang terpilih; siswa
  nonaktif atau sudah keluar tidak muncul di hasil pencarian.

### C. Daftar dan pembatalan

- [ ] 9. Lihat tabel "Kunjungan hari ini". **Hasil:** urut terbaru di atas,
  kolom Pukul, Nama, Keterangan, Tujuan sesuai langkah 3-8.
- [ ] 10. Klik Batalkan pada baris Siswa A. **Hasil:** dialog menyebut nama
  dan jam, "Batalkan kunjungan Siswa A?" dan "Kunjungan pukul HH.MM WITA";
  kotak hasil milik Siswa A (hijau atau kuning) ikut hilang, kotak orang lain
  tidak. Konfirmasi, lalu **segera** tempel kartu Siswa A lagi (belum 30 menit
  sejak tap pertama). **Hasil:** baris hilang dari tabel sesudah batal; tap
  berikutnya tercatat sebagai kunjungan baru (kotak hijau "Tercatat pukul
  ...", bukan kuning "Sudah tercatat"); sesudah dialog ditutup, fokus kembali
  ke kolom kartu tanpa klik. **Tanpa mengklik apa pun**, tempel kartu lagi:
  **hasilnya** tercatat. Ulangi dengan "Tidak jadi", lalu dengan tombol Esc,
  lalu dengan klik di luar dialog: kartu yang ditempel sesudahnya tetap
  masuk utuh pada setiap jalan penutupan dialog.
  (Pembatalan tercatat di log aktivitas: cek di menu Log Aktivitas bila
  tersedia.)

### D. Pembaca RFID sungguhan

- [ ] 11. Dengan pembaca kartu RFID USB yang dicolok ke laptop petugas dan
  **kartu FISIK** (bukan ketikan), klik di mana saja di halaman lain, kembali
  ke halaman Kunjungan, lalu tempelkan kartu. **Hasil:** kolom kartu terisi
  oleh pembaca, lalu tercatat sendiri karena pembaca mengirim Enter di akhir
  kode; nama pemilik kartu tampil besar. Bila kolom terisi tetapi baru
  tercatat setelah Enter ditekan di papan ketik, catat sebagai temuan
  (pembaca tidak mengirim Enter; layar ini bergantung padanya).
- [ ] 12. Tempelkan kartu fisik lain tiga kali berturut-turut dengan cepat.
  **Hasil:** tiap kartu tercatat sekali, tanpa kartu yang "tertelan" atau
  terisi dua kali di kolom.

### E. Rekap dan PDF

- [ ] 13. Buka Rekap Bulanan untuk **bulan ini** sebagai petugas. **Hasil:**
  bagian "Kunjungan perpustakaan" menampilkan "Jumlah kunjungan" dan "Orang
  berbeda" sesuai tabel hari ini (Siswa A yang tap dua kali karena batal
  dihitung sekali sebagai orang, sekali sebagai kunjungan yang berlaku).
- [ ] 14. Pilih **bulan sebelum** pemakaian pertama modul ini. **Hasil:** kedua
  baris tertulis "Belum dicatat", bukan 0.
- [ ] 15. Unduh PDF rekap bulan ini. **Hasil:** tetap **satu halaman** dengan
  bagian Kunjungan perpustakaan di atas Denda; tidak ada nama siswa.

### F. Penghapusan data induk

- [ ] 16. Sebagai operator, coba hapus rombel (atau tahun ajaran) yang sudah
  memiliki kunjungan. **Hasil:** ditolak dengan pesan "sudah dipakai oleh N
  kunjungan perpustakaan", bukan galat basis data.
