# Uji manual perpustakaan (putaran 2: denda, rekap bulanan, PDF)

PHPUnit sudah memeriksa rumus denda di batas (hari ke-0, ke-1, batas atas),
tagihan untuk tiap jenis pinjaman, lunas dan dibebaskan, penolakan batal
kembali, pembaca rekap, isi PDF, dan hak akses per peran. Yang tidak bisa
diperiksa PHPUnit: tampilan layar di HP dan laptop, tombol yang benar-benar
membuka tab PDF di peramban, masuk sebagai peran sungguhan di jendela
samaran, dan perilaku yang butuh **pergantian hari** (denda terlambat).
Daftar ini melengkapi `docs/uji-manual-perpustakaan.md` (putaran 1); jalankan
sebelum modul dipakai di staging.

Putaran 2 mencakup Pengaturan denda, tagihan denda otomatis, halaman Denda,
perkiraan denda, Rekap Perpustakaan bulanan, dan PDF rekap. Di luar cakupan
(tidak ada, jangan dicari): denda kartu RFID, perpanjangan pinjaman, label
barcode, pengingat WhatsApp, dan pembukuan kas.

**Cara mengisi:** setiap langkah bernomor punya kalimat **Hasil** yang
diharapkan. Bila yang tampil berbeda, langkah itu **tidak dicentang**; catat
teks yang tampil apa adanya sebagai temuan. Teks dalam tanda kutip adalah
pesan, label, atau judul persis dari kode.

**Aturan denda yang diuji (ringkas):**

- Terlambat: hanya pinjaman **perorangan siswa**, per **hari kalender**,
  dihitung dari yang lebih akhir di antara (jatuh tempo + 1 hari) dan
  `denda_mulai_berlaku`, sampai tanggal kembali inklusif. Nominal = hari x
  tarif, paling besar sebanyak denda hilang. Selama `denda_mulai_berlaku`
  kosong tidak ada denda terlambat sama sekali. Pinjam massal, pinjaman PTK,
  dan pinjaman Hilang tidak pernah kena denda terlambat.
- Hilang dan rusak: semua jenis pinjaman (perorangan, massal, PTK).
- Nominal disalin ke tagihan saat dibuat; mengubah pengaturan sesudahnya
  tidak mengubah tagihan lama.
- Status tagihan: Belum dibayar, Lunas, Dibebaskan (alasan wajib). Final.

## Prasyarat

Sama dengan putaran 1 (akun uji per peran, masing-masing di jendela samaran
sendiri; tahun ajaran aktif dengan semester Genap; kartu presensi aktif).
Tambahan untuk putaran 2:

1. **Siswa A, B, C**: tiga siswa aktif dalam satu rombel tahun ajaran aktif
   (sebut **Rombel contoh**), masing-masing dengan kartu presensi aktif dan
   akun aktif. Satu **PTK guru** berkartu aktif (sebut **PTK uji**; boleh
   sama dengan petugas perpustakaan guru).
2. Akun: **petugas perpustakaan guru** dan **petugas perpustakaan tendik**
   (keduanya dipilih di Pengaturan Perpustakaan), **petugas persuratan**,
   **operator**, **kepala sekolah** (PTK di Pengaturan Sekolah, bukan
   petugas perpustakaan), **guru biasa**, **tendik biasa**, dan satu
   **siswa** berakun.
3. Judul uji dari `PerpustakaanContohSeeder`: "Contoh: Matematika Paket
   Kelas X" (40), "Contoh: Bahasa Indonesia Paket Kelas X" (35), "Contoh:
   Fisika Paket Kelas XI" (30), "Contoh: Buku Pegangan Guru Matematika" (3),
   "Contoh: Pengetahuan Umum Nusantara" (5), "Contoh: Novel Perantau" (4),
   "Contoh: Kumpulan Cerpen Pesisir" (2), "Contoh: Kamus Besar Bahasa
   Indonesia" (2).
4. **Dua hari berurutan** untuk bagian C. Hari pertama disebut **hari D**,
   hari kedua **hari D+1** (besok, dalam zona waktu sekolah). Hindari hari D
   yang jatuh pada akhir bulan: rekap bulan memakai tanggal, jadi D dan D+1
   sebaiknya dalam bulan yang sama.

## A. Persiapan database dev

Langkah ini dijalankan Riyan sendiri; pelaksana tidak pernah menjalankan
`migrate` atau seeder di database dev.

1. Cadangkan database dev lebih dulu (kata sandi diketik saat diminta,
   jangan ditulis di perintah):

   ```bash
   mkdir -p /d/backup
   mysqldump -u root -p --single-transaction --routines --triggers <nama_database> > /d/backup/dev-sebelum-perpustakaan-2.sql
   ```

   Hasil: file tidak kosong dan baris terakhirnya `-- Dump completed on ...`.
   Jangan lanjut bila file kosong.
2. Periksa daftar yang menunggu (hanya baca):
   `php artisan migrate:status --pending`. Harus tepat dua baris:
   1. `2026_12_21_100000_create_denda_perpustakaan_table`;
   2. `2026_12_21_100000_tambah_denda_ke_pengaturan_perpustakaan` (settings
      migration di `database/settings`: tarif terlambat 1.000, hilang
      50.000, rusak 15.000, `denda_mulai_berlaku` kosong; dijalankan
      perintah `migrate` yang sama oleh spatie/laravel-settings).

   Keduanya berstatus `Pending` (keluaran dibaca pada saat dokumen ini
   disusun; bila daftarnya berbeda, berhenti dan periksa dulu). Lalu
   jalankan `php artisan migrate`. Hasil: kedua baris berjalan tanpa galat.
3. **Sebelum seeder** (uji K-izin): masuk sebagai **operator** di jendela
   samaran. Hasil: di grup **Perpustakaan** panel `/admin` hanya ada
   **Pengaturan Perpustakaan**; menu **Rekap Perpustakaan** belum ada, dan
   membuka `/admin/rekap-perpustakaan` ditolak (403).
4. Jalankan seeder izin: `php artisan db:seed --class=PeranDanIzinSeeder`
   (memberi operator izin `View:RekapPerpustakaan`). Di staging dan produksi
   `scripts/perbarui.sh` menjalankannya sendiri. Hasil: muat ulang `/admin`
   sebagai operator (keluar lalu masuk bila menu belum berubah): menu
   **Rekap Perpustakaan** tampil di grup **Perpustakaan**.
5. Data rekaan putaran 1 sudah ada; bila belum:
   `php artisan db:seed --class=PerpustakaanContohSeeder`. Seeder ini hanya
   mengisi buku dan e-book; **tidak ada data pinjaman atau denda rekaan**,
   jadi semua data denda di bawah dibuat lewat layar.

> **Penting untuk seluruh uji hak akses:** uji WAJIB dilakukan dengan masuk
> sebagai peran yang diuji, bukan super admin. Super admin melewati semua
> pemeriksaan izin (Gate::before). Khusus uji operator: harus login sebagai
> **operator**, bukan super admin, atau menu yang hilang tidak akan kelihatan.

## B. Pengaturan denda (/admin, operator)

Masuk sebagai **operator**, **Perpustakaan, Pengaturan Perpustakaan**.

1. Baca keterangan di bawah judul. Hasil: memuat "Denda terlambat per hari:
   Rp1.000 (mulai: belum berlaku), hilang: Rp50.000, rusak: Rp15.000."
2. Tekan **Ubah pengaturan**. Hasil: kolom "Denda terlambat per hari (Rp)"
   1000, "Denda buku hilang (Rp)" 50000, "Denda buku rusak (Rp)" 15000, dan
   "Denda terlambat berlaku mulai" **kosong**. Batal.
3. Isi "Denda terlambat berlaku mulai" dengan **tanggal kemarin**, simpan.
   Hasil: ditolak di kolom itu dengan pesan "Denda berlaku mulai tidak boleh
   sebelum hari ini (<tanggal hari ini, tahun-bulan-hari>)."; pengaturan
   tidak berubah.
4. Isi "Denda buku hilang (Rp)" **10000001**, simpan. Hasil: ditolak di
   kolom itu (batas 0 sampai 10.000.000 rupiah; pesan dari kolom atau
   "Denda buku hilang harus bilangan bulat 0 sampai 10.000.000 rupiah.").
   Isi **-1**: ditolak serupa.
5. Isi "Denda buku rusak (Rp)" **10000000** (batas atas) dan simpan. Hasil:
   pemberitahuan "Pengaturan perpustakaan disimpan"; keterangan menampilkan
   Rp10.000.000. Ubah kembali ke **15000** dan simpan.
6. Isi "Denda buku rusak (Rp)" **0**, simpan. Hasil: tersimpan (0 berarti
   tidak ditagih). Ubah kembali ke **15000**.
7. **Aturan K1 (denda hilang wajib lebih dari 0 selama denda terlambat
   berlaku):** isi "Denda buku hilang (Rp)" **0** dengan "Denda terlambat per
   hari (Rp)" tetap **1000**, simpan. Hasil: ditolak di kolom "Denda buku
   hilang (Rp)" dengan pesan "Denda hilang harus lebih dari 0 selama denda
   terlambat berlaku, karena denda hilang menjadi batas atas denda terlambat.";
   pengaturan tidak berubah (keterangan masih "hilang: Rp50.000"). Lalu isi
   "Denda terlambat per hari (Rp)" **0** **dan** "Denda buku hilang (Rp)"
   **0**, simpan. Hasil: tersimpan (kedua jenis tidak ditagih). Kembalikan:
   "Denda buku hilang (Rp)" **50000** dan "Denda terlambat per hari (Rp)"
   **1000**, simpan. Hasil: tersimpan. Rumus batas atas denda terlambat tidak
   berubah; pemakaiannya diperlihatkan di bagian C langkah 12.
8. Batas hari pinjam siswa tidak berubah: "Batas pinjam perorangan siswa
   (hari)" tetap 7. Hasil: keterangan masih menyebut "Batas pinjam
   perorangan siswa: 7 hari."

## C. Denda otomatis (hari D dan hari D+1)

Denda terlambat butuh pergantian hari: jatuh tempo paling awal adalah hari
pinjam (tidak boleh sebelumnya) dan tanggal sistem tidak boleh diubah. Jadi
data dibuat pada hari **D** dan diselesaikan pada hari **D+1**. Rumus di
batas (hari ke-0, ke-1, ke-7, batas atas 50 hari, tanggal mulai di tengah
rentang) dijaga test otomatis `DendaServiceTest` (24 test) dan tidak bisa
diperlihatkan penuh lewat layar dalam dua hari.

Masuk sebagai **petugas perpustakaan** (guru), panel `/guru`.

### C1. Hari D: sebelum denda_mulai_berlaku diisi

1. **Pinjam**, kartu **Siswa A**, judul "Contoh: Matematika Paket Kelas X",
   **Jatuh tempo (opsional)** = **hari D** (hari ini). Hasil: "Pinjaman
   dicatat". Sebut ini **P1**.
2. **Pinjam**, kartu **Siswa C**, judul "Contoh: Bahasa Indonesia Paket
   Kelas X", jatuh tempo hari D. Hasil: dicatat. Sebut ini **P3**.
3. **Pinjam**, kartu **Siswa B**, judul "Contoh: Bahasa Indonesia Paket
   Kelas X", jatuh tempo hari D. Sebut ini **P2**. Di **Belum Kembali**,
   aksi **Kembali** pada baris P2 **hari ini juga** (hari ke-0: kembali tepat
   di jatuh tempo). Hasil: "Pinjaman dikembalikan"; **Denda** tidak punya
   tagihan baru (daftar masih kosong atau tanpa baris P2).
4. **Pinjam Massal**, judul "Contoh: Fisika Paket Kelas XI", **Rombel
   contoh**, Siswa A, B, C tercentang, jatuh tempo **dikosongkan** (bawaan
   hari ini), **Catat**. Hasil: "3 siswa dicatat meminjam". Sebut ini
   **M1**.
5. **Pinjam**, kartu **PTK uji**, judul "Contoh: Kamus Besar Bahasa
   Indonesia", jatuh tempo hari D. Hasil: dicatat. Sebut ini **K-PTK**.
6. Masuk sebagai **operator**, **Ubah pengaturan**, isi "Denda terlambat
   berlaku mulai" dengan **tanggal hari D**, simpan. Hasil: "Pengaturan
   perpustakaan disimpan"; keterangan memuat "(mulai: <tanggal hari D>)".
   Selama kolom ini kosong tidak ada denda terlambat sama sekali (dijaga
   test `test_tanpa_denda_mulai_berlaku_tidak_ada_tagihan_terlambat`). Bila
   ingin membuktikannya di layar, lewati langkah ini lebih dulu, kembalikan
   satu pinjaman perorangan yang terlambat pada D+1 (hasil: tanpa tagihan),
   lalu isi tanggal dan ulangi dengan pinjaman perorangan lain.

### C2. Hari D: rusak dan hilang untuk tiga jenis pinjaman

Tidak butuh pergantian hari. Sebagai **petugas perpustakaan**:

7. **Pinjam**, **Siswa A**, "Contoh: Novel Perantau"; **Pinjam**, **Siswa
   B**, "Contoh: Kumpulan Cerpen Pesisir"; **Pinjam**, **PTK uji**,
   "Contoh: Buku Pegangan Guru Matematika" dan "Contoh: Pengetahuan Umum
   Nusantara" (keduanya jatuh tempo bawaan); **Pinjam Massal** "Contoh:
   Pengetahuan Umum Nusantara" ke **Rombel contoh** (A, B, C tercentang).
   Hasil: semuanya tercatat.
8. **Belum Kembali**, lalu:
   - Siswa A, "Novel Perantau": **Kembali rusak**, konfirmasi. Hasil:
     "Pinjaman dikembalikan (rusak)".
   - Siswa B, "Kumpulan Cerpen Pesisir": **Hilang**, konfirmasi. Hasil:
     "Buku dinyatakan hilang".
   - PTK uji, "Buku Pegangan Guru Matematika": **Kembali rusak**. PTK uji,
     "Pengetahuan Umum Nusantara": **Hilang**.
   - Baris massal "Pengetahuan Umum Nusantara": Siswa A **Kembali rusak**,
     Siswa B **Hilang**, Siswa C **Kembali** biasa.
9. **Denda** (menu `/guru/denda`, judul tabel "Tagihan denda"). Hasil
   (bawaan saringan Status = Belum dibayar): **6 tagihan baru**, yaitu
   Rusak Rp15.000 untuk Siswa A (Novel), PTK uji (Buku Pegangan Guru), dan
   Siswa A (Pengetahuan Umum, massal); Hilang Rp50.000 untuk Siswa B
   (Cerpen), PTK uji (Pengetahuan Umum), dan Siswa B (Pengetahuan Umum,
   massal). Kolom **Hari** "-" untuk semuanya. **Tidak ada** tagihan Siswa C
   (dikembalikan baik-baik) dan tidak ada tagihan Terlambat.
10. **Ubah pengaturan nominal sesudah tagihan ada:** sebagai **operator**
    ubah "Denda buku rusak (Rp)" menjadi **20000** dan "Denda buku hilang
    (Rp)" menjadi **60000**, simpan. Kembali sebagai petugas, **Denda**.
    Hasil: nominal tagihan lama **tetap** Rp15.000 dan Rp50.000 (tidak
    berubah menjadi Rp20.000 atau Rp60.000). Lalu operator **mengembalikan**
    pengaturan ke 15000 dan 50000 dan menyimpan. (Tagihan baru dengan
    nominal baru sengaja tidak dibuat di langkah ini supaya angka rekap di
    bagian E tetap sesuai hitungan; hal itu dijaga test otomatis.)

### C3. Hari D+1: terlambat sungguhan

Masuk sebagai **petugas perpustakaan** pada hari D+1.

11. **Belum Kembali**. Hasil: P1, P3, ketiga baris M1, dan K-PTK tampil
    dengan jatuh tempo merah (lewat jatuh tempo) dan kolom **Perkiraan
    denda**: P1 dan P3 "Rp1.000 (belum ditagih)" (satu hari terlambat);
    baris M1 dan K-PTK "-" (massal dan PTK tidak kena denda terlambat).
    Saringan "Hanya yang lewat jatuh tempo" menampilkan keenam baris itu.
    Perkiraan itu tidak tersimpan: **Denda** belum menampilkan tagihan
    Terlambat.
12. **P3 dikembalikan tanpa denda terlambat (tarif 0):** sebagai
    **operator** ubah "Denda terlambat per hari (Rp)" menjadi **0** **dan**
    "Denda buku hilang (Rp)" menjadi **0**, simpan (aturan K1 mengizinkan
    hilang 0 hanya bila tarif terlambat 0; lihat B.7). Hasil sebagai
    petugas: kolom **Perkiraan denda** P3 menjadi "-". **Kembali** pada P3.
    Hasil: **tidak ada** tagihan Terlambat untuk P3. Pulihkan: operator
    mengubah "Denda buku hilang (Rp)" kembali ke **50000** dan "Denda
    terlambat per hari (Rp)" kembali ke **1000**, simpan.
13. **Kembali** pada P1 (Siswa A, "Contoh: Matematika Paket Kelas X"),
    jatuh tempo kemarin. Hasil: "Pinjaman dikembalikan"; di **Denda**
    muncul **1 tagihan Terlambat** untuk Siswa A: kolom Hari **1**, Nominal
    **Rp1.000**, Status "Belum dibayar" (hari D+1 dihitung dari max(jatuh
    tempo + 1, tanggal mulai) = hari D+1 sampai hari D+1).
14. **Pinjam Massal** M1: aksi **Kembalikan** pada kelompok "Contoh: Fisika
    Paket Kelas XI" tanpa pengecualian. Hasil: "3 pinjaman dikembalikan";
    **tidak ada** tagihan baru di **Denda** (massal terlambat tanpa denda).
15. **Belum Kembali**, **Kembali** pada K-PTK (PTK uji, "Kamus Besar Bahasa
    Indonesia", jatuh tempo kemarin). Hasil: dikembalikan; **tidak ada**
    tagihan baru (PTK terlambat tanpa denda).
16. Bila hari ke-2 dan seterusnya diuji (opsional, hari D+2): pinjam dengan
    jatuh tempo hari D, kembalikan pada D+2: tagihan **2 hari, Rp2.000**.
17. Setelah langkah 13 sampai 15 dan **sebelum** bagian D menyelesaikan
    tagihan, daftar **Denda** (Status Belum dibayar) berisi tepat 7 tagihan:
    6 dari bagian C2 ditambah 1 Terlambat Rp1.000 (Siswa A). Tidak ada
    tagihan untuk Siswa C, kelompok M1, K-PTK, maupun P2 dan P3.

## D. Halaman Denda (/guru, petugas)

Masuk sebagai **petugas perpustakaan** (guru), **Denda**
(`/guru/denda`). Menu **Denda** ada di grup perpustakaan.

1. Saringan **Status** bawaan "Belum dibayar". Ganti ke "Lunas": kosong.
   Ganti ke "Dibebaskan": kosong. Kembalikan. Saringan **Jenis**: pilih
   "Hilang", hanya tagihan Hilang yang tampil; "Rusak" dan "Terlambat"
   serupa. Kolom: Peminjam (nama siswa atau PTK), Judul, Jenis, Hari,
   Nominal (format "Rp50.000"), Status, Ditagih, Selesai; kolom "Alasan
   dibebaskan" bisa ditampilkan lewat pemilih kolom.
2. Pada tagihan **Rusak Rp15.000 Siswa A (Novel Perantau)** tekan **Lunas**.
   Hasil: dialog "Tandai denda lunas" dengan "Tagihan ditandai sudah dibayar
   dan tidak bisa diubah lagi."; konfirmasi: pemberitahuan "Denda dilunasi";
   baris hilang dari saringan bawaan; di saringan "Lunas" muncul dengan
   kolom Selesai terisi hari ini.
3. Pada tagihan **Hilang Rp50.000 Siswa B (Cerpen)** tekan **Bebaskan**.
   Hasil: dialog "Bebaskan denda" dengan "Tagihan dibebaskan dan tidak bisa
   diubah lagi. Alasan wajib diisi.". Kosongkan "Alasan pembebasan" dan
   kirim: ditolak (kolom wajib); status tetap Belum dibayar.
4. Isi alasan hanya spasi (beberapa ketukan spasi) dan kirim. Hasil:
   ditolak (kolom wajib, atau pemberitahuan merah "Alasan pembebasan wajib
   diisi."); status tetap.
5. Isi alasan **"Keluarga tidak mampu"** dan kirim. Hasil: pemberitahuan
   "Denda dibebaskan"; di saringan "Dibebaskan" baris itu tampil, dan kolom
   "Alasan dibebaskan" memuat alasan itu.
6. Final: pada tagihan Lunas dan Dibebaskan **tidak ada** tombol Lunas atau
   Bebaskan (di saringan masing-masing).
7. **Batal kembali ditolak bila ada tagihan** (kerjakan pada hari D+1,
   sesudah langkah C3.13 sampai C3.15): **Belum Kembali, Lihat yang
   dikembalikan hari ini**, pada baris **P1** (Siswa A, "Contoh: Matematika
   Paket Kelas X", yang kena tagihan Terlambat) tekan **Batal kembali**,
   konfirmasi. Hasil: pemberitahuan merah "Pengembalian ini sudah punya
   tagihan denda dan tidak bisa dibatalkan."; P1 tetap dikembalikan. Pada
   baris **K-PTK** (dikembalikan hari ini **tanpa tagihan**) **Batal
   kembali** berhasil ("Pengembalian dibatalkan"); lalu **Lihat yang belum
   kembali** dan **Kembali** lagi pada K-PTK supaya angka rekap tetap.
8. **Cek Tanggungan** (`/guru/cek-tanggungan`), pindai kartu **Siswa A**
   atau cari namanya. Hasil: ringkasan memuat "Denda belum dibayar Rp...."
   (jumlah semua tagihan Belum dibayar Siswa A dari semua pinjaman, mis.
   Rp15.000 untuk rusak massal plus Rp1.000 terlambat bila belum selesai).
   Siswa yang masih memegang buku yang terlambat: kalimat "Perkiraan denda
   terlambat yang masih berjalan Rp1.000 (perkiraan, belum ditagih)."
   (hanya selama bukunya belum kembali, mis. P3 sebelum dikembalikan di langkah C3.12).
   Siswa tanpa buku dan tanpa denda: "Tidak ada tanggungan perpustakaan."
   Tagihan Lunas dan Dibebaskan **tidak** dihitung.
9. **Ubah status** (operator, menu **Siswa**): pada siswa yang punya denda
   Belum dibayar (dan/atau buku), buka aksi **Ubah status**. Hasil: modal
   menampilkan "Perhatian: ..." yang memuat kalimat "Denda belum dibayar
   Rp..." dan, bila ada, kalimat perkiraan, lalu "Pinjaman tidak ikut
   berubah dan perubahan status tidak dihalangi." Batalkan atau simpan
   (sebagai Aktif kembali bila diubah; pulihkan statusnya).
10. **Belum Kembali**: kolom "Perkiraan denda" hanya tampil di tampilan
    "belum kembali" (tidak di "dikembalikan hari ini"); nilainya "-" bila
    belum terlambat, bila `denda_mulai_berlaku` kosong, atau untuk pinjaman
    massal dan PTK; "Rp... (belum ditagih)" untuk perorangan siswa yang
    terlambat. Cocokkan dengan langkah C3.11.

## E. Rekap bulanan (layar dan PDF)

Rekap diuji sesudah bagian C dan D (pada hari D+1). Catat **angka rekap
bulan berjalan sebelum bagian C** (baseline) di kertas bila database dev
sudah punya pinjaman atau denda bulan ini; bandingkan **selisih**. Bila
database dev bersih, angka di bawah berlaku apa adanya.

1. Masuk sebagai **petugas perpustakaan** di `/guru`: menu **Rekap
   Perpustakaan** (`/guru/rekap-perpustakaan`) tampil. Pilih bulan di
   saringan "Bulan" (bawaan bulan berjalan; 24 bulan ke belakang). Hasil:
   keterangan "Hanya angka, tanpa nama siswa. Keadaan akhir bulan dihitung
   pada <hari ini> (hari ini, bulan masih berjalan)." Bagian Koleksi,
   "Sirkulasi bulan ini", "Judul paling sering dipinjam", "Belum kembali
   pada <tanggal>", dan "Denda" tampil. **Tidak ada nama siswa** di mana
   pun.
2. Koleksi (bulan berjalan): tabel hanya berkolom **"Jenis buku", "Judul
   aktif", dan "Eksemplar"** (tidak ada kolom "Tersedia"); keterangan di
   bawah judul "Koleksi": "Judul aktif dan eksemplar adalah keadaan saat
   ini." Pilih **bulan lalu**: kolom dan keterangan sama (tidak ada teks
   "Tersedia" di mana pun), dan keterangan di atas "Keadaan akhir bulan
   dihitung pada <tanggal terakhir bulan lalu>" tanpa "(hari ini, ...)".
3. Sirkulasi bulan berjalan, selisih dari baseline (pinjaman hari D, cocok
   bila semua data bagian C dan D dibuat di bulan ini): Perorangan siswa
   **+5** (P1, P2, P3, Novel, Cerpen), "Massal per rombel" **+2 kelompok**
   dan **+6** eksemplar (M1 dan Pengetahuan Umum), PTK **+3** (Kamus, Buku
   Pegangan Guru, Pengetahuan Umum), "Jumlah dipinjam" **+14**. "Eksemplar
   kembali bulan ini" sesuai jumlah **Kembali** (bukan Hilang) yang Anda
   lakukan; pinjaman Hilang masuk "Dinyatakan hilang bulan ini" (**+3**
   eksemplar: Cerpen, PTK Pengetahuan Umum, massal Siswa B).
4. "Judul paling sering dipinjam": "Contoh: Fisika Paket Kelas XI" bertambah
   sedikitnya 3 dan "Contoh: Pengetahuan Umum Nusantara" sedikitnya 4
   (massal 3 + PTK 1), sebagai bukti pinjam massal ikut terhitung per
   eksemplar.
5. "Belum kembali pada <hari ini>": "Eksemplar belum kembali" dan "Di
   antaranya lewat jatuh tempo" sama dengan baseline bila semua pinjaman uji
   sudah dikembalikan. Untuk melihatnya berubah, lakukan langkah ini **sebelum**
   langkah C3.13 sampai C3.15 pada hari D+1: kedua angka bertambah **6**
   (P1, P3, M1 x3, K-PTK).
6. Denda (bulan berjalan, sesudah bagian C dan D, selisih dari baseline):
   - "Ditagih bulan ini: Terlambat" **1 tagihan, Rp1.000** (P1);
   - "Ditagih bulan ini: Hilang" **3 tagihan, Rp150.000**;
   - "Ditagih bulan ini: Rusak" **3 tagihan, Rp45.000**;
   - "Ditagih bulan ini (jumlah)" **7 tagihan, Rp196.000**;
   - "Lunas bulan ini" **1, Rp15.000** dan "Dibebaskan bulan ini" **1,
     Rp50.000** (langkah D.2 dan D.3; sesuaikan bila Anda menyelesaikan
     tagihan lain);
   - "Belum dibayar pada <hari ini>" **5 tagihan, Rp131.000**.
   Bila Anda membuat tagihan tambahan di C2.10 atau uji lain, sesuaikan
   hitungannya. **Tidak ada hitungan ganda:** satu tagihan hanya masuk satu
   baris "Ditagih bulan ini" dan, bila diselesaikan, satu baris Lunas atau
   Dibebaskan; "Belum dibayar" memuat sisa yang belum diselesaikan.
7. Kalimat keterangan Denda: "Ditagih menurut tanggal tagihan dibuat; lunas
   dan dibebaskan menurut tanggal diselesaikan; belum dibayar menurut
   keadaan pada <tanggal>. Tanpa pembukuan kas."
8. Masuk sebagai **kepala sekolah** (PTK di Pengaturan Sekolah, bukan
   petugas): `/guru`. Hasil: menu **Rekap Perpustakaan** tampil, halaman
   `/guru/rekap-perpustakaan` terbuka dengan angka yang sama dengan petugas;
   tidak ada halaman perpustakaan lain.
9. Masuk sebagai **operator** di `/admin`: **Perpustakaan, Rekap
   Perpustakaan** (`/admin/rekap-perpustakaan`) menampilkan angka yang sama.
   Ulangi sebagai **super admin**: sama.
10. **Unduh PDF** (tombol di kepala halaman, di `/guru` dan `/admin`).
    Hasil: tab baru terbuka berisi PDF "Rekap Perpustakaan Bulan <bulan
    tahun>" untuk bulan yang sedang dipilih di halaman (ganti bulan di
    saringan, lalu Unduh PDF lagi: bulan di PDF ikut berganti); nama berkas
    `rekap-perpustakaan-<tahun>-<bulan>.pdf`. Isi: **satu halaman** A4
    tegak, kop sekolah, angka sama dengan layar, **tanpa kode QR**, **tanpa
    nama siswa**, tabel Koleksi **tanpa kolom "Tersedia"** (hanya Jenis
    buku, Judul aktif, Eksemplar; tidak ada teks "Tersedia" di PDF), dan blok
    tanda tangan dua kolom:
    "Mengetahui, Kepala Sekolah" (nama dan "NIP." kepala sekolah yang
    menjabat; titik-titik bila belum diatur) dan "Petugas Perpustakaan"
    (nama dan NIP hanya bila yang mencetak adalah petugas; bila operator
    atau kepala sekolah yang mencetak, dikosongkan untuk diisi tangan).
11. Cetak sebagai petugas, lalu sebagai operator. Hasil: kolom nama petugas
    terisi pada cetakan petugas dan titik-titik pada cetakan operator.
12. PDF bukan dokumen resmi: tidak ada pratinjau persetujuan, tidak ada
    verifikasi, tidak ada nomor surat.

## F. Hak akses 403

Masuk sebagai peran yang diuji (bukan super admin). Buka alamat langsung,
bukan lewat menu.

| Peran | `/guru/denda` | `/guru/rekap-perpustakaan` | `/admin/rekap-perpustakaan` | PDF `/perpustakaan/rekap/<tahun-bulan>/pdf` |
|---|---|---|---|---|
| Petugas perpustakaan (guru atau tendik) | terbuka | terbuka | tidak ada menu (403) | terbuka |
| Kepala sekolah (bukan petugas) | **403** | terbuka | tidak bisa (403 atau tidak masuk panel) | terbuka |
| Operator (sudah seeder izin) | **403** di `/guru` | **403** di `/guru` | terbuka | terbuka |
| Super admin | tidak diuji di sini | tidak diuji di sini | terbuka | terbuka |
| Guru biasa | **403** | **403** | tidak ada | **403** |
| Tendik biasa | **403** | **403** | tidak ada | **403** |
| Petugas persuratan (bukan petugas perpustakaan) | **403** | **403** | tidak ada | **403** |
| Siswa | **403** | **403** | tidak ada | **403** |
| Tamu (belum masuk) | diarahkan ke halaman masuk | diarahkan | diarahkan | diarahkan ke halaman masuk |

1. Cocokkan setiap sel dengan hasil login sebenarnya; catat sel yang
   berbeda sebagai temuan.
2. **Operator tanpa izin hasil seeder:** sebelum langkah A.4 (di database
   yang belum diseeder), operator tidak punya menu **Rekap Perpustakaan** di
   `/admin` dan PDF-nya 403. Setelah seeder, terbuka (langkah A.3 dan A.4
   sudah memeriksa).
3. **PDF dengan alamat langsung** sebagai petugas: bulan sah (mis. bulan
   berjalan) terbuka; bulan sesudah bulan berjalan (mis.
   `/perpustakaan/rekap/2099-01/pdf`) dijawab **422** "Rekap hanya tersedia
   sampai bulan berjalan."; bulan yang tidak sah (mis. `2026-13`) dijawab
   **422** "Bulan rekap tidak sah."; bentuk yang bukan `tahun-bulan` (mis.
   `/perpustakaan/rekap/abc/pdf`) dijawab 404.
4. **Pencabutan hak di tengah sesi:** buka halaman **Denda** sebagai
   petugas di jendela A. Di jendela B, operator mengosongkan petugas di
   Pengaturan Perpustakaan. Di jendela A tekan **Lunas** pada sebuah tagihan.
   Hasil: tidak berhasil (halaman 403 atau pemberitahuan merah "Hanya
   Petugas Perpustakaan yang boleh ..."); tagihan tetap Belum dibayar. Pulihkan
   petugas sesudahnya.
5. **Kepala sekolah bukan petugas:** coba `/guru/denda` dan
   `/guru/belum-kembali`. Hasil: 403 (hanya Rekap yang terbuka bagi
   kepala sekolah).

## G. Pengembalian data uji

1. Operator: **Pengaturan Perpustakaan, Ubah pengaturan**: kosongkan
   "Denda terlambat berlaku mulai" (pilihan tanggal dihapus), pulihkan
   nominal 1000 / 50000 / 15000, simpan. Hasil: keterangan "mulai: belum
   berlaku".
2. Aktifkan kembali akun yang dinonaktifkan untuk uji (bila ada) dan
   pulihkan status siswa yang sempat diubah di bagian D.9.
3. Petugas **Belum Kembali**: kembalikan atau nyatakan sisa pinjaman uji
   (daftar kosong). Tagihan Belum dibayar boleh dibiarkan sebagai data uji
   atau diselesaikan lewat **Denda**.
4. Pulihkan pilihan Petugas Perpustakaan di pengaturan bila diubah di F.4.
5. Catat angka rekap akhir bila perlu; pinjaman dan tagihan tidak pernah
   dihapus (tidak ada fitur hapus), jadi data uji tersisa di dev.

## Bagian yang tidak bisa diuji manual penuh, dan penggantinya

- **Rumus hari terlambat di batas** (hari ke-0, hari ke-1, tujuh hari, batas
  atas 50 hari, `denda_mulai_berlaku` di tengah rentang atau sesudah tanggal
  kembali): hanya sebagian terlihat lewat layar dalam dua hari. Dijaga
  `tests/Feature/Domains/Perpustakaan/Services/DendaServiceTest.php` (24
  test) dan `DendaPenyelesaianServiceTest` (perkiraan berjalan).
- **Pinjaman yang terlambat lama:** tidak bisa dibuat di dev tanpa mengubah
  tanggal sistem atau menyunting database; tidak ada data rekaan seeder
  (seeder hanya buku dan e-book).
- **Tampilan PDF satu halaman untuk data banyak:** diuji otomatis dengan
  lima judul terbanyak (`CetakRekapPerpustakaanTest`); periksa hasil nyata
  secara visual di langkah E.10.
- **Hak akses per peran:** `DendaPageTest`, `RekapBulananPageTest`,
  `RekapPerpustakaanPageTest`, dan `RekapPerpustakaanPdfTest`; uji manual F
  memastikan sambungan sesi dan peramban yang sungguhan.
