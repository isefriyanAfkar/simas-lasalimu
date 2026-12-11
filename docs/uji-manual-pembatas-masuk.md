# Uji manual pembatas masuk

Aturan pembatas ada di `App\Domains\Foundation\Services\PembatasPercobaanMasuk`
dan diuji PHPUnit (`tests/Feature/Auth/PembatasMasukTest.php`). Yang **tidak**
tercakup PHPUnit adalah logika browser hitung mundur di
`resources/views/filament/pages/auth/login/skrip.blade.php`
(`window.hitungMundurMasuk`), dipasang lewat
`resources/views/filament/pages/auth/login/hitung-mundur.blade.php`.
Jalankan daftar ini setiap kali kedua file itu, `App\Filament\Pages\Auth\Login`,
atau Filament/Livewire diperbarui (markup login Filament bisa berubah).

## Ringkasan aturan

- 5 percobaan gagal per menit untuk satu nama pengguna dari satu IP; masuk
  berhasil mengosongkannya.
- Rem per IP: 60 per menit, hanya menghitung percobaan gagal dan penolakan
  karena terkunci. Masuk berhasil tidak dihitung.
- IPv6 dihitung per blok /64; IPv4-mapped (`::ffff:a.b.c.d`) sama dengan
  IPv4-nya.
- Pesan penolakan untuk kedua batas sama: "Terlalu banyak percobaan masuk.
  Coba lagi dalam N detik."

## Persiapan

1. Buka situs lokal di Chrome atau Edge, halaman `/admin/login`.
2. Siapkan satu akun guru atau operator yang sah (akun A) dan satu nama
   pengguna yang tidak ada, mis. `uji.salah` (tidak perlu dibuat).
3. Penguncian berlaku 60 detik sejak percobaan gagal pertama. Kalau perlu
   mengulang dari awal, tunggu 1 menit.

## Daftar uji

| No | Langkah | Hasil yang diharapkan |
|---:|---|---|
| 1 | Isi nama pengguna `uji.salah` dan kata sandi apa saja, tekan **Masuk** 5 kali. | Lima kali pesan "Kredensial yang diberikan tidak dapat ditemukan." Tombol **Masuk** tetap aktif. |
| 2 | Tekan **Masuk** sekali lagi (ke-6). | Pesan "Terlalu banyak percobaan masuk. Coba lagi dalam N detik." dengan N sekitar 50–60. Tombol **Masuk** mati (pudar, tidak bisa diklik). |
| 3 | Perhatikan pesan selama 5 detik. | Angka N turun satu setiap detik, tanpa memuat ulang halaman. Tombol tetap mati. |
| 4 | Di kolom kata sandi tekan **Enter**. | Tidak ada yang dikirim (tidak ada indikator memuat, pesan tetap menghitung mundur). |
| 5 | Ubah nama pengguna menjadi nama akun A (cukup ketik satu huruf berbeda dulu). | Begitu isi kolom berbeda dari `uji.salah`, tombol **Masuk** langsung aktif dan pesan hitung mundur hilang. |
| 6 | Kembalikan nama pengguna menjadi `UJI.SALAH ` (huruf besar, spasi di belakang). | Tombol mati lagi dan pesan tampil lagi dengan sisa detik saat itu (bukan mulai dari awal). |
| 7 | Ganti nama ke akun A dengan kata sandi benar, tekan **Masuk**. | Masuk berhasil. Guru lain di perangkat/IP yang sama tidak ikut terkunci. Keluar lagi ke halaman login. |
| 8 | Ulangi langkah 1–2, lalu biarkan halaman sampai angka habis. | Saat N mencapai 0, pesan hilang dan tombol **Masuk** aktif lagi. Percobaan berikutnya diproses biasa. |
| 9 | Ulangi langkah 1–2 di `/guru/login`. | Sama dengan langkah 2–3 (satu kelas login untuk kedua panel). |
| 10 | **Sambungan putus.** Saat hitung mundur berjalan, putuskan jaringan (F12 → **Network** → **Offline**), tunggu sampai angka habis, lalu tekan **Masuk**. | Hitung mundur tetap berjalan dan selesai tanpa jaringan (dihitung di browser). Sesudah habis, menekan **Masuk** tidak memulai hitung mundur baru (tidak ada jawaban server); catat apa yang tampil. Nyalakan lagi jaringan (**No throttling**) dan ulangi: diproses normal. |
| 11 | **Tab tidak terlihat.** Saat hitung mundur berjalan, pindah ke tab lain selama 20 detik, lalu kembali. | Angka langsung sesuai sisa waktu sebenarnya (sekitar 20 lebih kecil), tidak tertinggal. |
| 12 | **Server menolak lagi dengan angka berbeda.** Saat hitung mundur berjalan, ubah nama ke `uji.salah2`, tekan **Masuk** 6 kali. | Setiap jawaban server memulai hitung mundur baru dari angka server untuk nama itu; tidak ada dua hitungan yang saling menimpa (angka tidak melompat bolak-balik). |

## Rem per IP (opsional, butuh 61 percobaan)

| No | Langkah | Hasil yang diharapkan |
|---:|---|---|
| R1 | Dalam satu menit, kirim 60 percobaan gagal dengan nama pengguna yang berbeda-beda (mis. `x1`, `x2`, …), lalu satu percobaan dengan nama lain. | Percobaan ke-61 ditolak dengan pesan yang sama, hitung mundurnya berjalan, dan tombol mati untuk nama itu. Mengganti nama mengaktifkan tombol, tetapi server tetap menolak nama baru sampai rem IP habis (hitung mundur baru dimulai dari jawaban server). |
| R2 | Pada pelatihan (banyak guru, satu WiFi), 40–50 guru masuk dengan kata sandi benar dalam menit yang sama. | Tidak ada yang ditolak: masuk berhasil tidak dihitung ke rem IP. |

## Uji otomatis di Edge headless

`scripts/uji-hitung-mundur-masuk.ps1` merakit halaman uji statis dari isi
`skrip.blade.php` apa adanya, Alpine dari
`vendor/livewire/livewire/dist/livewire.js`, dan tiruan markup login
Filament, lalu menjalankannya di Edge headless (`--dump-dom`). Yang
dibuktikan: angka turun, tombol mati selama hitung mundur, tombol aktif dan
pesan hilang saat nama diubah (dan mati lagi saat dikembalikan dengan huruf
besar dan spasi), pesan hilang saat habis, jawaban server tanpa penolakan
mengaktifkan tombol dan membiarkan galat lain, serta komponen lama berhenti
setelah diganti. Jalankan:

```
powershell -ExecutionPolicy Bypass -File scripts\uji-hitung-mundur-masuk.ps1
```

Keluaran berisi satu baris LULUS/GAGAL per pemeriksaan; kode keluar 0 kalau
semuanya lulus. Uji ini memakai tiruan markup, jadi setelah Filament
diperbarui tetap jalankan langkah 1–9 di atas pada halaman sungguhan.

Pada 2026-12-11 alur yang sama juga diperiksa sekali di Edge headless
terhadap server lokal (`/admin/login` dan `/guru/login`, lewat DevTools
Protocol, dengan nama pengguna yang tidak ada): penolakan ke-6 memulai hitung
mundur dari angka server, angka turun, tombol mati, mengganti nama
mengaktifkan tombol, mengembalikannya dengan huruf besar mematikannya lagi,
dan pesan hilang saat habis.
