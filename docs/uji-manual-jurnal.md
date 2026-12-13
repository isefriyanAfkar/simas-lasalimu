# Uji manual isi jurnal (panel guru)

Logika browser halaman Isi jurnal ada di satu tempat,
`resources/views/filament/guru/pages/isi-jurnal/skrip.blade.php`:

- `window.jurnalKehadiran`: ringkasan "N hadir · M tidak" dihitung di
  browser dari pilihan kehadiran di layar. Pilihan kehadiran memakai
  `wire:model` tanpa `.live`, jadi baru dikirim bersama request berikutnya.
- `window.jurnalGuru`: draf lokal di localStorage, pesan "Jurnal belum
  terkirim" dengan tombol Kirim ulang, pindai kartu siswa dengan kamera
  HP (memakai `window.kameraQr`, kamera QR yang dipakai bersama kios), dan
  pembatalan unggahan foto yang macet karena sambungan putus.

PHPUnit sudah memeriksa sisi server (peserta, status awal, simpan, versi
jurnal, batas waktu, foto, kunci draf, kartu yang dipindai). Yang tidak bisa
diperiksa PHPUnit adalah perilaku di browser. Jalankan daftar ini setiap
kali skrip atau tampilan Isi jurnal, atau kamera kios, diubah.

## Persiapan

1. Siapkan satu guru dengan blok mengajar hari ini di roster terbit, di
   rombel yang beranggotakan minimal tiga siswa. Satu siswa belum
   tercatat masuk gerbang (supaya ada penanda).
2. Masuk sebagai guru itu di HP (atau mode HP di browser, lebar sekitar
   390 px), buka `/guru`, lalu tekan **Isi presensi & jurnal** pada blok
   yang jamnya sudah dimulai atau mulai dalam 15 menit.
3. Buka alat pengembang, tab **Network**, saring `livewire`.

## Ringkasan kehadiran

| No | Langkah | Hasil yang diharapkan |
|----|---------|-----------------------|
| 1 | Halaman baru dibuka | Judul bagian "Kehadiran · N hadir · 0 tidak", N = jumlah siswa (siswa bertanda tetap dihitung hadir kecuali status awalnya sakit atau izin) |
| 2 | Ubah satu siswa menjadi **Tidak hadir** | Ringkasan langsung berubah menjadi "N−1 hadir · 1 tidak". Tab Network tidak menampilkan request baru |
| 3 | Ubah siswa yang sama menjadi **Sakit**, lalu siswa lain menjadi **Izin** | Ringkasan "N−2 hadir · 2 tidak", tetap tanpa request |
| 4 | Kembalikan keduanya ke **Hadir** | Ringkasan kembali "N hadir · 0 tidak" |
| 5 | Ubah satu siswa menjadi **Dispensasi**, lalu pilih **Tidak terlaksana**, lalu **Terlaksana** lagi | Ada satu request per ganti status. Sesudah kembali ke Terlaksana, siswa itu masih Dispensasi dan ringkasan "N−1 hadir · 1 tidak" |
| 6 | Pilih foto lewat **atau pilih dari galeri**, tunggu "Foto terpilih: &lt;nama berkas&gt;" | Pilihan kehadiran dan ringkasan tidak berubah sesudah unggahan selesai |
| 7 | Isi materi, tekan **Simpan jurnal**, lalu buka lagi jurnalnya dari Hari ini | Status kehadiran yang disimpan sama dengan yang dipilih; ringkasan sesuai |

## Siswa yang diskors

Siapkan satu siswa rombel itu yang diskors BK pada tanggal jurnal (skorsing
aktif, belum dibatalkan). Siswa itu tidak punya pilihan kehadiran: ia
tampil sebagai teks "Skorsing" (bertanda `data-skorsing`), dan skrip
`jurnalKehadiran` tidak menghitungnya hadir maupun tidak.

| No | Langkah | Hasil yang diharapkan |
|----|---------|-----------------------|
| 45a | Buka halaman Isi jurnal blok itu | Siswa yang diskors tampil dengan teks "Skorsing" dan keterangan "Sedang diskors", tanpa kotak pilihan. Judul bagian "Kehadiran · N hadir · 0 tidak · 1 skorsing", N = peserta lain (siswa yang diskors tidak ikut dihitung di N maupun di "tidak") |
| 45b | Ubah satu siswa lain menjadi **Tidak hadir**, lalu kembalikan ke **Hadir** | Ringkasan berubah "N−1 hadir · 1 tidak · 1 skorsing", lalu kembali "N hadir · 0 tidak · 1 skorsing"; bagian "skorsing" tidak berubah dan tidak ada request baru |
| 45c | Arahkan kamera ke QR kartu siswa yang diskors (langkah 24 dulu) | Notifikasi "&lt;nama&gt; sedang diskors, tidak ditandai hadir."; tetap "Skorsing", ringkasan tidak berubah |
| 45d | Isi materi dan foto, tekan **Simpan jurnal**, lalu buka lagi jurnalnya dari Hari ini | Jurnal tersimpan; siswa itu tetap tampil "Skorsing" tanpa kotak pilihan, dan ringkasan tetap tidak menghitungnya sebagai hadir atau tidak |
| 45e | Di Rekap kehadiran kelas rombel itu, lihat kolom **Skorsing** | Siswa itu punya hitungan 1 di kolom Skorsing, bukan Alpa atau Bolos |

### Memendekkan atau memperpanjang skorsing

Tidak ada aksi ubah: koreksi rentang = **batal lalu catat ulang**. Siapkan
siswa yang jurnalnya (hari sekolah yang sudah ditutup, misalnya Senin lalu)
tercatat Alpa atau Bolos dan gerbangnya alpa otomatis, lalu BK menjatuhkan
skorsing yang mencakup hari itu.

| No | Langkah | Hasil yang diharapkan |
|----|---------|-----------------------|
| 46a | Sebagai BK, catat skorsing mundur yang mencakup hari yang sudah ditutup | Di jurnal guru hari itu siswa tampil "Skorsing"; di Rekap kehadiran kelas ia terhitung Skorsing, bukan Alpa atau Bolos; di rekap gerbang alpa otomatis hari itu hilang |
| 46b | Batalkan skorsing itu (alasan wajib) | Rekap gerbang: alpa otomatis hari itu muncul lagi. Jurnal guru: siswa yang hari itu Hadir di gerbang tampil Hadir (bukan Bolos); siswa tanpa catatan gerbang menjadi Alpa; yang sakit di gerbang menjadi Sakit |
| 46c | Catat ulang skorsing yang lebih **pendek** (misalnya 1–5 menjadi 1–3) | Hari 1–3 kembali Skorsing di gerbang (tanpa alpa) dan di kelas; hari 4–5 tetap seperti sesudah 46b (alpa di gerbang, Alpa atau Bolos atau Hadir di kelas menurut aturan) |
| 46d | Batalkan lagi, lalu catat ulang yang lebih **panjang** (1–5 menjadi 1–7) | Hari 1–7 yang berpresensi menjadi Skorsing; alpa otomatis di gerbang hari itu hilang; hari yang belum ditutup tidak berubah sampai penutupan berjalan |
| 46e | Catat skorsing berdampingan (1–3 lalu 4–6) dan batalkan yang pertama | Hari 4–6 tetap Skorsing di gerbang dan kelas; hanya hari 1–3 yang kembali |

## Keadaan gagal

| No | Langkah | Hasil yang diharapkan |
|----|---------|-----------------------|
| 8 | Ubah satu siswa menjadi Tidak hadir, matikan jaringan (DevTools → Offline), tekan **Simpan jurnal** | Ringkasan tetap menunjukkan pilihan di layar; jurnal tidak tersimpan; setelah jaringan hidup lagi dan Simpan ditekan ulang, pilihan itu ikut tersimpan |
| 9 | Buka blok yang sama di dua perangkat dengan dua guru team teaching. Simpan di perangkat pertama, lalu simpan di perangkat kedua | Perangkat kedua menampilkan "Jurnal ini baru saja disimpan oleh &lt;nama guru pertama&gt;. Muat ulang untuk melihat isinya." Isian guru pertama tidak tertimpa |
| 10 | Buka blok yang mulai lebih dari 15 menit lagi, pilih Terlaksana, isi materi dan foto, lalu simpan | Notifikasi "Jurnal terlaksana bisa disimpan mulai pukul HH.MM, …". Pilih Tidak terlaksana dengan alasan: tersimpan |
| 11 | Biarkan halaman dengan foto tersimpan terbuka lebih dari 30 menit, lalu ganti status bolak-balik | Foto tersimpan tetap tampil (tautannya tidak dibuat ulang) |

## Draf lokal

Siapkan seperti di atas. Buka alat pengembang, tab **Application** →
**Local storage**; kunci draf berbentuk
`jurnal-draf:<id pengguna>:<tanggal>:<kunci blok>`.

| No | Langkah | Hasil yang diharapkan |
|----|---------|-----------------------|
| 12 | Ubah satu siswa menjadi **Izin**, ketik materi, tunggu sebentar | Kunci draf muncul di Local storage, berisi status, materi, dan kehadiran (tanpa foto) |
| 13 | Kembalikan siswa itu ke **Hadir** dan kosongkan materi | Kunci draf hilang (isian sama dengan isi dari server) |
| 14 | Ulangi langkah 12, lalu muat ulang halaman | Pemberitahuan kuning "Isian yang belum terkirim dipulihkan dari perangkat ini (pukul HH.MM). Foto tidak ikut tersimpan; pilih foto lagi." Siswa itu tetap Izin, materi terisi, ringkasan sesuai. Tab Network: satu request `$refresh` |
| 15 | Tekan **Buang draf** | Halaman dimuat ulang dengan isi dari server, tanpa pemberitahuan; kunci draf hilang |
| 16 | Ulangi langkah 12, lalu simpan jurnal sampai berhasil | Kembali ke Hari ini; kunci draf hilang |
| 17 | Buat draf di blok yang jurnalnya sudah tersimpan, lalu dari perangkat lain (guru team teaching) simpan ulang jurnal itu; muat ulang halaman di perangkat pertama | Draf tidak dipasang (versinya berbeda) dan kuncinya hilang; isian menunjukkan jurnal yang tersimpan |
| 18 | Keluar akun, masuk sebagai guru team teaching di perangkat yang sama, buka blok yang sama | Draf guru pertama tidak dipasang (kuncinya memuat id pengguna) |

## Kirim ulang saat sambungan putus

| No | Langkah | Hasil yang diharapkan |
|----|---------|-----------------------|
| 19 | Isi kehadiran, materi, dan foto (tunggu "Foto terpilih: &lt;nama berkas&gt;"). Matikan jaringan (DevTools → Offline, atau matikan WiFi dan data di HP), tekan **Simpan jurnal** | Pesan kuning "Jurnal belum terkirim karena perangkat tidak tersambung ke internet. Isian tetap tersimpan di perangkat ini. Tekan Kirim ulang setelah sambungan kembali." dengan tombol **Kirim ulang**. Isian di layar tidak berubah; kunci draf ada |
| 20 | Hidupkan jaringan lagi | Pesan berganti "Sambungan internet kembali. Tekan Kirim ulang untuk mengirim jurnal." Tidak ada kiriman otomatis (tab Network kosong) |
| 21 | Tekan **Kirim ulang** | Jurnal tersimpan dengan foto yang tadi terlampir; kembali ke Hari ini; kunci draf hilang |
| 22 | Ulangi langkah 19, tetapi sesudah jaringan hidup muat ulang halaman, lalu tekan Simpan | Draf dipulihkan (langkah 14). Simpan ditolak dengan "Lampirkan foto bukti mengajar." sampai foto dipilih lagi |
| 23 | Server mati atau galat 500 saat Simpan | Pesan "Jurnal belum terkirim. Isian tetap tersimpan di perangkat ini. Periksa sambungan internet, lalu tekan Kirim ulang." |

## Pindai kartu dengan kamera

Siapkan kartu QR untuk satu peserta blok dan satu siswa rombel lain. Buka
halaman lewat https (atau `localhost`), karena kamera hanya bisa dipakai di
halaman aman.

| No | Langkah | Hasil yang diharapkan |
|----|---------|-----------------------|
| 24 | Ubah peserta itu menjadi Tidak hadir, tekan **Nyalakan kamera**, izinkan kamera | Kamera belakang menyala di bagian "Pindai kartu siswa"; tombol menjadi **Matikan kamera** |
| 25 | Arahkan kamera ke QR kartu peserta | Notifikasi "&lt;nama&gt; ditandai hadir.", pilihannya menjadi Hadir, ringkasan bertambah satu hadir. Kartu yang tetap di depan kamera tidak dikirim lagi |
| 26 | Arahkan ke QR kartu siswa rombel lain | Notifikasi merah "Kartu &lt;nama&gt; bukan untuk peserta pertemuan ini."; isian tidak berubah |
| 27 | Arahkan ke QR kartu guru, kartu yang sudah dinonaktifkan, atau QR yang bukan kartu | "Ini kartu guru atau staf, bukan kartu siswa.", "Kartu ini sudah nonaktif.", atau "Kartu tidak dikenali." |
| 28 | Matikan jaringan, arahkan ke QR kartu peserta lain | Pesan "Kartu belum terkirim. Periksa sambungan internet, lalu pindai lagi." di bagian kamera |
| 28a | Sesudah langkah 28, tekan **Matikan kamera** (atau pilih Tidak terlaksana) | Pesan "Kartu belum terkirim…" hilang bersama kamera, dan tidak muncul lagi saat kamera dinyalakan kembali |
| 29 | Pilih **Tidak terlaksana**; atau pindah ke aplikasi lain; atau tekan ← Hari ini | Kamera mati (lampu kamera padam) |
| 30 | Tolak izin kamera di browser, tekan Nyalakan kamera | "Izin kamera ditolak. … lalu tekan Nyalakan kamera lagi. Kehadiran tetap bisa diubah lewat daftar siswa." |
| 31 | Buka kios presensi di perangkat yang sama sesudah memakai kamera di Isi jurnal | Pilihan kamera kios (nyala/mati) tidak berubah oleh Isi jurnal |

## Foto bukti dari kamera

Kolom foto punya dua input yang mengisi foto yang sama: tombol **Ambil
foto** (input dengan `capture="environment"`) dan tautan **atau pilih dari
galeri** (input tanpa `capture`). Tanpa `capture`, Chrome Android membuka
pemilih foto, yang tidak menawarkan kamera; karena itu kamera dibuka lewat
input tersendiri. Uji di HP sungguhan, lewat https. Mode HP di browser
laptop tidak membuka kamera.

### Android (Chrome)

| No | Langkah | Hasil yang diharapkan |
|----|---------|-----------------------|
| 32 | Tekan **Ambil foto** | Kamera belakang langsung terbuka, tanpa daftar pilihan dan tanpa keluar dari browser |
| 33 | Potret, lalu tekan tanda centang/OK di kamera | Kembali ke Isi jurnal; "Mengunggah foto…", lalu pratinjau kecil dan "Foto terpilih: &lt;nama berkas&gt;". Isian kehadiran dan materi tidak berubah |
| 34 | Tekan **atau pilih dari galeri**, pilih foto lain | Pratinjau dan nama berganti ke foto dari galeri; hanya satu foto yang terpilih |
| 35 | Tekan **Ambil foto** lagi, lalu batalkan kamera (tombol kembali) | Foto yang sudah terpilih tetap ada |
| 36 | Isi materi, tekan **Simpan jurnal**, buka lagi jurnalnya | Foto tersimpan tampil tegak (tidak miring), walaupun dipotret dengan HP berdiri atau miring |
| 37 | Cabut izin kamera Chrome untuk situs ini (ikon gembok → Izin → Kamera → Blokir), lalu tekan **Ambil foto** | Kamera tetap terbuka, karena **Ambil foto** membuka aplikasi kamera HP, bukan kamera di halaman. Izin situs hanya berlaku untuk **Nyalakan kamera** (pindai kartu), yang menampilkan pesan izin kamera ditolak (langkah 30). Kalau izin kamera untuk aplikasi Chrome sendiri dicabut (Setelan Android → Aplikasi → Chrome → Izin → Kamera → Jangan izinkan), kamera bisa tidak terbuka; teks "Kamera tidak terbuka? Pakai pilih dari galeri." terlihat dan **atau pilih dari galeri** tetap bisa dipakai |
| 38a | Matikan data dan WiFi, tekan **Ambil foto** dan potret | Kamera tetap terbuka. Sesudah kembali ke halaman, "Mengunggah foto…" hilang dalam sekejap dan "Foto gagal terkirim. Periksa sambungan internet, lalu pilih foto lagi." tampil satu kali; **Simpan jurnal** tetap bisa ditekan. Hidupkan jaringan, lalu tanpa memuat ulang halaman tekan **Ambil foto** (atau pilih foto itu dari galeri): pesan hilang, foto terunggah, dan jurnal bisa disimpan |
| 38b | Sambungkan HP ke WiFi yang tidak punya internet (misalnya hotspot HP lain yang datanya dimatikan), tekan **Ambil foto** dan potret | "Mengunggah foto…" tampil paling lama sekitar 20 detik, lalu hilang dan "Foto gagal terkirim…" tampil satu kali. Sambungkan ke WiFi yang ada internetnya (atau nyalakan data hotspot), lalu tanpa memuat ulang halaman ambil atau pilih foto lagi: terunggah, dan jurnal bisa disimpan |
| 38c | Di sinyal lemah tetapi tersambung, unggah foto besar | "Mengunggah foto…" boleh lama, tetapi tidak dibatalkan selama unggahan masih bergerak; foto akhirnya terpilih |

### iPhone (Safari)

| No | Langkah | Hasil yang diharapkan |
|----|---------|-----------------------|
| 39 | Tekan **Ambil foto** | Kamera belakang langsung terbuka |
| 40 | Potret, tekan **Gunakan Foto** | Kembali ke Isi jurnal; pratinjau kecil dan "Foto terpilih: &lt;nama berkas&gt;" |
| 41 | Tekan **atau pilih dari galeri** | Menu Safari (Perpustakaan Foto, Ambil Foto, Pilih File) atau galeri terbuka; pilih satu foto, pratinjau dan nama berganti |
| 42 | Dengan Pengaturan → Kamera → Format → **Efisiensi Tinggi**, ambil foto lewat **Ambil foto**, lalu simpan jurnal | Catat hasilnya: tersimpan (Safari mengubahnya menjadi JPEG), atau ditolak dengan "Format foto belum didukung. Di iPhone, buka Pengaturan > Kamera > Format, lalu pilih Paling Kompatibel." Tidak boleh galat umum |
| 43 | Ulangi langkah 42 dengan foto HEIC lama dari galeri (atau dikirim lewat AirDrop sebagai berkas lewat **Pilih File**) | Sama seperti langkah 42; catat hasilnya |
| 44 | Ubah ke **Paling Kompatibel**, ambil foto, simpan | Tersimpan, foto tampil tegak |
| 45 | Tolak akses kamera Safari untuk situs ini (Pengaturan → Safari → Kamera → Tolak), tekan **Ambil foto** | Catat hasilnya. Yang diharapkan: kamera tetap terbuka, karena izin situs hanya berlaku untuk **Nyalakan kamera**. Kalau kamera tidak terbuka, teks "Kamera tidak terbuka? Pakai pilih dari galeri." terlihat dan galeri tetap bisa dipakai |

Hasil langkah 42 dan 43 menentukan apakah HEIC perlu diterima server
(PemrosesFoto belum menerimanya).

## Uji otomatis di Edge headless

Selain daftar di atas, `window.jurnalKehadiran` diuji di Edge headless
dengan halaman uji yang memuat hasil render partial skrip dan Alpine dari
`vendor/livewire/livewire/dist/livewire.js`: ringkasan awal dari pilihan
yang dirender server, perubahan pilihan, select tanpa `data-kehadiran`
tidak dihitung, dan bagian yang dirender ulang dihitung dari awal.

`window.jurnalGuru` diuji di Edge headless terhadap server sungguhan
(data fixture `JadwalMengajarContoh` di database test, jam aplikasi
dipalsukan ke Senin 7 Desember 2026), dengan kamera palsu yang memutar
video QR kartu peserta dan jaringan yang diputus lewat DevTools Protocol:
langkah 12, 14–16, 19–21 (Kirim ulang tanpa foto ditolak, lalu dengan foto
tersimpan), 17 (draf versi lama dipasang langsung di localStorage),
pembersihan draf berumur lebih dari 3 hari, 24–26, 28–30, dan 31 (kunci
localStorage `kios-kamera` tetap kosong). Langkah 13, 18, 22, 23, dan 27
hanya diuji manual. Langkah 28a diuji tersendiri di Edge headless dengan
database `simas_lasalimu_browser_test`: pesan hilang sesudah Matikan
kamera dan sesudah memilih Tidak terlaksana, dan tidak muncul lagi saat
kamera dinyalakan kembali. Langkah 32–45 (foto dari kamera) hanya diuji
manual di HP. Jam aplikasi yang dipalsukan harus sesudah jam nyata
perangkat yang menjalankan Edge; kalau tidak, cookie sesi langsung
kedaluwarsa dan login gagal. Karena jam palsu itu, waktu ubah berkas
sementara unggahan Livewire disamakan dengan jam palsu di awal setiap
request; tanpa itu pembersihan otomatis Livewire menganggapnya lebih dari
24 jam dan langsung menghapusnya.

Unggahan foto saat sambungan putus (langkah 38a–38c) diuji di Edge
headless dengan foto dipilih lewat DevTools Protocol: offline sebelum foto
dipilih (38a), offline di tengah unggahan yang diperlambat, request
`/livewire/update` dan `upload-file` ditahan tanpa jawaban dengan
`navigator.onLine` tetap true (38b, pesan muncul sesudah 20 detik), dan
unggahan lambat yang bergerak selama sekitar 27 detik (38c, tidak
dibatalkan). Pada tiga skenario pertama pesan tampil tepat satu kali, lalu
sesudah jaringan kembali foto berikutnya terunggah dan jurnal tersimpan
tanpa memuat ulang halaman. Membuka kamera HP sendiri hanya diuji manual.

Uji Edge headless berikutnya memakai database tersendiri yang namanya
berakhiran `_test` (misalnya `simas_lasalimu_browser_test`), bukan
database milik proses paratest (`simas_lasalimu_test_test_<n>`), supaya
lari paratest tidak menghapus data uji browser dan sebaliknya.

## Batasan yang diketahui

- **Baris jurnal ganda kalau roster berubah di hari yang sama.** Roster
  baru boleh berlaku hari ini selama jam pelajaran pertama belum dimulai,
  sedangkan jurnal "tidak terlaksana" sudah bisa disimpan sejak pagi.
  Kalau guru menyimpan "tidak terlaksana" lalu roster hari itu diterbitkan
  ulang sehingga blok itu bergeser jam ke-nya (misalnya dari jam ke-3
  menjadi jam ke-4), jurnal lama tetap tersimpan di jam ke-3, dan
  penutupan malamnya menambah jurnal "tidak terisi" untuk blok jam ke-4.
  Rekap jam tidak terisi guru itu bertambah satu. Jendelanya sempit
  (sebelum jam pertama, di hari roster diterbitkan) dan belum diperbaiki.
  Kalau terjadi, piket mengisi alasan jam tidak terisi itu (misalnya
  "lainnya: roster berubah") supaya terbaca di rekap.
- **Siswa sakit di hari tanpa jadwal gerbang tidak bisa dicatat lewat
  presensi manual.** Presensi manual menolak tanggal yang bukan hari
  sekolah di waktu presensi siswa ("Tanggal itu bukan hari sekolah."),
  walaupun hari itu ada pelajaran (misalnya Sabtu belajar tanpa jam
  gerbang). Akibatnya surat sakit untuk hari itu tidak tercatat di gerbang,
  dan siswa yang ditandai tidak hadir oleh guru menjadi alpa di kehadiran
  kelas. Ketidakcocokan hari seperti ini diperingatkan di Pengaturan
  Presensi dan Kesehatan Server; jalan keluarnya adalah menyamakan hari
  sekolah gerbang siswa dengan hari pelajaran.
