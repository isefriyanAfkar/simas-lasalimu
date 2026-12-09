# Uji manual isi jurnal (panel guru)

Logika browser halaman Isi jurnal ada di satu tempat,
`resources/views/filament/guru/pages/isi-jurnal/skrip.blade.php`
(`window.jurnalKehadiran`): ringkasan "N hadir · M tidak" dihitung di
browser dari pilihan kehadiran di layar. Pilihan kehadiran memakai
`wire:model` tanpa `.live`, jadi baru dikirim bersama request berikutnya.
PHPUnit sudah memeriksa sisi server (peserta, status awal, simpan, versi
jurnal, batas waktu, foto). Yang tidak bisa diperiksa PHPUnit adalah
perilaku di browser. Jalankan daftar ini setiap kali skrip atau tampilan
Isi jurnal diubah.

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
| 6 | Pilih foto, tunggu "Foto baru terlampir." | Pilihan kehadiran dan ringkasan tidak berubah sesudah unggahan selesai |
| 7 | Isi materi, tekan **Simpan jurnal**, lalu buka lagi jurnalnya dari Hari ini | Status kehadiran yang disimpan sama dengan yang dipilih; ringkasan sesuai |

## Keadaan gagal

| No | Langkah | Hasil yang diharapkan |
|----|---------|-----------------------|
| 8 | Ubah satu siswa menjadi Tidak hadir, matikan jaringan (DevTools → Offline), tekan **Simpan jurnal** | Ringkasan tetap menunjukkan pilihan di layar; jurnal tidak tersimpan; setelah jaringan hidup lagi dan Simpan ditekan ulang, pilihan itu ikut tersimpan |
| 9 | Buka blok yang sama di dua perangkat dengan dua guru team teaching. Simpan di perangkat pertama, lalu simpan di perangkat kedua | Perangkat kedua menampilkan "Jurnal ini baru saja disimpan oleh &lt;nama guru pertama&gt;. Muat ulang untuk melihat isinya." Isian guru pertama tidak tertimpa |
| 10 | Buka blok yang mulai lebih dari 15 menit lagi, pilih Terlaksana, isi materi dan foto, lalu simpan | Notifikasi "Jurnal terlaksana bisa disimpan mulai pukul HH.MM, …". Pilih Tidak terlaksana dengan alasan: tersimpan |
| 11 | Biarkan halaman dengan foto tersimpan terbuka lebih dari 30 menit, lalu ganti status bolak-balik | Foto tersimpan tetap tampil (tautannya tidak dibuat ulang) |

## Uji otomatis di Edge headless

Selain daftar di atas, `window.jurnalKehadiran` diuji di Edge headless
dengan halaman uji yang memuat hasil render partial skrip dan Alpine dari
`vendor/livewire/livewire/dist/livewire.js`: ringkasan awal dari pilihan
yang dirender server, perubahan pilihan, select tanpa `data-kehadiran`
tidak dihitung, dan bagian yang dirender ulang dihitung dari awal.
