# Pembaca QR kamera kios

Pustaka pembaca QR untuk kamera di Kios Presensi
(`resources/views/filament/kamera-qr/skrip.blade.php`, fungsi
`window.kameraQr`). File di
folder ini adalah salinan apa adanya dari paket npm resmi, di-commit ke git,
dan dilayani langsung oleh server SIMAS. Tidak ada npm, build, atau CDN di
server.

`composer audit` **tidak** memeriksa pustaka ini. Periksa secara manual
setiap kali dependensi diperbarui (lihat "Pemeliharaan" di
`docs/pemasangan-hostinger.md`).

## Isi

| File | Asal | Versi | sha256 |
|---|---|---|---|
| `barcode-detector-3.2.5.ponyfill.iife.js` | paket npm `barcode-detector`, file `dist/iife/ponyfill.js` | 3.2.5 | `0df035ef68b362e79ff2dba2f70834df075eb91e38b0f4f5c962df7a57aeaa6c` |
| `zxing-wasm-3.1.8.reader.wasm` | paket npm `zxing-wasm`, file `dist/reader/zxing_reader.wasm` | 3.1.8 | `8451d7fe72f3d8e9ced56c7b6805e8bab88a0c218bfcd25c47c0a999e8188f3d` |
| `LICENSE` | paket `barcode-detector` dan `zxing-wasm` (teksnya identik), MIT | | `fb506e4ade12d7a9efa67c9d76a9a28c8e15d347ca49a69e48e29b40b34ad2ab` |
| `LICENSE-zxing-cpp` | `https://raw.githubusercontent.com/zxing-cpp/zxing-cpp/f66b8ab4909e2ce33a1dc68add372e8d2ef99007/LICENSE`, Apache-2.0 | commit `f66b8ab` | `c6596eb7be8581c18be736c846fb9173b69eccf6ef94c5135893ec56bd92ba08` |
| `LICENSE-zxing-wasm-cpp` | `https://raw.githubusercontent.com/Sec-ant/zxing-wasm/v3.1.8/src/cpp/LICENSE`, Apache-2.0 | v3.1.8 | `80caa1dd3fca8e626335ca3b936c97b71463241718f77d51589727a8cfd9b41b` |
| `LICENSE-libzueci` | disusun dari `core/src/libzueci` zxing-cpp di commit `f66b8ab` (lihat "Lisensi"), BSD-3-Clause dan pemberitahuan MIT Hoehrmann | commit `f66b8ab` | `8ba01d36c5f5786811eb7f92f19756e620a55b7a149216eab6edfa733a15c766` |

`tests/Feature/Filament/Pages/KiosPresensiPageTest.php` memeriksa bahwa
setiap file di atas ada dengan sha256 yang sama.

## Sumber dan pemeriksaan

- Tarball diunduh dengan `npm pack barcode-detector@3.2.5 zxing-wasm@3.1.8`
  dari registry npm (`https://registry.npmjs.org/`).
- Integritas tarball cocok dengan `dist.integrity` di registry:
  - `barcode-detector-3.2.5.tgz`:
    `sha512-TuJdsjU5U+b8+O5G1/ZgR8VeLHd1T/5GpjPDJLoafNZYuf438vVP6jriuvR1S9PWVbR2ZoOKleKEzG5ltdaM5g==`
    (sha256 tarball
    `f83c799ef36198b9f9a9a2bf130a09d385e0b885743b4f9e998ed0ffc21fcb73`)
  - `zxing-wasm-3.1.8.tgz`:
    `sha512-FpxLK7/lfZrlnmqoRUZd+4qpVlYabsuPx6tRxzN7V/E9IwijQ1dOJSlJGHoA2Yc62hkdvzDD8+qjRPGUx+5j+g==`
    (sha256 tarball
    `065e4b2a8130ea520428ca08510ca8ef48acb84d7900a64cfc1cf3909ed3695a`)
- `barcode-detector` 3.2.5 mengunci dependensi `zxing-wasm` tepat 3.1.8. File
  IIFE-nya memuat `ZXING_WASM_VERSION` 3.1.8 dan `ZXING_WASM_SHA256`
  `8451d7fe…8f3d`, sama dengan sha256 file `.wasm` di atas. Pembaca dan
  file `.wasm` harus selalu dari pasangan versi yang sama.
- Bagian C++ di dalam `.wasm` berasal dari zxing-cpp commit
  `f66b8ab4909e2ce33a1dc68add372e8d2ef99007` (dicatat di file IIFE sebagai
  `ZXING_CPP_COMMIT`).

## Lisensi

- `barcode-detector` dan kode JavaScript `zxing-wasm`: MIT (`LICENSE`).
- zxing-cpp, yang dikompilasi ke dalam `.wasm`: Apache-2.0
  (`LICENSE-zxing-cpp`).
- `src/cpp/ZXingWasm.cpp` dari zxing-wasm, yang juga ada di dalam `.wasm`:
  Apache-2.0 (`LICENSE-zxing-wasm-cpp`).
- libzueci (konversi ECI, bagian dari zxing-cpp di `core/src/libzueci`), yang
  ikut dikompilasi ke dalam `.wasm`: BSD-3-Clause, dan di `zueci.c` ada
  pengurai UTF-8 dengan pemberitahuan MIT dari Bjoern Hoehrmann
  (`LICENSE-libzueci`). Di commit itu sumbernya hanya membawa penanda
  `SPDX-License-Identifier: BSD-3-Clause` dan baris hak cipta, tanpa file
  lisensi tersendiri, jadi `LICENSE-libzueci` disusun dari baris hak cipta
  itu, teks BSD-3-Clause dari SPDX, dan pemberitahuan Hoehrmann apa adanya.
  libzueci ikut di build *reader* karena `core/CMakeLists.txt` memasukkannya
  saat `ZXING_READERS` dan `ZXING_ENABLE_UNICODE` (bawaannya ON) menyala.
- Daftar di atas disusun dari `CMakeLists.txt` zxing-cpp di commit itu dan
  dari `src/cpp/CMakeLists.txt` zxing-wasm v3.1.8 (build *reader*:
  `ZXING_READERS` ON, `ZXING_WRITERS` OFF). zint (BSD-3) hanya ikut saat
  *writer* baru menyala, jadi tidak ada di file *reader* ini. Saat
  memperbarui, susun ulang daftar ini dari kedua file itu.

## Cara memakai

Kios memuat file IIFE dengan `<script src>`. File itu mendaftarkan
`window.BarcodeDetectionAPI` (`BarcodeDetector`, `prepareZXingModule`).
Pembaca selalu memakai ZXing-WASM (ponyfill), tidak memakai
`BarcodeDetector` bawaan browser, supaya hasilnya sama di semua perangkat.
Lokasi `.wasm` diarahkan ke folder ini lewat
`prepareZXingModule({ overrides: { locateFile }, fireImmediately: true })`.
Server harus melayani file `.wasm` dengan `Content-Type: application/wasm`
(lihat uji manual kios).

## Memperbarui

1. Periksa advisory dan changelog untuk `barcode-detector`, `zxing-wasm`, dan
   `zxing-cpp` (GitHub Security Advisories dan halaman rilis tiap repo).
2. Di folder kosong di luar proyek: `npm pack barcode-detector@<versi baru>`,
   lalu baca `dependencies.zxing-wasm` di `package/package.json` dari
   tarball itu, dan `npm pack zxing-wasm@<versi itu>`.
3. Cocokkan integritas tiap tarball dengan
   `npm view <paket>@<versi> dist.integrity`.
4. Salin `dist/iife/ponyfill.js` dan `dist/reader/zxing_reader.wasm` ke
   folder ini dengan nama baru yang memuat versinya, dan hapus file versi
   lama.
5. Pastikan sha256 file `.wasm` sama dengan `ZXING_WASM_SHA256` di dalam file
   IIFE yang baru.
6. Ambil ulang teks lisensi zxing-cpp dari commit `ZXING_CPP_COMMIT` yang
   baru, lisensi `src/cpp` zxing-wasm dari tag versi yang baru, dan baris hak
   cipta libzueci (`core/src/libzueci`) dari commit yang sama. Periksa lagi
   di kedua `CMakeLists.txt` pustaka pihak ketiga apa saja yang ikut di build
   *reader* (lihat "Lisensi").
7. Perbarui tabel di README ini, konstanta nama file di `resources/views/filament/kamera-qr/skrip.blade.php`,
   dan sha256 di `KiosPresensiPageTest`.
8. Jalankan uji manual kamera di `docs/uji-manual-kios.md`.
