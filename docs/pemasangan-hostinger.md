# Pemasangan SIMAS di Hostinger

Catatan khusus Hostinger. Isinya hanya hal yang sudah terbukti di server.
Urutan perintah aplikasi (migrate, seeder, cache, super admin) tetap mengikuti
[pemasangan.md](pemasangan.md). Dokumen ini menjelaskan cara menjalankannya di
Hostinger.

## Keadaan server

- **Paket:** Business Web Hosting, dipakai bersama tujuh situs.
- **Versi PHP paket:** 8.2, dan **tidak boleh diubah** karena berlaku untuk
  situs lain. SIMAS memakai PHP 8.4 lewat jalur khusus di bawah.
- **PHP 8.4 di terminal:**

  ```bash
  /opt/alt/php84/usr/bin/php
  ```

- **Composer:**

  ```bash
  /opt/alt/php84/usr/bin/php /usr/local/bin/composer2
  ```

Di semua perintah `php artisan ...` dari `pemasangan.md`, ganti `php` dengan
`/opt/alt/php84/usr/bin/php`. Ganti juga `composer` dengan perintah Composer di atas.

## Pemasangan pertama (staging)

### 1. Tambahkan website

Staging ditambahkan sebagai **website tersendiri** di Hostinger. Folder situsnya
adalah `~/domains/<alamat>/`.

### 2. Akses repo private lewat deploy key

Repo diambil dengan deploy key **baca-saja** di `~/.ssh/simas_deploy`, lewat
alias host `github-simas` di `~/.ssh/config`:

```
Host github-simas
    HostName github.com
    User git
    IdentityFile ~/.ssh/simas_deploy
    IdentitiesOnly yes
```

Alamat clone memakai alias itu, bukan `github.com`:

```bash
git clone git@github-simas:<pemilik>/<repo>.git app
```

### 3. Susun folder situs

Isi folder situs `~/domains/<alamat>/`:

- `app/`: hasil clone;
- `public_html`: symlink ke `app/public`;
- `public_html_asli`: folder `public_html` bawaan Hostinger, yang diganti nama.

Perintah `mv` dan `ln` dijalankan **di folder situs**, bukan di dalam `app/`:

```bash
cd ~/domains/<alamat>
git clone git@github-simas:<pemilik>/<repo>.git app
mv public_html public_html_asli
ln -s app/public public_html
```

### 4. PHP 8.4 untuk web

Tambahkan blok berikut **di awal** `public/.htaccess`, persis seperti di
dokumentasi Hostinger:

```apache
<FilesMatch ".(php4|php5|php3|php2|php|phtml)$">
SetHandler application/x-lsphp84
</FilesMatch>
```

Lalu tandai file itu supaya perubahan lokal ini tidak mengganggu `git pull`:

```bash
cd ~/domains/<alamat>/app
git update-index --skip-worktree public/.htaccess
```

Kalau suatu saat `public/.htaccess` di repo ikut berubah, `git pull` akan
menolak menimpa file ini. Di saat seperti itu, cabut tandanya dulu dengan
`git update-index --no-skip-worktree public/.htaccess`. Setelah itu gabungkan
perubahannya, pastikan blok `FilesMatch` tetap di awal, lalu pasang tandanya lagi.

**Ekstensi foto.** Foto bukti jurnal mengajar dikecilkan dengan ekstensi
`gd`, dan arah foto dari kamera ponsel dibaca dengan ekstensi `exif`.
Periksa keduanya untuk PHP web dan PHP baris perintah:

```bash
/opt/alt/php84/usr/bin/php -m | grep -i -E "^(gd|exif)$"
```

Keluarannya harus memuat dua baris, `exif` dan `gd`. Kalau salah satu tidak
ada, aktifkan di hPanel (Advanced → PHP Configuration → PHP Extensions).
Tanpa `exif`, foto JPEG ditolak dengan pesan "Server belum bisa membaca arah
foto (ekstensi PHP exif belum aktif). Hubungi admin." Tanpa `gd`, foto tidak
bisa diproses sama sekali.

**Batas ukuran unggahan.** Foto paling besar 15 MB. Batas ini dipasang
di dua tempat di aplikasi, yaitu `PemrosesFoto::MAKS_BYTE` dan
`livewire.temporary_file_upload.rules` di `config/livewire.php`. Batas PHP
tidak boleh lebih kecil dari itu. Di hPanel (Advanced → PHP Configuration →
PHP Options), pastikan:

| Opsi | Nilai paling kecil |
|---|---|
| `upload_max_filesize` | `16M` |
| `post_max_size` | `20M` |
| `memory_limit` | `512M` (GD membuka foto 40 megapiksel di memori) |
| `max_execution_time` | `30` detik (atau `0`, tanpa batas) |

Nilai untuk web dibaca di hPanel. Nilai untuk PHP baris perintah bisa
dicek dengan perintah berikut, tetapi angkanya bisa berbeda dari web:

```bash
/opt/alt/php84/usr/bin/php -i | grep -E "^(upload_max_filesize|post_max_size|memory_limit|max_execution_time) "
```

Kalau batas PHP lebih kecil, foto di bawah 15 MB bisa ditolak dengan pesan
yang menyesatkan:
- `upload_max_filesize` terlalu kecil: guru melihat "Foto terlalu besar.
  Batasnya 15 MB.";
- `post_max_size` terlalu kecil: guru melihat "Foto gagal terkirim. Periksa
  sambungan internet, lalu pilih foto lagi.", padahal sambungannya baik.

Dengan nilai di tabel, pesan ukuran hanya muncul untuk foto di atas 15 MB.

Sesudah situs berjalan, unggah satu foto yang diambil dengan ponsel dalam
posisi tegak. Foto yang tersimpan harus tetap tegak, tidak terbaring.

### 5. Dependensi dan `.env`

```bash
cd ~/domains/<alamat>/app
/opt/alt/php84/usr/bin/php /usr/local/bin/composer2 install --no-dev --optimize-autoloader
cp -n .env.example .env
/opt/alt/php84/usr/bin/php artisan key:generate
/opt/alt/php84/usr/bin/php -r "echo 'base64:'.base64_encode(random_bytes(32)).PHP_EOL;"
```

`key:generate` dan perintah kunci NIK di atas **hanya untuk pemasangan
pertama**. Jangan menjalankan `key:generate` lagi di server yang sudah
dipakai: semua pengguna keluar dari sesi, dan seluruh NIK tidak bisa dibuka
lagi, juga dari backup database. Penjelasan lengkap ada di langkah 2
[pemasangan.md](pemasangan.md).

Isian `.env` yang wajib untuk Hostinger:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://<alamat>
DB_CONNECTION=mariadb
NIK_HMAC_KEY=base64:<hasil perintah kunci NIK>
```

`NIK_HMAC_KEY` wajib diisi. Tanpa kunci ini, NIK tidak bisa disimpan.

**Cadangkan `APP_KEY` dan `NIK_HMAC_KEY` terpisah dari backup database**,
misalnya di pengelola kata sandi milik sekolah. Backup database Hostinger
tidak memuat `.env`. Kalau `APP_KEY` hilang, semua NIK tidak bisa dibuka
lagi. Kalau `NIK_HMAC_KEY` hilang, semua NIK tidak bisa dicari lagi.

Isian `DB_*` lainnya mengikuti database yang dibuat di Hostinger. Setelah
`.env` terisi, batasi aksesnya:

```bash
chmod 600 .env
```

**Setiap kali `.env` diubah, jalankan ulang:**

```bash
/opt/alt/php84/usr/bin/php artisan optimize
```

Tanpa langkah ini, aplikasi tetap memakai nilai lama dari cache config.

### 6. Database, unggahan, cache, super admin

Ikuti langkah 3 sampai 6 di [pemasangan.md](pemasangan.md), dengan
`/opt/alt/php84/usr/bin/php` sebagai pengganti `php`:

```bash
/opt/alt/php84/usr/bin/php artisan migrate --force
/opt/alt/php84/usr/bin/php artisan db:seed --class=PeranDanIzinSeeder --force
/opt/alt/php84/usr/bin/php artisan db:seed --class=AturanPoinSeeder --force
/opt/alt/php84/usr/bin/php artisan db:seed --class=KodeSuratSeeder --force
/opt/alt/php84/usr/bin/php artisan storage:link
/opt/alt/php84/usr/bin/php artisan optimize
/opt/alt/php84/usr/bin/php artisan simas:buat-super-admin
```

### 7. Cron untuk antrean, pembersihan, dan penutupan presensi

Import siswa diperiksa dan disimpan di antrean, bukan di permintaan web.
Antrean dijalankan oleh **satu** cron yang memanggil penjadwal Laravel setiap
menit. Penjadwal itu menjalankan:

- `queue:work --stop-when-empty`: memproses job import, lalu berhenti saat
  antrean kosong. Selama satu worker masih berjalan, menit berikutnya tidak
  memulai worker kedua.
- `simas:bersihkan-import`, setiap 5 menit: import yang macet ditandai gagal,
  import yang 24 jam tidak dilanjutkan dibatalkan, dan file unggahan sisa
  serta file sementara yang lebih tua dari 1 hari dihapus.
- `simas:tutup-presensi`, setiap 15 menit: menutup hari presensi yang sudah
  lewat batas pulang. Yang diharapkan hadir tetapi tidak punya catatan
  ditandai alpa, dan yang hanya scan masuk diberi keterangan "Tidak scan
  pulang.". Hari yang terlewat saat cron mati dikejar otomatis, mulai dari
  tanggal **Presensi berlaku mulai** di menu Presensi → Pengaturan Presensi.
  Selama tanggal itu kosong, tidak ada hari yang ditutup, dan kios menolak
  semua scan; isi tanggal itu sebelum hari pertama presensi.
- `simas:tutup-jurnal`, setiap 15 menit: menutup jurnal mengajar tanggal
  yang sudah lewat. Jam mengajar tanpa jurnal ditandai tidak terisi (piket
  mengisi alasannya di Presensi → Jurnal Mengajar), dan siswa "tidak hadir"
  di presensi kelas menjadi bolos (sempat masuk gerbang sebelum jam itu
  berakhir) atau alpa. Dimulai dari tanggal **Jurnal mengajar berlaku
  mulai** di Pengaturan Presensi; selama kosong, jurnal tidak pernah
  ditutup.
- `simas:hitung-ulang-poin`, setiap hari pukul 01:30 (sesudah penutupan
  jurnal tanggal kemarin): menghitung ulang poin otomatis E-POIN (alpa,
  terlambat, bolos) untuk 7 hari terakhir sampai kemarin, jadi yang
  terlewat saat presensi dicatat atau dikoreksi ikut diperbaiki. Aman
  dijalankan berulang. Poin otomatis baru berlaku sesudah **Poin otomatis
  berlaku mulai** diisi di Pengaturan Presensi; selama kosong, tidak ada
  poin otomatis sama sekali, jadi pemasangan tidak menghasilkan poin
  mendadak. Rentang lain dijalankan manual, misalnya
  `php artisan simas:hitung-ulang-poin --dari=2026-11-01 --sampai=2026-11-25`
  (paling banyak 400 hari, `--sampai` paling lambat hari ini).
- Penutupan dan perubahan libur yang terjadi bersamaan mengandalkan isolasi
  transaksi MariaDB bawaan, **REPEATABLE READ** (gap lock). Jangan ubah
  `transaction_isolation` server atau koneksi ke READ COMMITTED. Periksa
  dengan `SELECT @@transaction_isolation;`; hasilnya harus `REPEATABLE-READ`.

**File sementara** ada di `storage/app/private/tmp`, bukan di folder temp
sistem. Yang disimpan di sana: file galat import yang diunduh operator
(bisa berisi NIK), template import, dan file contoh import. Folder temp
sistem dipakai bersama situs lain di hosting ini, jadi tidak dipakai.
Folder `tmp` dibuat otomatis saat pertama dibutuhkan dan tidak masuk git.

- File galat dan template dihapus begitu dikirim ke browser, juga kalau
  unduhan terputus di tengah jalan.
- File contoh import dihapus begitu disalin ke folder import.
- File yang gagal ditulis langsung dihapus.
- Sebuah file hanya tertinggal kalau proses PHP mati di antara pembuatan
  dan pengirimannya. File seperti itu dihapus oleh `simas:bersihkan-import`
  setelah 1 hari.

Folder `tmp` dibuat dengan izin `0700`, yaitu hanya bisa dibaca dan ditulis
oleh pengguna yang membuatnya. Di Hostinger, PHP untuk web dan cron
berjalan sebagai pengguna akun yang sama, jadi ini tidak masalah. Di server
yang pengguna cron atau SSH-nya berbeda dari pengguna web (misalnya VPS),
pastikan folder `storage/app/private/tmp` dimiliki pengguna web. Kalau
tidak, unduhan file galat dan template gagal dengan pesan "Tidak bisa
membuat file sementara".

**a. Isi `.env`.** Tambahkan, lalu jalankan `optimize`:

```dotenv
QUEUE_CONNECTION=database
```

Jangan isi `DB_QUEUE_RETRY_AFTER`. Bawaannya 1200 detik, dan nilai itu harus
tetap di atas batas waktu job import (900 detik).

**b. Cari path absolut folder aplikasi:**

```bash
cd ~/domains/<alamat>/app
pwd
```

Hasilnya misalnya `/home/u123456789/domains/<alamat>/app`. Path itu dipakai
utuh di baris cron; jangan pakai `~`.

**c. Buat cron di hPanel** → Advanced → Cron Jobs. Isi formnya begini:

- **Jenis:** pilih **Kustom**.
- **Perintah:**

  ```bash
  /opt/alt/php84/usr/bin/php /home/u123456789/domains/<alamat>/app/artisan schedule:run
  ```

- **Pilihan Umum:** biarkan kosong.
- **Kelima kolom jadwal** (menit, jam, hari, bulan, hari dalam minggu): di
  setiap kolom pilih opsi bertanda `(*)`, artinya "setiap". Jadwal yang
  tersimpan harus `* * * * *`.

Ganti `/home/u123456789/domains/<alamat>/app` dengan hasil `pwd` di atas.
Jangan pakai `php` saja: di cron, `php` adalah PHP 8.2 bawaan paket.

Perintahnya **tanpa pengalihan keluaran**. Hostinger menangkap sendiri
keluaran setiap cron, yang bisa dilihat lewat tombol **Lihat Output** di
daftar Cron Jobs. Pengalihan ke `storage/logs/cron.log` tidak menghasilkan
apa-apa di Hostinger.

Untuk hosting lain yang tidak menangkap keluaran cron, pakai versi dengan
pengalihan ke file:

```bash
/opt/alt/php84/usr/bin/php /home/u123456789/domains/<alamat>/app/artisan schedule:run >> /home/u123456789/domains/<alamat>/app/storage/logs/cron.log 2>&1
```

**d. Pastikan cron benar-benar berjalan.**

1. Lihat jadwalnya dikenali:

   ```bash
   /opt/alt/php84/usr/bin/php artisan schedule:list
   ```

   Harus ada `queue:work` (setiap menit), `simas:bersihkan-import`
   (setiap 5 menit), `simas:tutup-presensi` (setiap 15 menit),
   `simas:tutup-jurnal` (setiap 15 menit), dan `simas:hitung-ulang-poin`
   (setiap hari pukul 01:30).
2. Tunggu dua sampai tiga menit, lalu tekan **Lihat Output** pada cron itu
   di daftar Cron Jobs. Harus ada baris `Running [...] queue:work`. Kalau
   kosong atau berisi galat, periksa path PHP dan artisan di perintah cron.
3. Uji dari aplikasi: unggah file import. Dalam satu sampai dua menit status
   harus berubah dari "Menunggu diperiksa". Halaman import memberi tahu kalau
   setelah 3 menit belum diproses.

**Arti "Has Mutex" di `schedule:list`.** Tanda ini muncul di baris
`queue:work` selama sebuah worker sedang berjalan. Selama tanda itu ada,
penjadwal tidak memulai worker kedua. Ini wajar dan tidak perlu diapa-apakan.

Kalau worker dihentikan paksa oleh hosting, tanda itu tertinggal, tetapi
kedaluwarsa sendiri setelah 30 menit, sama dengan batas import macet.
Sesudah itu, menit berikutnya memulai worker baru. Untuk menghapusnya lebih
cepat:

```bash
/opt/alt/php84/usr/bin/php artisan schedule:clear-cache
```

Jalankan perintah ini hanya kalau tidak ada import yang sedang diproses,
yaitu peringatan "Import siswa sedang diproses" tidak tampil di panel.
Perintah ini menghapus tanda semua jadwal, juga milik worker yang masih
berjalan, sehingga menit berikutnya bisa memulai worker kedua.

**e. Batas waktu job.** Batas 900 detik per job hanya dipaksakan kalau
ekstensi `pcntl` ada (`/opt/alt/php84/usr/bin/php -m | grep pcntl`). Tanpa
`pcntl`, job yang tidak selesai ditandai gagal oleh `simas:bersihkan-import`
setelah 30 menit. Kalau job itu ternyata masih berjalan, hasilnya dibuang:
pemeriksaan tidak menimpa status gagal, dan simpan memeriksa ulang statusnya
tepat sebelum commit, lalu membatalkan seluruh transaksinya. Jadi tidak ada
data siswa yang setengah tersimpan, dan import yang ditandai gagal memang
tidak menyimpan apa pun.

**f. Jalankan import di luar jam sibuk.** Selama satu import diperiksa atau
disimpan, yang menunggu sampai import selesai adalah:

- penyimpanan data siswa, wali murid, hubungan wali, penempatan rombel, dan
  perubahan rombel;
- setiap penyimpanan di layar Pengguna dan layar Guru/Staf, serta perubahan
  profil sendiri (nama, nomor HP, alamat, foto);
- masuk dan keluar untuk akun siswa atau wali yang **diubah** oleh import
  itu (barisnya di file berbeda dari data di sistem).

Masuk dan keluar akun lain, termasuk dengan "Ingat saya", serta
mengaktifkan, menonaktifkan, dan mengatur ulang kata sandi, tidak menunggu.
Di laptop pengembang, 500 baris butuh sekitar 25 detik untuk pemeriksaan
dan 25 detik untuk simpan; di server bersama bisa lebih lama. Selama itu
setiap halaman panel menampilkan peringatan "Import siswa sedang
diproses". Karena itu:

- unggah dan simpan import di luar jam kerja tata usaha, misalnya sore atau
  malam;
- bagi data besar menjadi beberapa file, misalnya per tingkat, dan jalankan
  satu per satu;
- kalau ada yang melaporkan "Coba lagi" saat menyimpan data siswa atau akun,
  tunggu sampai peringatan di atas halaman hilang.

### 8. Periksa sebelum situs dibuka

```bash
/opt/alt/php84/usr/bin/php artisan about
```

Pastikan di bagian Environment tertulis **Debug Mode OFF**. Kalau masih ON,
periksa `APP_DEBUG=false` di `.env`, jalankan `optimize` lagi, lalu ulangi
pemeriksaan ini.

## Pembaruan

Pembaruan dijalankan dengan `scripts/perbarui.sh` dari folder `app/`:

```bash
cd ~/domains/<alamat>/app
PHP_BIN=/opt/alt/php84/usr/bin/php COMPOSER_PHAR=/usr/local/bin/composer2 bash scripts/perbarui.sh
```

Untuk melihat perintah yang akan dijalankan tanpa menjalankannya:

```bash
PHP_BIN=/opt/alt/php84/usr/bin/php COMPOSER_PHAR=/usr/local/bin/composer2 bash scripts/perbarui.sh --dry-run
```

Skrip ini menjalankan berurutan: pemeriksaan prasyarat (sebelum `down`),
`down`, backup database, `git pull --ff-only`,
`composer install --no-dev --optimize-autoloader`,
`migrate --force`, `PeranDanIzinSeeder`, `AturanPoinSeeder` (mengisi 43 butir
tata tertib, 8 prestasi, dan saldo awal, aman diulang, dan tidak menimpa bobot
yang diubah operator), `KodeSuratSeeder` (kode surat awal `421.3`, aman
diulang, dan tidak menimpa nama yang diubah operator), `optimize:clear`, `optimize`, `up`.

- **Skrip menjalankan ulang dirinya bila isinya berubah.** `git pull` bisa
  mengubah `scripts/perbarui.sh` sendiri, padahal proses yang sedang berjalan
  masih memakai isi lama. Karena itu skrip mencatat sidik isinya di awal;
  kalau sesudah `git pull` sidiknya berubah, skrip mencetak pesan lalu
  menjalankan ulang versi baru dengan pilihan dan variabel yang sama
  (`PHP_BIN`, `COMPOSER_PHAR`, `BACKUP_DIR`, `DUMP_BIN`). Lari kedua ini
  tidak masuk mode pemeliharaan, tidak backup, dan tidak `git pull` lagi; ia
  langsung mulai dari `composer install`, dan kalau gagal pesannya tetap
  menyebut file backup dari lari pertama. Pada `--dry-run` tidak ada pull dan
  tidak ada jalan ulang; skrip hanya mencetak bahwa ia akan dijalankan ulang
  bila isinya berubah.
  - **Peralihan.** Perubahan `scripts/perbarui.sh` yang datang ketika server
    masih memakai versi skrip **sebelum** perbaikan ini (termasuk pembaruan
    yang membawa perbaikan ini sendiri) tidak ikut terpakai dalam lari itu.
    Sesudahnya jalankan `bash scripts/perbarui.sh` sekali lagi dengan
    perintah yang sama, atau jalankan seeder atau langkah baru itu secara
    manual.
- Skrip menolak jalan kalau folder saat ini tidak berisi file `artisan`,
  `DUMP_BIN` diatur tetapi tidak bisa dijalankan, atau `BACKUP_DIR` berada
  di dalam folder aplikasi atau `public_html`. Pemeriksaan ini dijalankan
  **sebelum** `down`, sehingga situs tetap menyala kalau ada yang salah.
- **Backup database.** Sesudah `down` dan sebelum `git pull`, database dari
  `.env` di-dump ke `~/backup-simas/simas-<tanggal>-<jam>-UTC.sql.gz`.
  - Tanggal dan jam di nama file selalu UTC, ditandai `-UTC`. Contohnya,
    pembaruan pukul 22.08 WITA menghasilkan `simas-20261210-140803-UTC.sql.gz`
    (WIB = UTC+7, WITA = UTC+8, WIT = UTC+9). Skrip tidak memakai zona waktu
    sekolah karena zona itu disimpan di database (Pengaturan Sekolah), dan
    `APP_TIMEZONE` di `.env` hanya cadangan yang bisa berbeda.
  - Folder lain bisa dipilih dengan `BACKUP_DIR=<folder>`, asal di luar
    folder aplikasi dan di luar `public_html`. Kalau tidak, skrip menolak.
  - Kredensial dibaca dari `.env` dan tidak pernah dicetak, tidak muncul
    di daftar proses, dan tidak masuk riwayat perintah. `.env` tidak diubah.
  - Dump memakai `mariadb-dump` kalau ada, selain itu `mysqldump`. Alat lain
    bisa dipilih dengan `DUMP_BIN=<jalur>`.
  - Skrip berhenti kalau dump gagal, hasilnya kosong, atau hasilnya tidak
    diakhiri penanda `Dump completed`.
  - Sesudah backup berhasil, backup buatan skrip (`simas-*.sql.gz`) yang
    lebih dari 14 hari dihapus, hanya di folder backup itu. Backup lama
    tanpa akhiran `-UTC` ikut dihapus dengan cara yang sama.
- **Kalau satu langkah gagal**, skrip berhenti dan situs dibiarkan dalam mode
  pemeliharaan. Skrip mencetak nama langkah yang gagal, letak file backup
  (atau bahwa backup belum dibuat), dan perintah untuk menyalakan situs lagi:

  ```bash
  /opt/alt/php84/usr/bin/php artisan up
  ```

  Perbaiki penyebabnya dulu, ulangi langkah yang gagal dan langkah sesudahnya,
  baru nyalakan situs.

### Menguji backup di server

Jalankan sekali sesudah skrip ini pertama kali sampai di server, dari
folder `app/`. Pembaruan sungguhan baru dijalankan sesudah keempat uji
berikut sesuai.

1. **Dry-run.** Perintah dry-run di atas mencetak langkah "Backup database"
   di antara "Mode pemeliharaan" dan "Ambil kode terbaru", tanpa
   kredensial apa pun.
2. **Pembaruan biasa.** Jalankan perintah pembaruan di atas. Keluaran
   menyebut `Backup: /home/<pengguna>/backup-simas/simas-<tanggal>-<jam>-UTC.sql.gz
   (<ukuran>)`. Lalu periksa:

   ```bash
   ls -l ~/backup-simas
   gzip -t ~/backup-simas/simas-*.sql.gz && echo utuh
   zcat "$(ls -t ~/backup-simas/simas-*.sql.gz | head -n 1)" | tail -n 1
   history | tail -n 5
   ```

   Hasil yang diharapkan:
   - file bermode `-rw-------`;
   - jam di nama file baru sama dengan `date -u +%H%M` saat pembaruan
     (jam WITA dikurangi 8), diakhiri `-UTC`;
   - `utuh`;
   - baris terakhir `-- Dump completed on …`;
   - riwayat perintah tidak memuat kata sandi database.
3. **Dump gagal.** Jalankan dengan alat dump yang tidak ada:

   ```bash
   DUMP_BIN=/tidak/ada PHP_BIN=/opt/alt/php84/usr/bin/php COMPOSER_PHAR=/usr/local/bin/composer2 bash scripts/perbarui.sh
   ```

   Hasil yang diharapkan:
   - skrip berhenti dengan "DUMP_BIN=/tidak/ada tidak ditemukan atau tidak
     bisa dijalankan." dan "Berhenti sebelum mode pemeliharaan: situs tetap
     menyala.";
   - `artisan down` tidak dijalankan;
   - situs tetap berjalan normal (bukan halaman pemeliharaan).

4. **Folder backup terlarang.** Jalankan dengan
   `BACKUP_DIR=$(pwd)/storage/backup` di depan perintah yang sama. Skrip
   berhenti dengan "… ada di dalam folder aplikasi." dan "Berhenti sebelum
   mode pemeliharaan: situs tetap menyala." Situs tetap berjalan normal.

## Kesehatan Server

Halaman **Kesehatan Server** di panel admin (`/admin/kesehatan-server`) membaca
nilai dari PHP web yang sedang berjalan. Tersedia hanya untuk super_admin.

- **Versi database** ditampilkan sebagai baris informasi (tanda abu-abu "Info",
  tidak ada tanda Cukup/Kurang). Contoh: `mysql 12.3.4-MariaDB`.
- **Penjadwal (schedule:run)** dan **Penutupan jurnal terakhir berhasil**
  disimpan di database (tabel `settings`), sehingga tidak hilang sesudah
  `optimize:clear` atau pembaruan. Sebelumnya disimpan di cache; sekarang kedua
  catatan ini tetap ada sesudah pembaruan lewat `scripts/perbarui.sh`.

## Pemeliharaan

- **Pustaka pembaca QR kamera kios** (`public/vendor/kios-qr/`:
  barcode-detector dan zxing-wasm, beserta zxing-cpp di dalam file `.wasm`)
  di-commit sebagai file jadi dan **tidak** diperiksa `composer audit`. Setiap
  kali dependensi diperbarui (pembaruan Composer, pembaruan Filament atau
  Laravel), periksa juga secara manual advisory dan rilis ketiga proyek itu di
  GitHub. Kalau ada perbaikan keamanan, perbarui dengan langkah di
  `public/vendor/kios-qr/README.md`.
- **Jenis file `.wasm`.** Hostinger melayani `.wasm` sebagai `text/plain`.
  Karena itu `public/.htaccess` di repo memuat aturan berikut di akhir file,
  di luar blok rewrite:

  ```apache
  <IfModule mod_mime.c>
      AddType application/wasm .wasm
  </IfModule>
  ```

  Di server, `public/.htaccess` ditandai `skip-worktree` (langkah 4), jadi
  aturan ini baru sampai di server sesudah perubahannya digabung dengan cara
  di langkah 4. Sesudah pemasangan pertama, setiap pindah server, dan setiap
  deploy yang mengubah `public/.htaccess`, jalankan uji K1 di
  `docs/uji-manual-kios.md` dengan **Disable cache** menyala. Pembaca masih
  bisa berjalan dengan jenis yang salah (browser memakai cara muat yang lebih
  lambat), tetapi jenis yang benar membuat kamera siap lebih cepat.
