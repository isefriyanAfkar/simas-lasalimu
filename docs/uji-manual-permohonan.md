# Uji manual permohonan izin dan sakit siswa

PHPUnit sudah memeriksa aturannya: hak akses per peran, rentang dan batas
hari, penerapan ke presensi, pembatalan, masuk lebih cepat, konfirmasi dan
tolak, kehadiran kelas, koreksi Presensi Harian yang ditolak, dan rute bukti.
Yang tidak bisa diperiksa PHPUnit: tampilan di **HP**, dialog di browser
sungguhan, unggah foto dari kamera, dan alur lintas layar dengan data dev.

**Cara mengisi:** setiap langkah punya kalimat **Hasil**. Bila yang tampil
berbeda, langkah itu **tidak dicentang**; catat teks yang tampil apa adanya
sebagai temuan.

**Tangkapan layar bukti** (langkah 11a, 12b, 16, 17, dan 18) harus
memperlihatkan dua hal: **siapa yang masuk** (menu profil di kanan atas
terbuka sehingga nama akun terbaca) dan **pesan penolakan** secara utuh. Bila
keduanya tidak bisa satu layar, taruh dua jendela berdampingan. Nama berkas
`<nomor langkah>-<peran>.png`, disimpan di luar folder repo.

## Keadaan database dev (diperiksa 2 Januari 2027, hanya dibaca)

Isi semua yang di bawah ini lewat layar **sebelum** mulai. Rombel uji yang
paling siap adalah **X-1**.

| Yang diperiksa | Keadaan | Yang harus dilakukan |
|---|---|---|
| Migration dan izin permohonan | tabel permohonan belum ada; izin operator belum ada | prasyarat 1 |
| Semester Genap 2026/2027 | ada (1 Januari–26 Juni 2027), **belum aktif**; yang aktif masih Ganjil (berakhir 31 Desember 2026) | `/admin`, Tahun Ajaran, 2026/2027, Semester: **Aktifkan** Genap. Lakukan ini lebih dulu |
| Roster Genap | **belum ada** (yang terbit hanya Ganjil) | Susun Roster: buat draf Genap, isi jam X-1 untuk hari-hari uji, terbitkan. Tanpa ini tidak ada jurnal |
| Penugasan Genap | hanya BK di X-1 dan satu mapel di X-2 | tambah penugasan mapel (bukan BK) di X-1 untuk Guru M |
| Guru BK | sudah ada penugasan BK di Genap | pakai akun itu di bagian I |
| Wali kelas | **belum ada satu pun** | Rombel X-1, tab Wali kelas, tetapkan wali W (bukan Guru M) |
| Siswa dan kartu | X-1: 6 siswa aktif, 4 berkartu; X-2: 1 siswa | tambah atau tempatkan sampai **Siswa A–L** (12 orang) ada di X-1, dengan "Tanggal masuk" paling lambat 2 Januari (kecuali Siswa J, lihat prasyarat 4); kartu aktif untuk B, C, H, dan tiga siswa bagian I |
| Akun Petugas Presensi | belum ada | Kelola Pengguna: buat satu akun berperan Petugas Presensi |
| Hari libur, pengecualian jam, periode khusus 2–16 Januari | tidak ada; 1 Januari belum dicatat libur | catat 1 Januari sebagai libur (Tahun Baru) |
| Hari sekolah | Sabtu **hari sekolah** (Waktu Presensi sejak 19 Desember 2026); Minggu bukan | tidak ada |
| Poin mulai berlaku | 17 Desember 2026 (presensi 15 Desember, jurnal 14 Desember) | tidak ada |

Perhatian: penutupan gerbang terakhir di dev tanggal 17 Desember. Menjalankan
`simas:tutup-presensi` akan menutup semua hari sesudahnya sekaligus, sehingga
siswa tanpa tap mendapat Alpa dan poin alpa untuk hari-hari itu.

## Langkah yang bergantung tanggal

Wali kelas tidak bisa mencatat tanggal di semester yang sudah berakhir, jadi
tanggal sebelum 1 Januari 2027 ditolak. Tanggal paling awal di bawah
menganggap 1 Januari sudah dicatat libur.

| Langkah | Belum bisa diuji sebelum | Sebab |
|---|---|---|
| 5, 11b, 12 | Senin 4 Januari 2027 | perlu hari sekolah "kemarin" di semester Genap (Sabtu 2 Januari) |
| 12a–12d | Sabtu 9 Januari 2027, dilanjutkan Senin 11 Januari | batas 7 hari perlu tanggal tepat 7 hari lalu di semester Genap |
| 10, 11, 11a, 20–22 | roster Genap berlaku | perlu jam pelajaran hari itu |

3 dan 10 Januari hari Minggu: "hari sekolah berikutnya" sesudah Sabtu adalah
Senin.

Pembatalan yang tertahan karena semesternya berakhir tidak bisa disiapkan
lewat layar (tanggal Desember sudah ditolak saat mencatat), jadi hanya diuji
PHPUnit.

## Prasyarat

1. Backup database dev ke luar folder repo, lalu migrate (satu migration baru:
   `create_permohonan_presensi_table`) dan jalankan seeder peran (izin
   `ViewAny:PermohonanPresensi` dan `Update:PermohonanPresensi` untuk
   operator):

   ```
   mariadb-dump -u root -p simas_lasalimu_dev > /d/backup/dev-sebelum-permohonan.sql
   php artisan migrate
   php artisan db:seed --class=PeranDanIzinSeeder
   ```

2. **Hari uji harus hari sekolah:** di dalam semester, bukan hari libur atau
   Minggu. Tahun ajaran dan semester aktif sudah diatur, dan Pengaturan
   Presensi "Mulai berlaku" sudah terisi dengan tanggal sebelum hari uji.
   Hari sekolah sebelumnya ("kemarin" di bawah) harus paling lama 7 hari
   yang lalu dan tidak sebelum "Mulai berlaku".
3. Di laptop penjadwal tidak berjalan sendiri. Jalankan bila diminta:
   `php artisan simas:tutup-presensi`, `php artisan simas:terapkan-permohonan`,
   dan `php artisan simas:tutup-jurnal`.
4. Data: satu rombel dengan **wali kelas W** (menu Rombel, tab Wali kelas,
   "Tetapkan wali kelas"); delapan siswa aktif di rombel itu, **Siswa A**
   sampai **Siswa H**; B, C, dan H punya kartu presensi aktif; **Guru M** yang
   menurut roster mengajar rombel itu pada hari uji; satu guru lain yang bukan
   wali kelas; satu akun Petugas Presensi; kepala sekolah; operator; super
   admin. Siswa A sampai D, F, dan G belum punya presensi pada hari uji;
   **Siswa H** sudah tap di Kios Presensi pada hari uji. Dua siswa lagi di
   rombel yang sama: **Siswa I** (belum punya presensi pada hari uji) dan
   **Siswa J**, yang "Tanggal masuk"-nya di data siswa diisi dengan hari uji
   (isi **sebelum** prasyarat 5). Untuk langkah 12a–12d, dua siswa lagi,
   **Siswa K** dan **Siswa L**, yang belum punya presensi pada 2 Januari.
5. Jalankan `php artisan simas:tutup-presensi` sekali, lalu pastikan **Siswa E**
   berstatus Alpa pada "kemarin" di Presensi Harian.
6. Masuk memakai jendela samaran terpisah untuk tiap peran.

## Langkah

### A. Akses dan menu

- [ ] 1. Masuk sebagai **wali kelas W** di `/guru`. **Hasil:** menu "Izin Siswa"
  ada dan halamannya terbuka. Masuk sebagai **guru lain** yang bukan wali kelas.
  **Hasil:** menu tidak ada; membuka `/guru/izin-siswa` langsung: 403.
- [ ] 2. Masuk sebagai **operator** di `/admin`. **Hasil:** menu Presensi memuat
  "Permohonan Izin". Masuk sebagai **Petugas Presensi**. **Hasil:** menu tidak
  ada; membuka `/admin/permohonan-izin` langsung: 403.

### B. Mencatat (wali kelas, dari HP atau jendela selebar 360 px)

- [ ] 3. **Izin hari ini** untuk Siswa A dengan foto atau PDF sebagai bukti.
  **Hasil:** notifikasi "Izin dicatat" dengan "Semua tanggal diterapkan.";
  kartu berisi "Belum diperiksa" dan status hari "Diterapkan". Di Presensi
  Harian, Siswa A berstatus Izin dengan keterangan "Permohonan #n" (alasannya
  **tidak** tampil).
- [ ] 4. **Mendatang:** catat Sakit untuk Siswa D pada hari sekolah berikutnya.
  **Hasil:** "1 tanggal mendatang diterapkan pada harinya."; status "Menunggu
  harinya"; Presensi Harian belum berubah. **Pada harinya**, jalankan
  `php artisan simas:terapkan-permohonan`. **Hasil:** status menjadi
  "Diterapkan" dan Presensi Harian berisi Sakit.
- [ ] 5. **Alpa kemarin** (paling awal 4 Januari)**:** catat Sakit tanggal
  "kemarin" untuk Siswa E.
  **Hasil:** Presensi Harian "kemarin" berubah dari Alpa menjadi Sakit. Bila
  poin otomatis berlaku, catatan poin alpa hari itu dibatalkan.
- [ ] 6. Catat izin hari ini untuk **Siswa H**, yang sudah tap hari ini.
  **Hasil:** notifikasi menyebut "Dilewati:" beserta tanggal dan "Sudah
  tercatat Hadir." (atau "Terlambat n menit."); presensinya tidak berubah.
- [ ] 7. Unggah berkas teks yang diganti namanya menjadi `.pdf`, lalu berkas
  lebih dari 5 MB. **Hasil:** keduanya ditolak dengan pesan bahasa Indonesia;
  sesudah berkasnya diganti yang benar, formulir yang sama bisa disimpan.

### C. Tap ditolak lalu dibatalkan

- [ ] 8. Catat izin hari ini untuk **Siswa B** (belum tap). Di Kios Presensi,
  tempel atau ketik kartu Siswa B. **Hasil:** ditolak: "Sudah tercatat Izin
  hari ini. Hubungi petugas presensi."
- [ ] 9. Sebagai wali kelas, klik **Batalkan** pada kartu Siswa B. **Hasil:**
  dialog "Batalkan izin (nama)?" menyebut hasilnya: "Menjadi Hadir (tap pukul
  HH.MM).", "Menjadi Terlambat n menit (tap pukul HH.MM).", atau "Menjadi
  Hadir, tanpa jam masuk (tap pukul HH.MM, jam pulang).". Klik "Ya, batalkan".
  Presensi Harian Siswa B **persis** seperti yang disebut dialog.

### D. "Tidak hadir" dari guru lalu dibatalkan

- [ ] 10. Catat izin hari ini untuk **Siswa C**, lalu tempel kartunya di kios
  (ditolak). Masuk sebagai **Guru M**: Hari ini, Isi jurnal, ubah Siswa C
  menjadi "Tidak hadir", isi bagian wajib lainnya, "Simpan jurnal".
- [ ] 11. Batalkan izin Siswa C (wali kelas atau operator). **Hasil:** Presensi
  Harian Siswa C menjadi Hadir atau Terlambat; di jurnal Guru M siswa itu tetap
  "Tidak hadir" (di Rekap Kelas terhitung Alpa, **bukan** Bolos), dan tidak ada
  poin bolos.
- [ ] 11a. **Halaman jurnal yang sudah terbuka:** catat izin hari ini untuk
  **Siswa I**. Sebagai **Guru M**, buka Isi jurnal rombel itu, isi materi,
  **jangan simpan**. Sebagai wali kelas, **Batalkan** izin Siswa I. Kembali ke
  halaman Guru M tanpa memuat ulang, klik "Simpan jurnal". **Hasil:** ditolak:
  "Izin atau sakit (nama Siswa I) dibatalkan sejak halaman ini dibuka. Muat
  ulang halaman, lalu simpan lagi." **Tangkapan layar:** akun Guru M dan pesan
  itu. Muat ulang.
  **Hasil:** isian lama tidak dipulihkan (materi diisi lagi), Siswa I tidak lagi
  berstatus Izin, dan simpan berhasil.
- [ ] 11b. **Sebelum siswa masuk sekolah** (paling awal 4 Januari)**:** catat
  izin untuk **Siswa J** dari
  "kemarin" sampai hari ini, lalu **Batalkan**. **Hasil:** dialog menyebut
  "Catatan izin dihapus; belum ada presensi." untuk "kemarin" (**bukan**
  "Menjadi Alpa."), dan Presensi Harian "kemarin" tidak punya catatan Siswa J.

### E. Masuk lebih cepat

- [ ] 12. (Paling awal 4 Januari.) Catat izin untuk **Siswa F** dari "kemarin"
  sampai hari sekolah berikutnya. Klik **Masuk lebih cepat**, pilih tanggal **hari ini**. **Hasil:**
  dialog menyebut hasil tiap tanggal mulai hari ini; "Ya, pendekkan" memberi
  "Izin dipendekkan". Tanggal "kemarin" tetap "Diterapkan"; hari ini dan
  sesudahnya "Dibatalkan".
- [ ] 12a. **Awal permohonan sudah lewat 7 hari (dua hari).** **Sabtu 9
  Januari**, sebagai wali kelas, catat izin **Siswa K** dari 2 sampai 14
  Januari, dan izin **Siswa L** hanya untuk 2 Januari. **Senin 11 Januari**
  (10 Januari Minggu), jalankan `php artisan simas:terapkan-permohonan`. Pada
  kartu Siswa K klik **Batalkan**, baca dialognya, lalu **tutup tanpa
  membatalkan**. **Hasil:** "Dibatalkan: 4–14 Januari. Tetap tercatat Izin: 2
  Januari, karena sudah lewat batas 7 hari. Hubungi operator bila perlu
  diubah." dan "Bila siswa sudah masuk lebih cepat, pakai Masuk lebih cepat,
  paling awal 4 Januari."
  Lalu klik **Masuk lebih cepat** pada kartu yang sama, pilih 11 Januari.
  **Hasil:** "Izin dipendekkan" (tidak ditolak); dialog dan notifikasi hanya
  menyebut tanggal mulai 11 Januari; tanggal sekolah sebelumnya, termasuk 2
  Januari, tetap "Diterapkan" dan Presensi Harian-nya tetap Izin; 11 Januari dan
  sesudahnya "Dibatalkan" (3 dan 10 Januari "Dilewati" karena Minggu).
- [ ] 12b. Pada hari yang sama, klik **Batalkan** pada kartu Siswa L. **Hasil
  dialog:** "Tetap tercatat Izin: 2 Januari, karena sudah lewat batas 7 hari.
  Hubungi operator bila perlu diubah.", tanpa "Dibatalkan: ..." dan tanpa saran
  "Masuk lebih cepat". Klik "Ya, batalkan". **Hasil:** ditolak: "Tidak ada
  tanggal yang bisa dibatalkan: sudah lewat batas 7 hari. Hubungi operator."
  **Tangkapan layar:** akun wali kelas W dan pesan itu.
- [ ] 12c. **Operator tidak terikat 7 hari.** Sebagai operator, di Permohonan
  Izin klik **Batalkan** pada permohonan Siswa L, baca dialognya, tutup tanpa
  membatalkan. **Hasil:** hanya hasil untuk 2 Januari; tidak ada "lewat batas 7
  hari", "Tetap tercatat", atau saran "Masuk lebih cepat".
- [ ] 12d. **Batal sebagian sungguhan.** Sebagai wali kelas, klik **Batalkan**
  pada kartu Siswa K, lalu "Ya, batalkan". **Hasil:** dialog menyebut
  "Dibatalkan: 4–9 Januari. Tetap tercatat Izin: 2 Januari, karena sudah lewat
  batas 7 hari. ..." beserta saran "paling awal 4 Januari"; notifikasi "Izin
  dibatalkan" memuat kalimat "Dibatalkan ... Tetap tercatat ..." yang sama
  (tanpa saran); 2 Januari tetap "Diterapkan" dan Presensi Harian-nya Izin.

### F. Operator

- [ ] 13. Buka **Permohonan Izin**. **Hasil:** angka di menu sama dengan jumlah
  baris "Belum diperiksa" yang belum dibatalkan; baris itu paling atas, yang
  terlama lebih dulu; filter Status dan Rombel menyaring; "Lihat bukti" membuka
  berkas di tab baru.
- [ ] 14. **Konfirmasi** permohonan Siswa A. **Hasil:** "Permohonan
  dikonfirmasi"; angka di menu berkurang; presensi tidak berubah; wali kelas
  melihat "Dikonfirmasi".
- [ ] 15. Catat izin hari ini untuk **Siswa G**, lalu **Tolak** sebagai
  operator. Kosongkan alasan dulu. **Hasil:** kolom alasan ditandai wajib
  diisi dan dialog tetap terbuka. Isi alasan dan kirim. **Hasil:** "Permohonan
  ditolak"
  beserta hasil tiap tanggal; presensi Siswa G sesuai yang disebut; wali kelas
  melihat "Ditolak" dan "Alasan ditolak: ...".
- [ ] 16. **Ajukan ulang sesudah ditolak:** wali kelas mencatat izin Siswa G
  untuk tanggal yang sama. **Hasil:** ditolak: "Tanggal ... pernah ditolak
  operator. Hubungi operator." **Tangkapan layar:** akun wali kelas W dan pesan
  itu.
- [ ] 17. **Koreksi Presensi Harian ditolak:** sebagai operator, di Presensi
  Harian klik **Koreksi** pada baris Siswa A, ubah ke Sakit, isi alasan, simpan.
  **Hasil:** "Catatan ini berasal dari Permohonan #n. Batalkan permohonannya
  lebih dulu; bila Anda tidak berwenang, hubungi operator."; status tetap Izin.
  Ulangi sebagai Petugas Presensi. **Tangkapan layar, dua berkas:** akun
  operator dan pesan itu; akun Petugas Presensi dan pesan itu.

### G. Bukti

- [ ] 18. Salin alamat "Lihat bukti" Siswa A, lalu buka sebagai: wali kelas W,
  operator, super admin (**berkas terbuka**); guru lain, Petugas Presensi, dan
  kepala sekolah (**403**); jendela yang belum masuk (**diarahkan ke halaman
  masuk**). **Tangkapan layar, empat berkas:** untuk guru lain, Petugas
  Presensi, dan kepala sekolah, halaman "403" beserta alamatnya berdampingan
  dengan panel akun itu yang menu profilnya terbuka; untuk yang belum masuk,
  halaman masuk beserta alamatnya.

### H. HP

- [ ] 19. Di HP sungguhan atau jendela selebar 360 px: daftar kartu terbaca tanpa
  geser ke samping; dialog "Catat izin/sakit", "Batalkan", dan "Masuk lebih
  cepat" terbuka dan bisa digulir sampai tombolnya; foto dari kamera bisa
  diunggah. Di iPhone, foto HEIC ditolak dengan petunjuk mengubah format.

### I. Skorsing dibatalkan

Tiga siswa X-1 yang hari itu tanpa permohonan dan belum punya presensi (boleh
dari Siswa A–L pada hari lain): **Siswa X, Y, Z**, berkartu. Kerjakan pada
hari yang ada jam Guru M di X-1, sebelum pukul 14.00 (jam pulang). Skorsing
dicatat dan dibatalkan guru BK di `/guru`, menu Skorsing.

- [ ] 20. Catat skorsing **Siswa X** untuk hari ini. Guru M mengisi dan menyimpan
  jurnal (Siswa X tampil "Skorsing"). Batalkan skorsingnya, lalu Siswa X tap di
  Kios Presensi. **Hasil:** Presensi Harian Hadir atau Terlambat (tap sesudah
  07.15 memang Terlambat dan mendapat poin terlambat); di jurnal dan Rekap
  Siswa X Hadir, tanpa Bolos. Keesokan harinya jalankan
  `php artisan simas:tutup-presensi` dan `php artisan simas:tutup-jurnal`.
  **Hasil:** tetap Hadir dan tidak ada poin bolos.
- [ ] 21. **Pengamatan guru sebelum skorsing.** Siswa Y tap dulu, lalu Guru M
  menandainya "Tidak hadir" dan menyimpan jurnal. Catat skorsing Siswa Y hari
  ini, lalu batalkan. **Hasil:** di jurnal Siswa Y kembali "Tidak hadir"
  (bukan Hadir). Sesudah penutupan keesokan harinya: Bolos beserta poin bolos.
- [ ] 22. **Tanpa tap.** Catat skorsing Siswa Z, Guru M menyimpan jurnal,
  batalkan skorsing, Siswa Z tidak tap. Sesudah penutupan keesokan harinya.
  **Hasil:** Alpa, bukan Bolos. Lalu operator **Koreksi** Presensi Harian hari
  itu menjadi Hadir. **Hasil:** di Rekap Siswa Z Hadir, tanpa poin bolos.

## Pemeriksaan data dev (gerbang merge)

Jalankan sesudah semua langkah, di `mariadb -u root -p simas_lasalimu_dev`.
Semua perintah hanya membaca (SELECT) dan tidak menampilkan alasan izin.

**Setiap baris di hasil pertama harus berjumlah 1 atau lebih:**

```sql
SELECT '1 izin hari ini diterapkan' AS kasus, COUNT(*) AS jumlah
  FROM permohonan_presensi_hari h JOIN permohonan_presensi p ON p.id = h.permohonan_presensi_id
 WHERE h.tanggal = DATE(p.created_at) AND h.diterapkan_pada IS NOT NULL
UNION ALL
SELECT '2 mendatang diterapkan pada harinya', COUNT(*)
  FROM permohonan_presensi_hari h JOIN permohonan_presensi p ON p.id = h.permohonan_presensi_id
 WHERE h.tanggal > DATE(p.created_at) AND DATE(h.diterapkan_pada) >= h.tanggal
UNION ALL
SELECT '3 alpa kemarin menjadi izin atau sakit', COUNT(*)
  FROM permohonan_presensi_hari h JOIN permohonan_presensi p ON p.id = h.permohonan_presensi_id
 WHERE h.tanggal < DATE(p.created_at) AND h.keadaan_awal = 'alpa'
UNION ALL
SELECT '4 tap ditolak lalu dibatalkan', COUNT(*)
  FROM permohonan_presensi_hari h JOIN presensi_harian r ON r.siswa_id = h.siswa_id AND r.tanggal = h.tanggal
 WHERE h.status = 'dibatalkan' AND r.status = 'hadir'
   AND EXISTS (SELECT 1 FROM scan_presensi s WHERE s.siswa_id = h.siswa_id AND s.tanggal = h.tanggal AND s.hasil = 'ditolak')
UNION ALL
SELECT '5 tidak hadir dari guru, izin dibatalkan: alpa', COUNT(*)
  FROM kehadiran_kelas WHERE asal_status = 'batal_izin_absen' AND status = 'alpa'
UNION ALL
SELECT '6 masuk lebih cepat', COUNT(*) FROM activity_log WHERE event = 'permohonan_dipendekkan'
UNION ALL
SELECT '7 dikonfirmasi', COUNT(*) FROM permohonan_presensi WHERE pemeriksaan = 'dikonfirmasi' AND diperiksa_oleh IS NOT NULL
UNION ALL
SELECT '8 ditolak', COUNT(*) FROM permohonan_presensi WHERE pemeriksaan = 'ditolak' AND dibatalkan_pada IS NOT NULL
UNION ALL
SELECT '9 ada bukti', COUNT(*) FROM permohonan_presensi WHERE bukti_path IS NOT NULL
UNION ALL
SELECT '10 dibatalkan pada hari sebelum siswa masuk', COUNT(*)
  FROM permohonan_presensi_hari h JOIN siswa s ON s.id = h.siswa_id
 WHERE h.status = 'dibatalkan' AND h.diterapkan_pada IS NOT NULL AND h.tanggal < s.tanggal_masuk
UNION ALL
SELECT '11 masuk lebih cepat, awal sudah lewat 7 hari', COUNT(*)
  FROM permohonan_presensi_hari a
  JOIN permohonan_presensi_hari b ON b.permohonan_presensi_id = a.permohonan_presensi_id
 WHERE a.status = 'diterapkan' AND b.status = 'dibatalkan'
   AND a.tanggal < DATE_SUB(DATE(b.dibatalkan_pada), INTERVAL 7 DAY)
UNION ALL
SELECT '12 skorsing dibatalkan, kelas hadir', COUNT(*)
  FROM kehadiran_kelas WHERE asal_status = 'pembatalan_skorsing' AND status = 'hadir';
```

**Setiap baris di hasil kedua harus berjumlah 0:**

```sql
SELECT 'bolos sesudah izin atau skorsing dibatalkan' AS pelanggaran, COUNT(*) AS jumlah
  FROM kehadiran_kelas WHERE asal_status IN ('pembatalan_izin', 'batal_izin_absen', 'pembatalan_skorsing') AND status = 'bolos'
UNION ALL
SELECT 'poin bolos pada tidak hadir dari guru', COUNT(*)
  FROM kehadiran_kelas k
  JOIN pertemuan_kelas t ON t.id = k.pertemuan_kelas_id
  JOIN catatan_poin c ON c.siswa_id = k.siswa_id AND c.tanggal = t.tanggal
 WHERE k.asal_status = 'batal_izin_absen' AND c.pemicu = 'bolos' AND c.dibatalkan_pada IS NULL
UNION ALL
SELECT 'tanggal yang ditolak dicatat ulang', COUNT(*)
  FROM permohonan_presensi_hari a JOIN permohonan_presensi_hari b ON b.siswa_id = a.siswa_id AND b.tanggal = a.tanggal AND b.id > a.id
 WHERE a.ditolak = 1
UNION ALL
SELECT 'catatan permohonan aktif sudah dikoreksi', COUNT(*)
  FROM permohonan_presensi_hari h JOIN presensi_harian r ON r.id = h.presensi_harian_id
 WHERE h.status = 'diterapkan' AND (r.keterangan IS NULL OR r.keterangan <> CONCAT('Permohonan #', h.permohonan_presensi_id))
UNION ALL
SELECT 'alpa pada hari sebelum siswa masuk', COUNT(*)
  FROM permohonan_presensi_hari h
  JOIN siswa s ON s.id = h.siswa_id
  JOIN presensi_harian r ON r.siswa_id = h.siswa_id AND r.tanggal = h.tanggal
 WHERE h.status = 'dibatalkan' AND h.tanggal < s.tanggal_masuk AND r.status = 'alpa'
UNION ALL
SELECT 'kelas masih izin padahal izin dibatalkan dan gerbang hadir', COUNT(*)
  FROM permohonan_presensi_hari h
  JOIN presensi_harian r ON r.siswa_id = h.siswa_id AND r.tanggal = h.tanggal AND r.status = 'hadir'
  JOIN pertemuan_kelas t ON t.tanggal = h.tanggal
  JOIN kehadiran_kelas k ON k.pertemuan_kelas_id = t.id AND k.siswa_id = h.siswa_id
 WHERE h.status = 'dibatalkan' AND k.status IN ('izin', 'sakit');
```

**Yang tidak bisa dibuktikan dari data.** Penolakan di langkah 11a, 12b, 16, 17,
dan 18 tidak menulis apa pun ke basis data, jadi SELECT hanya bisa menunjukkan
tidak ada yang lolos (hasil kedua). Bahwa percobaannya benar dilakukan
dibuktikan dengan tangkapan layar yang disimpan di langkah itu, yang
memperlihatkan peran dan pesan penolakannya.

## Di server (staging)

`scripts/perbarui.sh` sudah menjalankan migrate dan `PeranDanIzinSeeder`.
Penerapan tanggal mendatang memakai penjadwal yang sama (cron
`schedule:run`), setiap 15 menit.
