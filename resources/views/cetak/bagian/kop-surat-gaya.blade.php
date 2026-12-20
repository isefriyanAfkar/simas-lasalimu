{{--
    Gaya CSS kop surat (dompdf) bersama untuk surat resmi: tabel .kop
    dengan logo kiri dan kanan serta teks di tengah. Dipasang di dalam
    blok <style> templat induk lewat @include, berpasangan dengan partial
    kop-surat (markup). Tidak menerima variabel.

    Dipakai surat tindak lanjut (E-POIN), surat keluar umum, dan rekap
    bulanan Perpustakaan (cetakan sistem, bukan dokumen resmi). Cetakan roster
    punya kop sendiri dan tidak memakai partial ini.
--}}
    .kop { width: 100%; border-collapse: collapse; border-bottom: 2pt solid #000; margin-bottom: 5mm; }
    .kop td { text-align: center; vertical-align: middle; padding: 0 0 2mm; }
    .kop td.logo { width: 24mm; }
    .kop img { max-width: 22mm; max-height: 20mm; }
    .kop .baris { font-size: 10pt; text-transform: uppercase; }
    .kop .nama { font-size: 14pt; font-weight: bold; text-transform: uppercase; }
    .kop .keterangan-kop { font-size: 8.5pt; }
