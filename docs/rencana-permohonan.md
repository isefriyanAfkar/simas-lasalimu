# Rencana modul Permohonan, putaran 1: izin dan sakit siswa oleh wali kelas

Dasar: main `d674e84`. Dokumen ini hanya rencana; belum ada kode, migration, atau test.
Singkatan path: `A` = app/Domains/Attendance, `Ac` = app/Domains/Academic, `K` = app/Domains/Kesiswaan.

## 1. Inti rancangan

- Modul masuk domain **Attendance** (bukan domain baru), karena semua akibatnya adalah presensi.
- Wali kelas menyimpan satu **permohonan** (rentang, jenis, alasan, bukti). Sistem memecahnya menjadi satu baris **per tanggal**. Permohonan siswa langsung berstatus Disetujui.
- Setiap tanggal diterapkan oleh satu method, `PermohonanPresensiService::terapkanHari`, baik saat wali kelas menyimpan maupun lewat jadwal. Tiap tanggal punya transaksi sendiri. Tanggal yang gagal tetap Menunggu dan dicoba lagi oleh jadwal.
- Presensi hanya ditulis lewat `PresensiGerbangService`: `catatManual` (A/Services/PresensiGerbangService.php:272) bila belum ada catatan, `koreksi` (:414) bila Alpa.
- Alasan wali kelas **tidak** dikirim ke presensi, karena `catatManual` (:365-371) dan `koreksi` (:488-494) menyalin keterangan dan alasan ke log. Yang dikirim hanya teks tetap "Permohonan #12".

## 2. Keputusan 1–9 dan cara memenuhinya

| No | Cara |
|---|---|
| 1 | Hak dari `WaliKelasService::rombelDiwalikan` (Ac/Services/WaliKelasService.php:260) dan rombel siswa saat ini (`RombelSiswa`), diperiksa di Service, bukan hanya di layar. Jenis siswa: Izin, Sakit. |
| 2 | Alasan wajib, paling banyak 500 huruf. Bukti opsional di disk privat, lewat rute berizin (bagian 9). |
| 3 | Paling lama 30 hari kalender termasuk kedua ujung, di dalam tahun ajaran aktif. Hari sekolah diputuskan `JadwalPresensi::untuk` (A/Services/JadwalPresensi.php:144). |
| 4 | `tanggal_mulai` paling awal hari ini − 7, dan semester tiap tanggal lampau belum berakhir (`PeriodeAkademik::semesterPada`, Ac/Services/PeriodeAkademik.php:41). Pesan: "Lebih dari 7 hari yang lalu. Hubungi operator." |
| 5 | Tabel 3a. |
| 6 | Bagian 4. |
| 7 | Tabel 3b. |
| 8 | Daftar di /admin dengan saringan rombel, jenis, status, dan tanggal; aksi Batalkan. Log hanya memuat id, siswa, jenis, rentang, dan jumlah hari. |
| 9 | Tiga perluasan di bagian 5. |

## 3. Alur per keadaan awal (jawaban a)

### 3a. Mencatat (`terapkanHari`), sama untuk hari lampau, hari ini, dan hari mendatang pada harinya

| Keadaan saat diterapkan | Tindakan | Hasil hari |
|---|---|---|
| Belum ada catatan | `catatManual` dengan status Izin/Sakit | Diterapkan (awal: kosong) |
| Alpa | `koreksi` Alpa → Izin/Sakit | Diterapkan (awal: alpa) |
| Hadir | Tidak diubah | Dilewati: sudah Hadir |
| Terlambat (Hadir dengan `menit_terlambat` > 0) | Tidak diubah | Dilewati: Terlambat n menit |
| Izin, Sakit, Dispensasi dari operator | Tidak diubah | Dilewati: sudah dicatat petugas |
| Bolos di gerbang | Tidak diubah | Dilewati: Bolos |
| Diskors | Tidak diubah; diperiksa lewat `SkorsingPresensi::diskorsPada` | Dilewati: diskors |
| Hari libur atau bukan hari sekolah | Tidak ada tulisan | Dilewati: bukan hari sekolah |
| Semester berakhir | Ditolak saat menyimpan; pada hari tertunda, dilewati | Ditolak / Dilewati |
| Siswa Keluar/Lulus sebelum harinya | `catatManual` menolak (:553) | Dilewati: siswa tidak aktif |

- Pemeriksaan skorsing wajib ada di `terapkanHari`, karena `catatManual` hanya memeriksa skorsing untuk status Hadir (:361).
- Sesudah menyimpan, wali kelas melihat ringkasan, misalnya: "3 hari tercatat. 1 hari tidak diubah: Selasa 5 Januari sudah Hadir. 2 hari bukan hari sekolah. 4 hari menunggu harinya."
- Hari mendatang selalu disimpan Menunggu, juga yang kini libur, karena kalender bisa berubah.

### 3b. Membatalkan atau memendekkan

Memendekkan = membatalkan tanggal di ujung akhir. Keduanya memakai satu method, `batalkanHari`. Hanya hari dalam batas butir 4 yang diproses; hari yang lebih lama tetap berlaku dan disebutkan ke wali kelas.

| Keadaan hari | Tindakan |
|---|---|
| Menunggu | Hari ditandai Dibatalkan; presensi tidak disentuh. |
| Dilewati | Tidak ada yang perlu dikembalikan. |
| Diterapkan, lalu statusnya diubah operator | Tidak disentuh; koreksi operator menang. |
| Diterapkan, gerbang belum ditutup, tanpa tap | Catatan ditarik (perluasan P2), jadi siswa bisa tap lagi. |
| Diterapkan, gerbang sudah ditutup, tanpa tap | `koreksi` menjadi Alpa; poin alpa kembali. |
| Diterapkan, ada tap masuk yang ditolak kios | `koreksi` menjadi Hadir dengan jam tap pertama (lihat bawah). |
| Diterapkan, hanya ada tap di jam pulang | Tidak diproses otomatis; pesan: minta operator mengoreksi. |
| Hari kini libur atau siswa kini diskors | Catatan ditarik tanpa Alpa bila tanpa tap; bila ada tap, dibiarkan dan disebutkan. |
| Semester berakhir | Ditolak. |

**Siswa yang masuk lebih cepat.** Kios menolak siswa berstatus Izin/Sakit, tetapi baris scan tetap menunjuk catatan hariannya (:729-730, :815). Kunci asingnya `restrictOnDelete` (database/migrations/2026_11_29_081332_create_scan_presensi_table.php:30), jadi catatan itu **tidak bisa dihapus**. Karena itu:
- belum sempat tap: catatan ditarik, lalu siswa tap seperti biasa;
- sudah tap dan ditolak: jam tap pertama sebelum `mulaiPulang` dipakai sebagai jam masuk. Siswa tidak perlu tap lagi dan tidak dianggap terlambat hanya karena menunggu wali kelas membatalkan. Tap pulang tetap berjalan.

## 4. Hari mendatang (keputusan 6)

1. Perintah baru `simas:terapkan-permohonan`, setiap 15 menit, pertama kali sekitar pukul 00.00. Ia mengambil hari Menunggu dengan tanggal ≤ hari ini dari permohonan Disetujui.
2. `simas:tutup-presensi` memanggil method yang sama **sebelum** `PenutupanPresensiService::jalankan` (app/Console/Commands/TutupPresensi.php:22). Urutannya dijamin di dalam satu perintah, tidak bergantung pada urutan jadwal. Galat di sini dilaporkan dan tidak menghalangi penutupan.

- **Dijalankan dua kali:** baris hari dikunci dan statusnya dibaca ulang; yang bukan Menunggu dilewati.
- **Terlewat (cron mati):** lari berikutnya tetap mengambilnya. Bila gerbang sudah ditutup dan siswa menjadi Alpa, jalur `koreksi` memperbaikinya beserta poinnya.
- **Siswa tap lebih dulu:** status Hadir menang; harinya Dilewati.

## 5. Perluasan layanan yang ada (keputusan 9)

| Kode | Bagian persis | Perubahan | Risiko |
|---|---|---|---|
| P1 | `PresensiGerbangService::koreksi` (:414) | Parameter opsional `?StatusPresensi $statusDiharapkan`. Diperiksa sesudah baris dikunci (:445); berbeda → ditolak. | Rendah. Pemanggil lama tidak berubah. Tanpa ini, koreksi operator yang masuk di sela waktu bisa tertimpa. |
| P2 | `PresensiGerbangService`, method baru `tarikCatatan` | Menghapus catatan Izin/Sakit milik permohonan, hanya bila belum ditutup, statusnya belum berubah, dan tanpa scan. Memancarkan `PresensiDihapus` dan menulis log. | **Sedang.** Ini penghapusan pertama di layanan ini. Baris penutupan harus dikunci dulu, seperti `kunciUntukSkorsing` (A/Services/PenutupanPresensiService.php:223). |
| P3 | `PenutupanJurnalService`, method baru `pulihkanPembatalanIzin`, dipanggil saat batal dan saat menutup jurnal | Membetulkan kehadiran kelas yang terisi otomatis dari penanda gerbang (bawah). | **Tertinggi.** Menyentuh baris berasal "guru", yang selama ini tidak pernah disentuh sistem. |

**Mengapa P3 perlu.** Jurnal yang disimpan saat siswa berstatus Izin menulis Izin dengan asal Guru (A/Services/JurnalMengajarService.php:763). `sesuaikanDenganGerbang` hanya mengubah baris berasal penutupan (A/Services/PenutupanJurnalService.php:271-272). Tanpa P3, Izin yang dibatalkan tetap tertulis Izin di kelas.

**Aturan P3**, hanya untuk siswa dan tanggal yang permohonannya dibatalkan, dan hanya untuk baris yang statusnya masih sama dengan penanda Izin/Sakit:
- Hadir di gerbang dan masuk sebelum blok berakhir → **Hadir**, bukan Bolos. Ini mengikuti pola pembatalan skorsing (:423), supaya siswa tidak mendapat poin bolos dari isian otomatis;
- selain itu → Alpa.
- Jurnal hari yang belum ditutup dibiarkan. Guru masih bisa membetulkannya, dan penutupan menerapkan aturan yang sama.

Asal baris memakai nilai baru `pembatalan_izin`. Kolom `asal_status` hanya 20 huruf (database/migrations/2026_12_10_001517_add_asal_status_to_kehadiran_kelas_table.php:18), jadi nama yang lebih panjang tidak muat.

## 6. Sudah ditutup, didahului operator, dan bersamaan (jawaban b)

- **Gerbang sudah ditutup:** Alpa dikoreksi. `koreksi` memanggil `sesuaikanDenganGerbang` (:497) dan memancarkan `PresensiTercatat` (:502).
- **Jurnal sudah ditutup:** Alpa kelas dari penutupan menjadi Izin/Sakit. Bolos kelas tetap Bolos (A/Services/PenutupanJurnalService.php:293). Pilihan guru tidak disentuh.
- **Jurnal belum ditutup:** penutupan nanti membaca status gerbang yang baru (:461-473).
- **Operator lebih dulu mengoreksi:** hasil operator menang, baik saat mencatat (P1) maupun saat membatalkan (status tidak lagi sama).
- **Dua orang mencatat bersamaan:** indeks unik per siswa per tanggal aktif (bagian 9) menolak yang kedua dengan pesan biasa, bukan halaman galat.
- **Wali kelas bersamaan dengan kios atau operator:** `catatManual` menolak bila catatan sudah ada (:341-345). `terapkanHari` lalu membaca ulang **satu kali** dan memakai tabel 3a.
- **Bersamaan dengan penutupan gerbang:** bila penutupan menang, siswa menjadi Alpa lalu dikoreksi; bila permohonan menang, penutupan melewatinya (A/Services/PenutupanPresensiService.php:483-487).
- Urutan kunci: baris hari, penutupan gerbang, catatan presensi, penutupan jurnal, kehadiran kelas. Transaksi diulang sampai 3 kali saat deadlock.

## 7. Poin otomatis (jawaban c)

- **Alpa → Izin/Sakit:** poin alpa dibatalkan "koreksi presensi" oleh pendengar yang ada (K/Services/PoinOtomatisService.php:99-144).
- **Dibatalkan menjadi Alpa:** poin dibuat lagi dengan bobot aturan **saat itu**, yang bisa berbeda dari bobot semula.
- **Dibatalkan menjadi Hadir dari tap:** poin terlambat muncul bila jam tap memang terlambat (:195).
- **Tahap Menunggu:** gugur bila total turun di bawah ambang, dan hidup lagi bila total naik (K/Services/TahapanPoin.php:63-101).
- **Tahap Selesai dan skorsing yang sudah dijatuhkan:** tidak berubah. Surat atau tindakan BK tetap tercatat walaupun totalnya turun. BK yang memutuskan perlu tidaknya koreksi.
- **Poin gagal dihitung:** presensi tetap tersimpan; `simas:hitung-ulang-poin` memperbaikinya untuk 7 hari terakhir, sama dengan batas mundur wali kelas.

## 8. Pindah rombel, ganti wali, dan catatan bertumpuk (jawaban d dan e)

- `penempatan_rombel` tidak menyimpan riwayat tanggal. Rombel saat permohonan dibuat **disalin** ke permohonan, sedangkan tiap catatan presensi menyimpan rombel pada saat diterapkan (`catatManual` :312).
- **Siswa pindah rombel:** hari mendatang tetap berlaku dan memakai rombel baru. Wali kelas lama kehilangan akses, termasuk ke bukti; wali kelas baru mendapatkannya.
- **Wali kelas berganti:** hak mengikuti wali aktif hari ini. Permohonan lama tetap berlaku, dan nama pencatat tidak berubah.
- Keterbatasan lama: hari lampau sebelum pindah rombel tercatat di rombel baru, sama seperti catat manual operator sekarang.
- **Tanggal bertumpuk:** permohonan baru ditolak seluruhnya dan pesannya menyebut tanggal yang bertumpuk. Hari Dilewati dan Dibatalkan tidak dihitung, jadi tanggal itu bisa dicatat lagi.
- Sakit yang berlanjut dicatat sebagai permohonan baru mulai hari berikutnya. Mengganti jenis: batalkan, lalu catat ulang.

## 9. Tabel, hak akses, dan layar (jawaban f)

**`permohonan_presensi`:** `siswa_id` atau `ptk_id` (CHECK tepat satu, pola `presensi_harian`), `tahun_ajaran_id` (restrict), `rombel_id` (restrict, null untuk PTK), `jenis`, `tanggal_mulai`, `tanggal_selesai`, `alasan`, `bukti_path`, `status`, `diajukan_oleh`, `diputuskan_oleh`, `diputuskan_pada`, `alasan_tolak`, `dibatalkan_oleh`, `dibatalkan_pada`, waktu baku.

**`permohonan_presensi_hari`:** `permohonan_presensi_id`, `siswa_id` atau `ptk_id` (salinan), `tanggal`, `status` (menunggu, diterapkan, dilewati, dibatalkan), `alasan_lewat`, `keadaan_awal` (kosong, alpa), `presensi_harian_id` (nullOnDelete), `diterapkan_pada`, dan kolom virtual `penanda_aktif` (1 bila menunggu atau diterapkan, selain itu null).
Indeks unik: (`siswa_id`, `tanggal`, `penanda_aktif`) dan (`ptk_id`, `tanggal`, `penanda_aktif`), pola `wali_kelas`. Tidak ada kolom baru di `presensi_harian`.

**Hak akses**

| Siapa | Daftar dan alasan | Bukti | Catat | Batalkan |
|---|---|---|---|---|
| Wali kelas aktif siswa itu | Ya, rombelnya | Ya | Ya | Ya, dalam batas butir 4 |
| Operator | Ya, semua | Ya | Tidak (pakai Catat manual) | Ya (pertanyaan 4) |
| Kepala sekolah | Tidak ada layar di putaran 1 | Ya, lewat tautan | Tidak | Tidak |
| Petugas Presensi, guru lain | Tidak | Tidak | Tidak | Tidak |

- Izin baru hanya untuk operator: `ViewAny:PermohonanPresensi` dan `Update:PermohonanPresensi` (PeranDanIzinSeeder). Super admin lolos lewat `Gate::before`.
- Petugas Presensi tetap melihat status dan "Permohonan #12" di presensi harian, tanpa alasan dan bukti.
- Bukti: JPG, PNG, atau PDF, paling besar 5 MB, jenis dibaca dari isi berkas, pola `SuratMasukService` (app/Domains/Persuratan/Services/SuratMasukService.php:54-57) dan `PindaianSuratMasukController`. Foto diproses `PemrosesFoto`; HEIC ditolak dengan petunjuk yang sudah ada (A/Services/JurnalMengajarService.php:111).

**Layar HP wali kelas** (/guru, halaman "Izin dan Sakit", satu kolom):
1. Daftar catatan rombelnya: nama, jenis, rentang, ringkasan hasil, tombol Pendekkan dan Batalkan.
2. Tombol "Catat izin/sakit": siswa, jenis (dua tombol besar), tanggal mulai dan selesai (bawaan hari ini), alasan, foto bukti dari kamera atau galeri.
3. Hasil per tanggal tampil sesudah menyimpan.

Halaman memakai `KhususGuru`, dimulai dengan `penggunaAdalahGuruAktif()`, lalu syarat wali kelas (app/Filament/Support/KhususGuru.php:17-20).

**Daftar test** (semuanya terlihat merah dulu)
- Mencatat: setiap baris tabel 3a; 30 hari lolos dan 31 ditolak; mundur 7 lolos dan 8 ditolak; semester berakhir; bukan wali kelas; wali yang sudah diakhiri; alasan kosong; tanggal bertumpuk; indeks unik.
- Hari mendatang: diterapkan pada harinya; dua kali lari; terlewat lalu Alpa; tap lebih dulu; dipanggil sebelum penutupan; galat satu hari tidak menghentikan yang lain maupun penutupan.
- Membatalkan: setiap baris tabel 3b; tap lagi sesudah batal; jam dari tap yang ditolak; koreksi operator tidak tertimpa; hari lebih dari 7 hari tetap berlaku.
- Kelas: Alpa → Izin; Bolos tetap; pilihan guru tetap; P3 menjadi Hadir, bukan Bolos; P3 saat penutupan.
- Poin: alpa batal dan kembali; tahap Menunggu gugur dan hidup lagi; tahap Selesai tetap.
- Hak dan privasi: bukti untuk tiap peran; pindah rombel; ganti wali; log dan keterangan presensi tanpa isi alasan; penjaga bawaan panel /guru.
- Balapan dengan dua koneksi sungguhan: tidak bisa diuji wajar di PHPUnit. Yang diuji adalah prasyarat P1, indeks unik, dan pembacaan ulang.

## 10. Langkah per commit (jawaban g)

| Commit | Isi | Perkiraan (kode + test) |
|---|---|---|
| C1 | Dua tabel, model, enum, factory | 350 baris |
| C2 | P1 dan P2 di `PresensiGerbangService` | 300 baris |
| C3 | `PermohonanPresensiService`: catat dan `terapkanHari` | 650 baris |
| C4 | Perintah terjadwal dan panggilan sebelum penutupan | 200 baris |
| C5 | Batal dan pendekkan (tanpa kelas) | 500 baris |
| C6 | P3: kehadiran kelas sesudah batal | 350 baris |
| C7 | Bukti privat, rute, policy | 350 baris |
| C8 | Halaman /guru | 450 baris |
| C9 | Resource /admin dan izin operator | 350 baris |
| C10 | Pemeriksaan pemakaian saat menghapus rombel dan tahun ajaran, CLAUDE.md, uji manual | 200 baris |

- Paling berisiko: C6, lalu C2 dan C5. Usul: berhenti untuk tinjauan sesudah C6, sebelum layar dibuat.
- C10 mengubah CLAUDE.md (lingkup, aturan penulisan permohonan, pengecualian hitung pemakaian), jadi **butuh izin Riyan**.
- Staging memerlukan migrate dan `PeranDanIzinSeeder`.

## 11. Kesiapan putaran 2 (pengajuan guru)

- **Satu tabel lebih baik daripada dua.** Rentang, hari, bukti, pembatalan, dan penerapan ke presensi sama persis; yang berbeda hanya siapa yang mengajukan dan perlu tidaknya persetujuan. Dua tabel berarti dua salinan `terapkanHari` dan `batalkanHari`, yaitu bagian paling berisiko. Kerugiannya: beberapa kolom kosong untuk siswa, dan setiap daftar wajib menyaring siswa atau PTK.
- **Data putaran 1 tidak berubah.** `ptk_id`, `diputuskan_*`, `alasan_tolak`, serta nilai Menunggu dan Ditolak sudah disiapkan. Jenis Dinas Luar cukup menambah nilai enum. Permohonan siswa selalu Disetujui sejak dibuat, dengan `diputuskan_oleh` kosong.
- Jadwal hanya mengambil hari dari permohonan **Disetujui**, jadi permohonan guru yang Menunggu tidak pernah menjadi presensi.
- Larangan memverifikasi permohonan sendiri diperiksa di Service dengan `ptk_id` milik akun operator, bukan hanya `diajukan_oleh`. Surat tugas wajib untuk Dinas Luar, juga di Service.
- **Disetujui sesudah gerbang ditutup:** hari yang sudah Alpa dikoreksi lewat jalur yang sama. Hari yang sudah Hadir tidak diubah dan disebutkan ke operator.
- **Disetujui sesudah jurnal ditutup:** `koreksi` memanggil `sinkronPtk` (:499), sehingga alasan jam tidak terisi ikut terisi. Alasan yang diisi manual tidak ditimpa, dan hanya selama semester belum berakhir (A/Services/SinkronAlasanJurnalService.php:19-23).
- Batas mundur dihitung dari tanggal **pengajuan**, bukan persetujuan, supaya guru tidak dirugikan oleh verifikasi yang lambat.
- Daftar Menunggu di dasbor operator dan kepala sekolah cukup membaca `status` dan `created_at`; "lewat 1 hari sekolah" dihitung lewat `JadwalPresensi`.

## 12. Tidak diperiksa

- Lama `terapkanHari` untuk 8 hari sekaligus di Hostinger.
- Perilaku kamera dan unggah bukti di HP sungguhan; masuk uji manual.
- Nomor baris merujuk ke `d674e84` dan bisa bergeser.

## 13. Pertanyaan yang butuh keputusan

1. **Siswa sudah tap dan ditolak kios, lalu izinnya dibatalkan. Jam masuknya?** Usul: jam tap pertama yang ditolak, tanpa tap ulang. Pilihan lain: melepas tautan scan supaya catatan bisa dihapus, tetapi siswa harus tap ulang dan bisa tercatat terlambat.
2. **Bolehkah sistem membetulkan kehadiran kelas Izin/Sakit yang terisi otomatis di jurnal guru saat izin dibatalkan (P3)?** Usul: ya, hanya untuk baris yang masih sama dengan penanda gerbang. Bila tidak, rekap kelas tetap menulis Izin sampai diubah guru atau operator.
3. **"Catatannya sendiri" bila wali kelas berganti atau siswa pindah rombel?** Usul: wali kelas aktif siswa saat ini boleh membatalkan dan memendekkan semua catatan siswa itu; wali lama tidak lagi.
4. **Apakah operator juga terikat batas 7 hari saat membatalkan?** Usul: tidak, selama semesternya belum berakhir, karena wali kelas diarahkan ke operator untuk hari yang lebih lama.
5. **Izin perubahan CLAUDE.md di C10?** Usul: ya; teksnya ditunjukkan lebih dulu sebelum di-commit.
