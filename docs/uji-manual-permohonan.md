# Uji manual permohonan izin dan sakit siswa

PHPUnit sudah memeriksa aturannya: hak akses per peran, rentang dan batas
hari, penerapan ke presensi, pembatalan, masuk lebih cepat, konfirmasi dan
tolak, kehadiran kelas, koreksi Presensi Harian yang ditolak, dan rute bukti.
Yang tidak bisa diperiksa PHPUnit: tampilan di **HP**, dialog di browser
sungguhan, unggah foto dari kamera, dan alur lintas layar dengan data dev.

**Cara mengisi:** setiap langkah punya kalimat **Hasil**. Bila yang tampil
berbeda, langkah itu **tidak dicentang**; catat teks yang tampil apa adanya
sebagai temuan. Nomor langkah tidak berurutan karena disusun menurut hari dan
jam.

**Tangkapan layar bukti** (langkah 11a, 12b, 16, 17, dan 18) harus
memperlihatkan dua hal: **siapa yang masuk** (menu profil di kanan atas
terbuka sehingga nama akun terbaca) dan **pesan penolakan** secara utuh. Bila
keduanya tidak bisa satu layar, taruh dua jendela berdampingan. Nama berkas
`<nomor langkah>-<peran>.png`, disimpan di luar folder repo.

## Persiapan

1. Backup, migrate, seeder, lalu skrip data uji. Di dev sudah dijalankan pada
   2 Januari 2027; menjalankannya lagi aman. Backup sebelum migrate
   (`/d/backup/dev-sebelum-permohonan.sql`) **jangan ditimpa**, jadi backup
   sebelum uji memakai nama lain.

   ```
   mariadb-dump -u root -p simas_lasalimu_dev > /d/backup/dev-sebelum-uji-permohonan.sql
   php artisan migrate
   php artisan db:seed --class=PeranDanIzinSeeder
   php scripts/siapkan-data-uji-permohonan.php --coba
   php scripts/siapkan-data-uji-permohonan.php --jalankan
   ```

2. **Isian manual A, sebelum 4 Januari:** sandi sementara `boxufi` dan `disuko`
   kedaluwarsa 20 Desember, jadi keduanya tidak bisa masuk. Sebagai
   `superadmin`, `/admin`, Kelola Pengguna, **Buat kartu akun** untuk kedua
   akun itu. Masuk sekali dengan sandi di kartu dan buat sandi baru.
3. **Isian manual B, Senin 4 Januari, sebelum `simas:tutup-presensi`:** sebagai
   `superadmin`, `/admin`, Siswa, Jihan Contoh: isi **Tanggal masuk** 4 Januari
   2027. Tanggal itu ditolak bila diisi sebelum harinya.
4. Penjadwal tidak berjalan sendiri di laptop. Jalankan perintah `simas:...`
   hanya saat diminta di bawah.
5. Satu jendela samaran untuk tiap akun. Siapkan satu foto atau PDF kecil,
   satu berkas teks yang diganti namanya menjadi `.pdf`, dan satu berkas lebih
   dari 5 MB.

### Akun

| Sebutan | Nama pengguna | Nama | Panel |
|---|---|---|---|
| wali W | `boxufi` | Judith Hensley | `/guru` |
| Guru M | `disuko` | Rowan Brooks | `/guru` |
| guru lain | `zahoxifo` | Scott Crane (pembina kesiswaan) | `/guru` |
| guru BK | `moxycix` | Alfreda Guthrie | `/guru` |
| operator | `operator` | Operator Uji | `/admin` |
| super admin | `superadmin` | | `/admin` |
| petugas | `petugaspresensi` (sandi `password`) | Petugas Presensi Contoh | `/admin` |
| kepala sekolah | `jyvagir` | Kerry Diaz | `/guru` |

### Siswa X-1

Kios Presensi ada di `/admin/kios-presensi` (akun petugas). Kode kartu boleh
diketik.

| Siswa | Nama | Kartu |
|---|---|---|
| A | Charde Savage | 5544332211 |
| B | Darrel Munoz | 6677889900 |
| C | Desirae Gates | 1234567890 |
| D | Nerea Hahn | 9927000004 |
| E | Oren White | 9927000005 |
| F | Yoshio Baxter | 1122334455 |
| G | Gilang Contoh | 9927000007 |
| H | Hana Contoh | 9927000008 |
| I | Irfan Contoh | 9927000009 |
| J | Jihan Contoh | 9927000010 |
| K | Kirana Contoh | 9927000011 |
| L | Lutfi Contoh | 9927000012 |

### Jam pelajaran Guru M di X-1

| Hari | Blok 1 (jam 1–2) | Blok 2 (jam 5–6) |
|---|---|---|
| Senin 4 Januari | 07.45–09.15, jurnal bisa disimpan mulai 07.30 | 11.00–12.30, mulai 10.45 |
| Selasa 5 Januari | 07.15–08.45, mulai 07.00 | 10.30–12.00, mulai 10.15 |

"Kemarin" pada 4 Januari berarti **Sabtu 2 Januari** (3 Januari hari Minggu).

## Boleh kapan saja sebelum 4 Januari

- [ ] 1. **Akun:** wali W, lalu guru lain. **Hasil:** pada wali W menu "Izin
  Siswa" ada dan halamannya terbuka; pada guru lain menu tidak ada dan membuka
  `/guru/izin-siswa` langsung: 403.
- [ ] 2. **Akun:** operator, lalu petugas. **Hasil:** pada operator menu
  Presensi memuat "Permohonan Izin"; pada petugas menu tidak ada dan membuka
  `/admin/permohonan-izin` langsung: 403.

## Senin 4 Januari

### Pukul 06.00: penutupan dan poin awal

Urutannya tetap: isian manual B (tanggal masuk Jihan), **baru** jalankan:

```
php artisan simas:tutup-presensi
```

Perintah ini menutup semua hari yang belum ditutup sesudah 17 Desember: 18
Desember dan 2 Januari (19 Desember–1 Januari libur, 3 Januari Minggu). Karena
itu muncul **Alpa** (poin 5 per hari):

- **18 Desember:** A, B, C, G, H, I, K, L. (E sudah hadir; D dan F hari itu
  diskors.)
- **2 Januari:** A, B, C, D, E, F, G, H, I, K, L.
- **J tidak terkena.** Bila J ikut Alpa, isian manual B terlewat.

Sesudah itu, sebagai guru BK buka **Profil Poin Siswa** dan **catat total
poin tiap siswa** di kolom terakhir. Angka perkiraan dihitung dari data 2
Januari dan aturan di kode; perintahnya belum pernah dijalankan. Charde
melewati 80, jadi tindak lanjut baru untuk guru BK memang diharapkan.

| Siswa | Sebelum | Perkiraan sesudah | Tercatat |
|---|---|---|---|
| A | 75 | 85 | |
| B | 50 | 60 | |
| C | 0 | 10 | |
| D | 0 | 5 | |
| E | 0 | 5 | |
| F | 50 | 55 | |
| G, H, I, K, L | 0 | 10 | |
| J | 0 | 0 | |

### Pukul 06.00–07.15: langkah yang memakai tap

Semua tap harus sebelum 07.15 supaya tercatat Hadir, bukan Terlambat.

- [ ] 6. **Siswa sudah tap.** Petugas: tap kartu **Hana** di Kios. Lalu wali W:
  catat izin hari ini untuk Hana. **Hasil:** notifikasi menyebut "Dilewati:"
  beserta tanggal dan "Sudah tercatat Hadir."; presensinya tidak berubah.
- [ ] 8. **Tap ditolak.** Wali W: catat izin hari ini untuk **Darrel**. Petugas:
  tap kartu Darrel. **Hasil:** ditolak: "Sudah tercatat Izin hari ini. Hubungi
  petugas presensi."
- [ ] 9. Wali W: **Batalkan** pada kartu Darrel. **Hasil:** dialog "Batalkan
  izin (nama)?" menyebut "Menjadi Hadir (tap pukul HH.MM)."; klik "Ya,
  batalkan". Presensi Harian Darrel persis seperti yang disebut dialog.
- [ ] 10a. Persiapan langkah 10. Wali W: catat izin hari ini untuk
  **Desirae**. Petugas: tap kartu Desirae. **Hasil:** ditolak.

### Pukul 06.00–07.30: mencatat (wali W, dari HP atau jendela 360 px)

- [ ] 7. **Bukti ditolak** (pada formulir langkah 3): unggah berkas teks
  berakhiran `.pdf`, lalu berkas lebih dari 5 MB. **Hasil:** keduanya ditolak
  dengan pesan bahasa Indonesia; formulir yang sama bisa disimpan sesudah
  berkasnya diganti yang benar.
- [ ] 3. **Izin hari ini** untuk **Charde** dengan foto atau PDF sebagai bukti.
  **Hasil:** notifikasi "Izin dicatat" dengan "Semua tanggal diterapkan.";
  kartu berisi "Belum diperiksa" dan status hari "Diterapkan". Petugas: di
  Presensi Harian, Charde berstatus Izin dengan keterangan "Permohonan #n"
  (alasannya **tidak** tampil).
- [ ] 4. **Mendatang:** catat Sakit untuk **Nerea** pada 5 Januari. **Hasil:**
  "1 tanggal mendatang diterapkan pada harinya."; status "Menunggu harinya";
  Presensi Harian belum berubah. Lanjutannya Selasa.
- [ ] 5. **Alpa kemarin:** catat Sakit tanggal 2 Januari untuk **Oren**.
  **Hasil:** Presensi Harian 2 Januari berubah dari Alpa menjadi Sakit. Di
  Profil Poin (guru BK), catatan alpa 2 Januari dibatalkan dan total Oren
  turun 5.
- [ ] 11b. **Sebelum siswa masuk sekolah:** catat izin **Jihan** dari 2 sampai
  4 Januari, lalu **Batalkan**. **Hasil:** dialog menyebut "Catatan izin
  dihapus; belum ada presensi." untuk 2 Januari (**bukan** "Menjadi Alpa."),
  dan Presensi Harian 2 Januari tidak punya catatan Jihan.
- [ ] 12. **Masuk lebih cepat:** catat izin **Yoshio** dari 2 sampai 5 Januari.
  Klik **Masuk lebih cepat**, pilih **4 Januari**. **Hasil:** dialog menyebut
  hasil tiap tanggal mulai hari ini; "Ya, pendekkan" memberi "Izin
  dipendekkan". 2 Januari tetap "Diterapkan" (total poin Yoshio turun 5); 4 dan
  5 Januari "Dibatalkan".

### Pukul 07.30–09.15: jam pelajaran blok 1

- [ ] 10. **Guru M:** Hari ini, Isi jurnal blok 1, ubah **Desirae** menjadi
  "Tidak hadir", isi bagian wajib lainnya, "Simpan jurnal". **Hasil:**
  tersimpan.
- [ ] 11. **Wali W:** batalkan izin Desirae. **Hasil:** Presensi Harian Desirae
  menjadi Hadir; di jurnal Guru M ia tetap "Tidak hadir" (di Rekap Kelas
  terhitung Alpa, **bukan** Bolos), dan tidak ada poin bolos. Diperiksa lagi
  Rabu.

### Pukul 10.45–12.30: jam pelajaran blok 2

- [ ] 11a. **Halaman jurnal yang sudah terbuka.** Wali W: catat izin hari ini
  untuk **Irfan**. Guru M: buka Isi jurnal blok 2, isi materi, **jangan
  simpan**. Wali W: **Batalkan** izin Irfan. Guru M: tanpa memuat ulang, klik
  "Simpan jurnal". **Hasil:** ditolak: "Izin atau sakit (Irfan Contoh)
  dibatalkan sejak halaman ini dibuka. Muat ulang halaman, lalu simpan lagi."
  **Tangkapan layar:** akun Guru M dan pesan itu. Muat ulang. **Hasil:** isian
  lama tidak dipulihkan (materi diisi lagi), Irfan tidak lagi berstatus Izin,
  dan simpan berhasil.

### Sesudahnya, jam berapa pun di hari itu

- [ ] 13. **Operator:** buka **Permohonan Izin**. **Hasil:** angka di menu sama
  dengan jumlah baris "Belum diperiksa" yang belum dibatalkan; baris itu paling
  atas, yang terlama lebih dulu; filter Status dan Rombel menyaring; "Lihat
  bukti" membuka berkas di tab baru.
- [ ] 14. **Operator:** **Konfirmasi** permohonan Charde. **Hasil:**
  "Permohonan dikonfirmasi"; angka di menu berkurang; presensi tidak berubah;
  wali W melihat "Dikonfirmasi".
- [ ] 15. **Wali W:** catat izin hari ini untuk **Gilang**. **Operator:**
  **Tolak**, kosongkan alasan dulu. **Hasil:** kolom alasan ditandai wajib
  diisi dan dialog tetap terbuka. Isi alasan dan kirim. **Hasil:** "Permohonan
  ditolak" beserta hasil tiap tanggal; presensi Gilang sesuai yang disebut;
  wali W melihat "Ditolak" dan "Alasan ditolak: ...".
- [ ] 16. **Ajukan ulang sesudah ditolak.** **Wali W:** catat izin Gilang untuk
  tanggal yang sama. **Hasil:** ditolak: "Tanggal ... pernah ditolak operator.
  Hubungi operator." **Tangkapan layar:** akun wali W dan pesan itu.
- [ ] 17. **Koreksi Presensi Harian ditolak.** **Operator:** di Presensi Harian
  klik **Koreksi** pada baris Charde, ubah ke Sakit, isi alasan, simpan.
  **Hasil:** "Catatan ini berasal dari Permohonan #n. Batalkan permohonannya
  lebih dulu; bila Anda tidak berwenang, hubungi operator."; status tetap Izin.
  Ulangi sebagai **petugas**. **Tangkapan layar, dua berkas:** akun operator
  dan pesan itu; akun petugas dan pesan itu.
- [ ] 18. **Bukti.** Salin alamat "Lihat bukti" Charde, lalu buka sebagai: wali
  W, operator, super admin (**berkas terbuka**); guru lain, petugas, dan kepala
  sekolah (**403**); jendela yang belum masuk (**diarahkan ke halaman masuk**).
  **Tangkapan layar, empat berkas:** untuk guru lain, petugas, dan kepala
  sekolah, halaman "403" beserta alamatnya berdampingan dengan panel akun itu
  yang menu profilnya terbuka; untuk yang belum masuk, halaman masuk beserta
  alamatnya.
- [ ] 19. **HP** sungguhan atau jendela 360 px, wali W: daftar kartu terbaca
  tanpa geser ke samping; dialog "Catat izin/sakit", "Batalkan", dan "Masuk
  lebih cepat" terbuka dan bisa digulir sampai tombolnya; foto dari kamera bisa
  diunggah. Bila ada iPhone: foto HEIC ditolak dengan petunjuk mengubah format.

## Selasa 5 Januari

### Sebelum 07.00

```
php artisan simas:terapkan-permohonan
```

- [ ] 4 (lanjutan). **Hasil:** status Nerea menjadi "Diterapkan" dan Presensi
  Harian 5 Januari berisi Sakit.

Lalu, untuk langkah 20–22:

1. **Petugas:** tap kartu **Desirae** (Hadir). Ia untuk langkah 21.
2. **Guru BK**, menu Skorsing: catat skorsing hari ini untuk **Darrel** dan,
   terpisah, untuk **Irfan**.

### Pukul 07.00–08.45: jam pelajaran blok 1

Kerjakan berurutan.

1. **Guru M:** Isi jurnal blok 1. **Hasil:** Darrel dan Irfan tampil
   "Skorsing". Ubah Desirae menjadi "Tidak hadir", simpan.
- [ ] 21. **Pengamatan guru sebelum skorsing.** **Guru BK:** catat skorsing
  Desirae hari ini, lalu batalkan. **Hasil:** di jurnal Desirae kembali "Tidak
  hadir" (bukan Hadir). Lanjutannya Rabu.
- [ ] 20. **Guru BK:** batalkan skorsing Darrel. **Petugas:** tap kartu Darrel
  **sebelum 08.45**. **Hasil:** Presensi Harian Terlambat (tap sesudah 07.15,
  dengan poin terlambat) atau Hadir; di jurnal dan Rekap Darrel Hadir, tanpa
  Bolos.
- [ ] 22. **Tanpa tap.** **Guru BK:** batalkan skorsing Irfan. Irfan **tidak**
  di-tap. Lanjutannya Rabu.

## Rabu 6 Januari: hasil penutupan

```
php artisan simas:tutup-presensi
php artisan simas:tutup-jurnal
```

Penutupan 4 dan 5 Januari memberi Alpa dan poin kepada siswa tanpa tap atau
izin; itu diharapkan. Periksa **catatan poin per tanggal** di Profil Poin
Siswa (guru BK), bukan hanya totalnya.

- [ ] 11 (lanjutan). Rekap Kelas 4 Januari: Desirae Alpa, bukan Bolos, tanpa
  catatan bolos 4 Januari.
- [ ] 20 (lanjutan). Darrel tetap Hadir di kelas dan tidak ada catatan bolos 5
  Januari.
- [ ] 21 (lanjutan). Desirae menjadi Bolos dan ada catatan poin bolos 5
  Januari.
- [ ] 22 (lanjutan). Irfan Alpa, bukan Bolos. Lalu **operator:** **Koreksi**
  Presensi Harian Irfan 5 Januari menjadi Hadir. **Hasil:** di Rekap Irfan
  Hadir, catatan alpa 5 Januari dibatalkan, tanpa poin bolos.

## Mulai 9 Januari, tidak menahan merge

Batas 7 hari perlu tanggal tepat 7 hari lalu di semester Genap. Kirana dan
Lutfi sudah punya Alpa pada 2 Januari; izin tetap menggantikannya.

- [ ] 12a. **Awal permohonan sudah lewat 7 hari (dua hari).** **Sabtu 9
  Januari, wali W:** catat izin **Kirana** dari 2 sampai 14 Januari, dan izin
  **Lutfi** hanya untuk 2 Januari. **Senin 11 Januari** (10 Januari Minggu),
  jalankan `php artisan simas:terapkan-permohonan`. Pada kartu Kirana klik
  **Batalkan**, baca dialognya, lalu **tutup tanpa membatalkan**. **Hasil:**
  "Dibatalkan: 4–14 Januari. Tetap tercatat Izin: 2 Januari, karena sudah lewat
  batas 7 hari. Hubungi operator bila perlu diubah." dan "Bila siswa sudah
  masuk lebih cepat, pakai Masuk lebih cepat, paling awal 4 Januari."
  Lalu klik **Masuk lebih cepat** pada kartu yang sama, pilih 11 Januari.
  **Hasil:** "Izin dipendekkan" (tidak ditolak); dialog dan notifikasi hanya
  menyebut tanggal mulai 11 Januari; tanggal sekolah sebelumnya, termasuk 2
  Januari, tetap "Diterapkan" dan Presensi Harian-nya tetap Izin; 11 Januari
  dan sesudahnya "Dibatalkan" (3 dan 10 Januari "Dilewati" karena Minggu).
- [ ] 12b. **11 Januari, wali W:** klik **Batalkan** pada kartu Lutfi. **Hasil
  dialog:** "Tetap tercatat Izin: 2 Januari, karena sudah lewat batas 7 hari.
  Hubungi operator bila perlu diubah.", tanpa "Dibatalkan: ..." dan tanpa saran
  "Masuk lebih cepat". Klik "Ya, batalkan". **Hasil:** ditolak: "Tidak ada
  tanggal yang bisa dibatalkan: sudah lewat batas 7 hari. Hubungi operator."
  **Tangkapan layar:** akun wali W dan pesan itu.
- [ ] 12c. **11 Januari, operator** (tidak terikat 7 hari): di Permohonan Izin
  klik **Batalkan** pada permohonan Lutfi, baca dialognya, tutup tanpa
  membatalkan. **Hasil:** hanya hasil untuk 2 Januari; tidak ada "lewat batas 7
  hari", "Tetap tercatat", atau saran "Masuk lebih cepat".
- [ ] 12d. **Batal sebagian sungguhan. 11 Januari, wali W:** klik **Batalkan**
  pada kartu Kirana, lalu "Ya, batalkan". **Hasil:** dialog menyebut
  "Dibatalkan: 4–9 Januari. Tetap tercatat Izin: 2 Januari, karena sudah lewat
  batas 7 hari. ..." beserta saran "paling awal 4 Januari"; notifikasi "Izin
  dibatalkan" memuat kalimat "Dibatalkan ... Tetap tercatat ..." yang sama
  (tanpa saran); 2 Januari tetap "Diterapkan" dan Presensi Harian-nya Izin.

## Tidak bisa diuji lewat layar

Pembatalan yang tertahan karena semesternya berakhir, termasuk bila sekaligus
ada tanggal yang lewat batas 7 hari, tidak bisa disiapkan: tanggal Desember
sudah ditolak saat mencatat. Keduanya hanya diuji PHPUnit.

## Pemeriksaan data dev (gerbang merge)

Jalankan sesudah langkah Rabu, di `mariadb -u root -p simas_lasalimu_dev`.
Semua perintah hanya membaca (SELECT) dan tidak menampilkan alasan izin.

**Setiap baris di hasil pertama harus berjumlah 1 atau lebih**, kecuali baris
11 yang baru terisi sesudah langkah 12d dan tidak menahan merge:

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
