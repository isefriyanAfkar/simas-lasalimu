# Rencana modul Permohonan, putaran 1: izin dan sakit siswa oleh wali kelas

Dasar: main `d674e84`. Diperbarui sesudah keputusan Riyan (1–11 di bawah).
Singkatan path: `A` = app/Domains/Attendance, `Ac` = app/Domains/Academic, `K` = app/Domains/Kesiswaan.

## 1. Inti rancangan

- Modul masuk domain **Attendance**. Wali kelas menyimpan satu **permohonan** (rentang, jenis, alasan, bukti); sistem memecahnya menjadi satu baris **per tanggal**.
- Izin **berlaku sejak dicatat**. Operator memeriksanya sesudahnya (bagian 7); pemeriksaan tidak menahan apa pun.
- Satu method `PermohonanPresensiService::terapkanHari` menerapkan satu tanggal, dipakai saat menyimpan dan oleh jadwal. Tiap tanggal punya transaksi sendiri; yang gagal disimpan berstatus **Gagal** dan dicoba lagi.
- Presensi hanya ditulis lewat `PresensiGerbangService` dan kehadiran kelas lewat `PenutupanJurnalService`.
- Alasan wali kelas dan alasan penolakan **tidak pernah** dikirim ke presensi, jurnal, atau log, karena `catatManual` (A/Services/PresensiGerbangService.php:365-371) dan `koreksi` (:488-494) menyalin keterangan dan alasan ke log. Yang dikirim hanya "Permohonan #12".

## 2. Keputusan yang berlaku

1. Dibatalkan sesudah siswa tap dan ditolak: dipakai jam tap **pertama** yang ditolak karena Izin/Sakit itu. Hadir/Terlambat menurut aturan kios: tap sebelum jam mulai pulang = masuk; sesudahnya = tap pulang (Hadir tanpa jam masuk, "Tidak scan masuk."). Berlaku juga bila gerbang sudah ditutup. Status hasil bisa dibaca **sebelum** membatalkan.
2. Saat dibatalkan, Izin/Sakit di jurnal guru boleh dibetulkan (bagian 5). Tidak pernah menghasilkan Bolos.
3. Yang boleh membatalkan: wali kelas aktif rombel siswa **saat ini** dan operator. Diperiksa di Service.
4. Operator tidak terikat batas 7 hari saat membatalkan atau menolak, selama semester tanggal itu belum berakhir. Wali kelas terikat 7 hari, dihitung per tanggal.
5. CLAUDE.md boleh diubah; teks diusulkan di laporan C6, di-commit sesudah disetujui.
6. Koreksi otomatis hanya untuk Alpa dari **penutupan** (`sumber` otomatis). Alpa tulisan operator dilewati dan disebutkan.
7. Paling banyak satu permohonan aktif per siswa per tanggal; tanggal bertabrakan ditolak dan disebutkan. Dijaga indeks unik untuk kiriman bersamaan.
8. Satu tabel untuk siswa dan guru (`siswa_id` atau `ptk_id`). Tanpa persetujuan kepala sekolah, status yang menahan berlakunya, atau hal khusus guru.
9. Kasus wajib (guru menandai tidak hadir, Izin dicatat siang): **sudah diperiksa** dengan test terhadap kode sekarang. Hasilnya kelas Izin dan tanpa poin, jadi tidak perlu perbaikan tambahan. Guru tidak bisa memilih Alpa; pilihannya "Tidak hadir".
10. Penerapan otomatis yang gagal disimpan sebagai status Gagal per tanggal. Log hanya memuat nomor permohonan dan jenis galat.
11. Pemeriksaan operator per permohonan (bagian 7).

## 3. Menerapkan satu tanggal

| Keadaan saat diterapkan | Tindakan | Hasil hari |
|---|---|---|
| Belum ada catatan | `catatManual` Izin/Sakit | Diterapkan (awal: kosong) |
| Alpa dari penutupan | `koreksi` Alpa → Izin/Sakit | Diterapkan (awal: alpa) |
| Alpa tulisan operator | Tidak diubah | Dilewati |
| Hadir, Terlambat | Tidak diubah | Dilewati: sudah Hadir / Terlambat n menit |
| Izin, Sakit, Dispensasi, Bolos | Tidak diubah | Dilewati: sudah dicatat petugas |
| Diskors (`SkorsingPresensi::diskorsPada`) | Tidak diubah | Dilewati: diskors |
| Bukan hari sekolah (`JadwalPresensi::untuk`) | Tidak ada tulisan | Dilewati |
| Semester sudah berakhir | Ditolak saat menyimpan | Dilewati bila tertunda |
| Tanggal pernah ditolak operator | Ditolak saat menyimpan | Dilewati bila tertunda |
| `catatManual` menolak (siswa tidak aktif, dll.) | Tidak ada tulisan | Dilewati beserta pesannya |
| Galat tak terduga | Transaksi tanggal itu dibatalkan | Gagal, dicoba lagi |

- Skorsing wajib diperiksa di sini, karena `catatManual` hanya memeriksanya untuk status Hadir (:361).
- Tanggal mendatang selalu disimpan Menunggu, juga yang kini libur.
- Mencatat: wali kelas aktif rombel siswa saat ini; paling lama 30 hari; mulai paling awal hari ini − 7; tanggal lampau hanya di semester yang belum berakhir.

## 4. Membatalkan dan memendekkan

Memendekkan = membatalkan mulai tanggal siswa masuk. Satu jalur untuk batal, pendekkan, dan penolakan operator.

| Keadaan hari | Tindakan |
|---|---|
| Menunggu, Gagal | Ditandai Dibatalkan; presensi tidak disentuh |
| Dilewati | Tidak ada yang dikembalikan |
| Diterapkan, catatan sudah diubah petugas | Tidak disentuh |
| Diterapkan, ada tap yang ditolak | Hadir/Terlambat dari jam tap pertama (keputusan 1) |
| Hari kini libur atau siswa diskors, tanpa tap | Catatan ditarik, tanpa Alpa |
| Hari kini libur atau siswa diskors, ada tap | Tidak disentuh, disebutkan |
| Gerbang belum ditutup, tanpa tap | Catatan ditarik, siswa bisa tap lagi |
| Gerbang sudah ditutup, tanpa tap | Dikembalikan ke Alpa otomatis |
| Wali kelas, lebih dari 7 hari | Tetap berlaku, disebutkan |
| Semester sudah berakhir | Tetap berlaku, disebutkan |

- "Catatan masih milik permohonan" = status sama dengan jenisnya dan keterangannya "Permohonan #id".
- Alpa dikembalikan dengan `sumber` otomatis, supaya bisa dicatat ulang (keputusan 6). `koreksi` biasa akan menandainya "koreksi".
- Catatan yang ditunjuk scan tidak bisa dihapus (`restrictOnDelete`, database/migrations/2026_11_29_081332_create_scan_presensi_table.php:30).
- Satu pembatalan = satu transaksi untuk semua tanggalnya.

## 5. Kehadiran kelas sesudah dibatalkan

Jurnal yang disimpan saat siswa berstatus Izin menulis Izin dengan asal Guru (A/Services/JurnalMengajarService.php:763), dan `sesuaikanDenganGerbang` hanya menyentuh baris penutupan. Dua tahap di `PenutupanJurnalService`:

1. **Sebelum** gerbang diubah, baris yang akan mengikuti gerbang ditandai (semester belum berakhir, bukan hari skorsing):
   - `batal_izin_absen`: guru sendiri menandai "Tidak hadir" (belum ditutup: status tidak hadir dari guru; sudah ditutup: hasil penutupannya yang `penanda`-nya terisi);
   - `pembatalan_izin`: statusnya masih sama dengan jenis izin, dari penutupan atau bawaan yang tidak diubah guru (`penanda` sama).
2. **Sesudah** gerbang berubah, baris bertanda **terus mengikuti gerbang** (juga sesudah koreksi berikutnya) sampai guru mengubah statusnya:

| Status gerbang | Kehadiran kelas |
|---|---|
| Alpa | Alpa |
| Hadir atau Terlambat, guru menandai "Tidak hadir" | Alpa, tanpa poin bolos |
| Hadir, blok berakhir sesudah jam tap (atau tanpa jam masuk) | Hadir |
| Hadir, blok sudah berakhir saat siswa masuk | Alpa |
| Sakit, Izin, Dispensasi | Status itu |
| Belum ada | Dibiarkan; dibetulkan saat siswa tap atau saat penutupan |

- "Saat tap atau penutupan": pendengar `PresensiTercatat` (scan, alpa penutupan gerbang, catat manual, koreksi), dengan penutupan jurnal sebagai cadangan. Tidak pernah menghasilkan Bolos.
- Form guru menampilkan Alpa sebagai "Tidak hadir"; disimpan ulang apa adanya, statusnya tetap Alpa dan tetap bertanda.
- Baris yang diubah guru tidak disentuh. Setiap baris yang dibetulkan masuk log tanpa alasan.

## 6. Hari mendatang

- Perintah `simas:terapkan-permohonan` setiap 15 menit, dan dipanggil `simas:tutup-presensi` **sebelum** penutupan (app/Console/Commands/TutupPresensi.php:22).
- Aman dua kali (baris hari dikunci, statusnya dibaca ulang) dan aman terlewat (bila sudah Alpa, jalur koreksi memperbaikinya).

## 7. Pemeriksaan operator

- Nilai: Belum diperiksa (awal), Dikonfirmasi, Ditolak; disimpan siapa dan kapan.
- Konfirmasi hanya menandai. Menolak: alasan wajib (terlihat wali kelas), semua tanggal aktif dibatalkan lewat jalur bagian 4, tanggal mendatang tidak diterapkan.
- Ada tanggal di semester yang sudah berakhir: penolakan ditolak seluruhnya.
- Dikonfirmasi masih bisa dibatalkan. Yang sudah diperiksa tidak bisa diperiksa lagi (operator kedua mendapat pesan). Permohonan yang sudah dibatalkan tidak bisa diperiksa.
- Tanggal yang pernah ditolak tidak bisa dicatat ulang wali kelas: "hubungi operator".
- Yang boleh: operator dan super admin (izin `Update:PermohonanPresensi`).

## 8. Perluasan layanan lama

| Kode | Bagian | Perubahan |
|---|---|---|
| P1 | `PresensiGerbangService::koreksi` | Parameter opsional `?StatusPresensi $statusDiharapkan`, diperiksa sesudah baris dikunci |
| P2 | `PresensiGerbangService`, method baru | `tarikCatatan` (hapus), `kembalikanDariIzin` (Alpa otomatis atau tap pulang), dan pembaca catatan serta tap untuk keputusan |
| P3 | `PenutupanJurnalService` | Menandai dan membetulkan baris kelas (bagian 5); penutupan tanggal ikut memanggilnya |

## 9. Tabel, hak akses, layar

**`permohonan_presensi`:** `siswa_id` atau `ptk_id` (CHECK tepat satu), `tahun_ajaran_id`, `rombel_id` (restrict), `jenis`, `tanggal_mulai`, `tanggal_selesai`, `alasan`, `bukti_path`, `diajukan_oleh`, `pemeriksaan`, `diperiksa_oleh`, `diperiksa_pada`, `alasan_penolakan`, `dibatalkan_oleh`, `dibatalkan_pada`.

**`permohonan_presensi_hari`:** `permohonan_presensi_id`, `siswa_id`/`ptk_id`, `tanggal`, `status` (menunggu, diterapkan, dilewati, dibatalkan, gagal), `alasan_lewat`, `keadaan_awal` (kosong, alpa), `presensi_harian_id` (nullOnDelete), `diterapkan_pada`, `dibatalkan_pada`, `ditolak`, kolom virtual `penanda_aktif` (menunggu, diterapkan, gagal). Indeks unik (`siswa_id`, `tanggal`, `penanda_aktif`).

| Siapa | Daftar dan alasan | Bukti | Catat | Batalkan | Periksa |
|---|---|---|---|---|---|
| Wali kelas aktif siswa itu | Rombelnya | Ya | Ya | Ya, 7 hari | Tidak |
| Operator, super admin | Semua | Ya | Tidak (pakai Catat manual) | Ya | Ya |
| Kepala sekolah, Petugas Presensi, guru lain | Tidak | Tidak | Tidak | Tidak | Tidak |

- Bukti: JPG, PNG, PDF, paling besar 5 MB, jenis dari isi berkas, disk privat, rute berizin (pola `SuratMasukService` dan `PindaianSuratMasukController`). HEIC ditolak dengan petunjuk.
- /guru (C8): daftar rombelnya dengan hasil pemeriksaan dan alasan penolakan, tombol catat, Pendekkan, Batalkan dengan dialog status hasil.
- /admin (C9): semua permohonan; belum diperiksa paling atas (terlama dulu) dengan jumlahnya di menu; Konfirmasi, Tolak, Batalkan; tanggal Gagal terlihat.

## 10. Commit

| Commit | Isi |
|---|---|
| C1 | Dua tabel, model, enum, factory |
| C2 | P1 dan P2 di `PresensiGerbangService` |
| C3 | `PermohonanPresensiService`: catat, terapkan, Gagal |
| C4 | Perintah terjadwal dan panggilan sebelum penutupan |
| C5 | Batal, pendekkan, pratinjau status, konfirmasi, tolak, izin operator |
| C6 | P3: kehadiran kelas sesudah batal; usulan teks CLAUDE.md di laporan |
| **berhenti untuk tinjauan** | |
| C7 | Bukti privat, rute, policy |
| C8 | Halaman /guru |
| C9 | Resource /admin |
| C10 | Pesan pemakaian saat menghapus rombel dan tahun ajaran, CLAUDE.md, uji manual |

## 11. Kebutuhan → commit

| Kebutuhan | Commit |
|---|---|
| /guru, wali kelas aktif, siswa rombelnya, Izin/Sakit | C3 (hak), C8 (layar) |
| Langsung berlaku lalu diperiksa; alasan wajib | C3, C5 |
| Bukti opsional, privat, rute berizin | C7 |
| Operator melihat, konfirmasi, tolak, batalkan; belum diperiksa paling atas dan berjumlah | C5 (aturan), C9 (layar) |
| Wali kelas melihat hasil pemeriksaan dan alasan penolakan | C5 (data), C8 (layar) |
| Paling lama 30 hari; bukan hari sekolah dilewati | C3 |
| Mundur 7 hari, semester belum berakhir | C3, C5 |
| Hadir, Terlambat, skorsing tidak ditimpa dan disebutkan | C3 |
| Tanggal mendatang pada harinya | C3, C4 |
| Batal seluruhnya dan pendekkan | C5 |
| Gagal terlihat (keputusan 10) | C3 (data), C8 dan C9 (layar) |
| Kehadiran kelas sesudah batal | C6 |
| Data induk terpakai tidak terhapus dengan pesan jelas | C1 (restrict), C10 (pesan) |

## 12. Poin, pindah rombel, dan hal lain

- Alpa → Izin/Sakit membatalkan poin alpa; dikembalikan ke Alpa membuatnya lagi dengan bobot saat itu; tap terlambat membuat poin terlambat. Tahap Menunggu gugur atau hidup lagi; tahap Selesai tidak berubah (K/Services/TahapanPoin.php:63-101).
- `penempatan_rombel` tanpa riwayat tanggal: rombel disalin ke permohonan; sesudah pindah, hak mengikuti wali rombel baru.
- Wali kelas berganti: hak mengikuti wali aktif; nama pencatat lama tetap.

## 13. Kesiapan putaran 2 (pengajuan guru)

- Satu tabel dipakai: `ptk_id` sudah ada. Jenis Dinas Luar cukup menambah nilai enum.
- Status persetujuan guru ditambah nanti sebagai kolom baru; data siswa putaran 1 tidak berubah.
- Disetujui sesudah gerbang ditutup: Alpa dikoreksi lewat jalur yang sama. Sesudah jurnal ditutup: `koreksi` memanggil `sinkronPtk`, jadi alasan jam tidak terisi ikut terisi selama semester belum berakhir.
- Verifikator dilarang memverifikasi permohonannya sendiri; surat tugas wajib untuk Dinas Luar.

## 14. Tidak diperiksa

- Lama `terapkanHari` untuk banyak hari di Hostinger.
- Kamera dan unggah bukti di HP sungguhan (uji manual).
- Nomor baris merujuk ke `d674e84`.
