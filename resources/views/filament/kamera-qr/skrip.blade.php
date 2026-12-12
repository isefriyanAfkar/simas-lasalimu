{{--
    Pemindai QR kamera yang dipakai bersama, di satu tempat: memuat pembaca
    QR (ponyfill barcode-detector) lalu logika kameranya, window.kameraQr.
    Halaman yang memakainya cukup satu
    @include('filament.kamera-qr.skrip'); lewat variabel $sekaliNavigasi
    (bawaan false) tag ponyfill diberi data-navigate-once, untuk halaman yang
    dibuka lewat wire:navigate. Tidak tercakup PHPUnit: diuji dengan tangan
    lewat docs/uji-manual-kios.md dan otomatis di Edge headless dengan
    kamera palsu (scripts/uji-kamera-kios.ps1). Berkas pembaca QR dan
    asal-usulnya dijelaskan di public/vendor/kios-qr/README.md.
--}}
@php($sekaliNavigasi ??= false)
<script src="{{ asset('vendor/kios-qr/barcode-detector-3.2.5.ponyfill.iife.js') }}" @if ($sekaliNavigasi) data-navigate-once @endif></script>
<script>
    /**
     * Bagian kamera dari komponen Alpine sebuah halaman (window.kameraQr(sumber, opsi)),
     * digabung ke komponen tuan rumah lewat spread:
     *
     *     return { ...window.kameraQr(sumber, opsi), ...milikTuanRumah };
     *
     * Kontrak tuan rumah:
     * - sumber.wasm (wajib): URL berkas pembaca zxing-wasm di server ini.
     * - opsi.padaKode (wajib): fungsi yang dipanggil dengan kode yang terbaca
     *   kamera, this = komponen tuan rumah (di kios: this.masukkan(kode), yaitu
     *   antrean yang sama dengan kolom keyboard).
     * - opsi.refVideo (bawaan 'video'): nama x-ref elemen <video> di markup
     *   tuan rumah, dibaca lewat this.$refs.
     * - opsi.setelahKontrol (opsional): fungsi yang dipanggil sesudah tombol
     *   kamera ditekan (paksa = false) dan sesudah kamera dipilih (paksa =
     *   true), this = komponen tuan rumah; di kios untuk mengembalikan fokus
     *   ke kolom kartu.
     * - opsi.kunci (bawaan 'kamera-qr'): kunci localStorage untuk pilihan
     *   nyala/mati dan kamera terpilih per perangkat.
     * - Markup tuan rumah memakai keadaan dan method yang digabungkan di sini:
     *   kamera.status ('mati', 'memuat', 'menyala', 'galat'), kamera.pesan,
     *   kamera.perangkat, kamera.dipilih, tombolKamera(), gantiKamera(id),
     *   dan mulaiKamera() (dipanggil tuan rumah saat mulai, kalau mau pilihan
     *   tersimpan dipulihkan). Halaman yang mengganti tombolKamera() atau
     *   kameraGagal() boleh memakai nyalakanKamera(), hentikanAliran(), dan
     *   kameraGagal(pesan, nomor) sebagai bagian yang disediakan di sini.
     * - Ponyfill (window.BarcodeDetectionAPI) harus sudah dimuat; partial ini
     *   memuatnya tepat sebelum skrip ini.
     *
     * Satu tombol: "Nyalakan kamera" selama kamera mati, "Matikan kamera"
     * selama kamera memuat, menyala, atau menampilkan galat; tanpa mode.
     * Selama kamera menyala, QR dibaca BERSAMAAN dengan kolom keyboard, jadi
     * pembaca RFID dan pemindai QR USB tetap berfungsi; kode yang dibaca
     * kamera masuk ke antrean tuan rumah lewat opsi.padaKode, sama dengan
     * kode yang diketik (di kios: masukkan).
     *
     * Pembaca: ponyfill barcode-detector (window.BarcodeDetectionAPI), selalu
     * ZXing-WASM, tidak pernah BarcodeDetector bawaan browser, supaya setiap
     * perangkat membaca dengan cara yang sama. Berkas .wasm dimuat dari
     * server ini (locateFile) dan pembaca disiapkan sepenuhnya
     * (fireImmediately) SEBELUM kamera diminta. Kalau tidak bisa disiapkan
     * (berkas hilang, tanpa WebAssembly, skrip tidak termuat) kamera tetap
     * mati dengan pesan yang jelas: kamera tidak pernah tampak "menyala"
     * tanpa membaca. Lima kegagalan baca berturut-turut juga mematikan
     * kamera dengan pesan.
     *
     * Satu start pada satu waktu: setiap start dan setiap penghentian
     * mengambil nomor baru (sesi). Start yang terlampaui saat menunggu
     * (pembaca, kamera, atau video; misalnya "Matikan" lalu "Nyalakan" ditekan
     * cepat selagi .wasm masih dimuat, atau halaman disembunyikan lalu
     * ditampilkan lagi) menghentikan track kamera yang didapatnya sendiri dan
     * tidak mengubah apa pun lagi, sehingga pada akhirnya tepat satu aliran
     * hidup saat kamera menyala dan tidak ada saat kamera mati. Pembacaan
     * frame yang selesai sesudah kamera dimatikan atau dimulai ulang dibuang,
     * tidak pernah diantrekan.
     *
     * Laju baca: BACA_PER_DETIK = 5, satu frame tiap 200 ms, tidak pernah dua
     * sekaligus. Kartu yang diam di depan lensa terbaca dalam sekitar 0,2
     * detik, cukup cepat untuk antrean di gerbang, sementara satu lintasan
     * ZXing pada frame 640x480 (puluhan milidetik di laptop, lebih lama di HP
     * murah) membuat prosesor tetap lengang dan baterai HP kios awet.
     * Kamera sendiri tetap mengalir dengan lajunya; hanya pembacaannya yang
     * dibatasi.
     *
     * Kode yang sama: sebuah kode dibaca sekali selama tetap terlihat. Kode itu
     * dibaca lagi hanya sesudah hilang dari pandangan selama HILANG_MS (3
     * detik) DAN JEDA_ULANG_MS (10 detik) telah lewat sejak terakhir dibaca.
     * Server tetap menjawab "Sudah tercatat" untuk ulangan.
     *
     * Daya: selama halaman tersembunyi (document.hidden) pembacaan berhenti
     * dan setiap track kamera dihentikan (lampu kamera mati); saat halaman
     * terlihat lagi kamera menyala lagi kalau pilihan tersimpannya "nyala".
     *
     * Diingat per perangkat (localStorage, kunci opsi.kunci): nyala/mati dan
     * kamera terpilih. Membaca atau menulisnya dibungkus try/catch; kalau
     * penyimpanan tidak bisa dipakai, bawaannya "mati". Daftar kamera tampil
     * kalau ada lebih dari satu kamera; kamera belakang (facingMode
     * environment) diminta kalau belum ada yang dipilih. Memilih kamera lain
     * saat kamera memuat atau menyala memulai ulang dengan kamera baru;
     * sesudahnya opsi.setelahKontrol dipanggil dengan paksa = true.
     *
     * Pesan sebagai ganti kamera, sementara keyboard tetap berfungsi: bukan
     * https (kamera butuh halaman aman), izin ditolak, tidak ada kamera,
     * kamera dipakai aplikasi lain, pembaca gagal dimuat, dan kegagalan
     * lainnya. "Matikan kamera" menghapus pesan dan menyimpan "mati", jadi
     * kamera tidak menyala lagi pada pemuatan berikutnya.
     */
    window.kameraQr = function (sumber, opsi = {}) {
        const BACA_PER_DETIK = 5;
        const SELANG_BACA_MS = 1000 / BACA_PER_DETIK;
        const HILANG_MS = 3000;
        const JEDA_ULANG_MS = 10000;
        const LUPAKAN_MS = 60000;
        const GAGAL_BERTURUT_MAKS = 5;
        const KUNCI = opsi.kunci ?? 'kamera-qr';
        const REF_VIDEO = opsi.refVideo ?? 'video';
        const TETAP = 'Kartu dan pemindai tetap bisa dipakai.';
        const PESAN = {
            bukanHttps: `Kamera hanya bisa dipakai di alamat https://. ${TETAP}`,
            pembaca: `Pembaca QR gagal dimuat dari server, jadi kamera tidak dinyalakan. ${TETAP} Hubungi operator.`,
            izin: `Izin kamera ditolak. Izinkan kamera untuk situs ini di pengaturan browser, lalu tekan Nyalakan kamera lagi. ${TETAP}`,
            tidakAda: `Kamera tidak ditemukan. ${TETAP}`,
            sibuk: `Kamera sedang dipakai aplikasi lain. Tutup aplikasi itu, lalu tekan Nyalakan kamera lagi. ${TETAP}`,
            lain: `Kamera tidak bisa dinyalakan. ${TETAP}`,
            berhenti: `Pembaca QR berhenti bekerja, jadi kamera dimatikan. Tekan Nyalakan kamera untuk mencoba lagi. ${TETAP}`,
        };

        // Disimpan di luar keadaan reaktif Alpine: MediaStream atau detektor
        // tidak boleh dibungkus proxy reaktif.
        let sesi = 0;
        let aliran = null;
        let detektor = null;
        let persiapan = null;
        let pewaktu = null;
        let membaca = false;
        let gagalBerturut = 0;
        const kodeTerlihat = new Map();

        const hentikanTrack = (aliranIni) => aliranIni?.getTracks().forEach((track) => track.stop());

        const bacaPilihan = () => {
            try {
                const tersimpan = JSON.parse(window.localStorage.getItem(KUNCI) ?? 'null');

                return { nyala: tersimpan?.nyala === true, kamera: typeof tersimpan?.kamera === 'string' ? tersimpan.kamera : '' };
            } catch (e) {
                return { nyala: false, kamera: '' };
            }
        };

        const simpanPilihan = (pilihan) => {
            try {
                window.localStorage.setItem(KUNCI, JSON.stringify(pilihan));
            } catch (e) {}
        };

        const siapkanPembaca = () => {
            persiapan ??= (async () => {
                const api = window.BarcodeDetectionAPI;

                if (typeof window.WebAssembly !== 'object' || ! api?.prepareZXingModule || ! api?.BarcodeDetector) {
                    throw new Error('Pembaca QR tidak tersedia di browser ini.');
                }

                await api.prepareZXingModule({
                    overrides: {
                        locateFile: (path, prefix) => path.endsWith('.wasm') ? sumber.wasm : prefix + path,
                    },
                    fireImmediately: true,
                });

                detektor = new api.BarcodeDetector({ formats: ['qr_code'] });
            })().catch((galat) => {
                persiapan = null;

                throw galat;
            });

            return persiapan;
        };

        return {
            kamera: { status: 'mati', pesan: null, perangkat: [], dipilih: '' },

            mulaiKamera() {
                this.kamera.dipilih = bacaPilihan().kamera;

                if (bacaPilihan().nyala) {
                    this.nyalakanKamera();
                }

                document.addEventListener('visibilitychange', () => {
                    if (document.hidden) {
                        if (this.kamera.status === 'menyala' || this.kamera.status === 'memuat') {
                            this.hentikanAliran();
                            this.kamera.status = 'mati';
                        }
                    } else if (bacaPilihan().nyala) {
                        this.nyalakanKamera();
                    }
                });
            },

            tombolKamera() {
                if (this.kamera.status === 'mati') {
                    simpanPilihan({ nyala: true, kamera: this.kamera.dipilih });
                    this.nyalakanKamera();
                } else {
                    simpanPilihan({ nyala: false, kamera: this.kamera.dipilih });
                    this.hentikanAliran();
                    this.kamera.status = 'mati';
                    this.kamera.pesan = null;
                }

                opsi.setelahKontrol?.call(this, false);
            },

            gantiKamera(id) {
                this.kamera.dipilih = id;
                simpanPilihan({ nyala: bacaPilihan().nyala, kamera: id });

                if (this.kamera.status === 'menyala' || this.kamera.status === 'memuat') {
                    this.hentikanAliran();
                    this.kamera.status = 'mati';
                    this.nyalakanKamera();
                }

                opsi.setelahKontrol?.call(this, true);
            },

            async nyalakanKamera() {
                if (this.kamera.status === 'menyala' || this.kamera.status === 'memuat' || document.hidden) {
                    return;
                }

                this.hentikanAliran();
                const nomor = sesi;
                this.kamera.status = 'memuat';
                this.kamera.pesan = null;

                if (! window.isSecureContext || ! navigator.mediaDevices?.getUserMedia) {
                    return this.kameraGagal(PESAN.bukanHttps, nomor);
                }

                try {
                    await siapkanPembaca();
                } catch (e) {
                    return this.kameraGagal(PESAN.pembaca, nomor);
                }

                if (nomor !== sesi) {
                    return;
                }

                let milikSesi;

                try {
                    milikSesi = await this.mintaKamera(this.kamera.dipilih);
                } catch (e) {
                    return this.kameraGagal(this.pesanGalatKamera(e), nomor);
                }

                if (nomor !== sesi || document.hidden) {
                    hentikanTrack(milikSesi);

                    return;
                }

                aliran = milikSesi;
                const video = this.$refs[REF_VIDEO];
                video.srcObject = milikSesi;

                try {
                    await video.play();
                } catch (e) {}

                // Dihentikan atau dimulai ulang selagi video dimulai:
                // penghentian itu sudah mengakhiri aliran ini.
                if (nomor !== sesi) {
                    return;
                }

                this.kamera.status = 'menyala';
                gagalBerturut = 0;
                clearInterval(pewaktu);
                pewaktu = setInterval(() => this.bacaFrame(nomor), SELANG_BACA_MS);
                this.daftarKamera();
            },

            async mintaKamera(id) {
                const video = id ? { deviceId: { exact: id } } : { facingMode: { ideal: 'environment' } };

                try {
                    return await navigator.mediaDevices.getUserMedia({ video, audio: false });
                } catch (galat) {
                    if (id && (galat?.name === 'OverconstrainedError' || galat?.name === 'NotFoundError')) {
                        this.kamera.dipilih = '';

                        return navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false });
                    }

                    throw galat;
                }
            },

            pesanGalatKamera(galat) {
                return {
                    NotAllowedError: PESAN.izin,
                    SecurityError: PESAN.izin,
                    NotFoundError: PESAN.tidakAda,
                    OverconstrainedError: PESAN.tidakAda,
                    NotReadableError: PESAN.sibuk,
                }[galat?.name] ?? PESAN.lain;
            },

            /**
             * Hanya start (atau pembacaan) bernomor `nomor` yang boleh masih
             * gagal: yang sudah terlampaui menyerahkan keadaan kepada yang
             * lebih baru.
             */
            kameraGagal(pesan, nomor) {
                if (nomor !== sesi) {
                    return;
                }

                this.hentikanAliran();
                this.kamera.status = 'galat';
                this.kamera.pesan = pesan;
            },

            /**
             * Mengakhiri start atau aliran yang sedang berjalan: setiap start
             * yang masih menunggu terlampaui (nomor baru), pembacaan berhenti,
             * dan setiap track aliran saat ini dihentikan.
             */
            hentikanAliran() {
                sesi++;
                clearInterval(pewaktu);
                pewaktu = null;
                hentikanTrack(aliran);
                aliran = null;

                if (this.$refs[REF_VIDEO]) {
                    this.$refs[REF_VIDEO].srcObject = null;
                }
            },

            async daftarKamera() {
                try {
                    const perangkat = (await navigator.mediaDevices.enumerateDevices()).filter((satu) => satu.kind === 'videoinput');
                    this.kamera.perangkat = perangkat.map((satu, urutan) => ({ id: satu.deviceId, label: satu.label || `Kamera ${urutan + 1}` }));
                    this.kamera.dipilih ||= aliran?.getVideoTracks()[0]?.getSettings().deviceId ?? '';
                } catch (e) {}
            },

            async bacaFrame(nomor) {
                const video = this.$refs[REF_VIDEO];

                if (nomor !== sesi || membaca || ! detektor || ! video || video.readyState < 2) {
                    return;
                }

                membaca = true;

                try {
                    const hasil = await detektor.detect(video);

                    if (nomor !== sesi) {
                        return;
                    }

                    gagalBerturut = 0;
                    const sekarang = Date.now();
                    hasil.forEach((satu) => this.terimaDariKamera(satu.rawValue, sekarang));

                    kodeTerlihat.forEach((catatan, kode) => {
                        if (sekarang - catatan.terlihat > LUPAKAN_MS) {
                            kodeTerlihat.delete(kode);
                        }
                    });
                } catch (e) {
                    if (nomor === sesi && ++gagalBerturut >= GAGAL_BERTURUT_MAKS) {
                        this.kameraGagal(PESAN.berhenti, nomor);
                    }
                } finally {
                    membaca = false;
                }
            },

            terimaDariKamera(nilai, sekarang) {
                const kode = String(nilai ?? '').trim();

                if (kode === '') {
                    return;
                }

                const catatan = kodeTerlihat.get(kode);

                if (catatan && (sekarang - catatan.terlihat < HILANG_MS || sekarang - catatan.terbaca < JEDA_ULANG_MS)) {
                    catatan.terlihat = sekarang;

                    return;
                }

                kodeTerlihat.set(kode, { terbaca: sekarang, terlihat: sekarang });
                opsi.padaKode.call(this, kode);
            },
        };
    };
</script>
