{{--
    The kiosk camera's browser logic, in one place. Not covered by PHPUnit:
    tested by hand with docs/uji-manual-kios.md (and in headless Edge with a
    fake camera). The QR reader files and their origin are described in
    public/vendor/kios-qr/README.md.
--}}
<script>
    /**
     * Camera part of the kiosk's Alpine component, merged into
     * kiosPresensi() (window.kiosKamera(sumber), sumber.wasm = URL of the
     * zxing-wasm reader on this server).
     *
     * One button: "Nyalakan kamera" while the camera is off, "Matikan kamera"
     * while it is loading, on, or showing an error; no modes. While the
     * camera is on it reads QR codes AT THE SAME TIME as the keyboard field,
     * so RFID readers and USB QR scanners keep working; a code read by the
     * camera goes into the same queue (masukkan) as a typed one.
     *
     * Reader: barcode-detector's ponyfill (window.BarcodeDetectionAPI), always
     * ZXing-WASM, never the browser's own BarcodeDetector, so every device
     * reads the same way. The .wasm file is loaded from this server
     * (locateFile) and the reader is fully prepared (fireImmediately) BEFORE
     * the camera is asked for. If it cannot be prepared (file missing, no
     * WebAssembly, script not loaded) the camera stays off with a clear
     * message: it never looks "on" without reading. Five failed reads in a
     * row also turn it off with a message.
     *
     * One start at a time: every start and every stop takes a new number
     * (sesi). A start that is overtaken while it waits (for the reader, the
     * camera, or the video; for example "Matikan" then "Nyalakan" pressed
     * quickly while the .wasm is still loading, or the page hidden and shown
     * again) stops the camera tracks it got itself and changes nothing else,
     * so in the end exactly one stream is live when the camera is on and none
     * when it is off. A frame read that ends after the camera was turned off
     * or restarted is dropped, never queued.
     *
     * Reading rate: BACA_PER_DETIK = 5, one frame every 200 ms, never two at
     * once. A card held still in front of the lens is read within about
     * 0.2 s, quick enough for a line at the gate, while one ZXing pass over a
     * 640x480 frame (tens of milliseconds on a laptop, more on a cheap
     * phone) keeps the processor mostly idle and the battery of a phone
     * kiosk lasting. The camera itself still streams at its own rate; only
     * the decoding is limited.
     *
     * Same code: a code is read once while it stays in view. It is read
     * again only after it has been out of view for HILANG_MS (3 s) AND
     * JEDA_ULANG_MS (10 s) have passed since it was last read. The server
     * still answers "Sudah tercatat" for a repeat.
     *
     * Power: while the page is hidden (document.hidden) reading stops and
     * every camera track is stopped (the camera light goes off); when the
     * page is seen again the camera starts again if the saved choice is
     * "on".
     *
     * Remembered per device (localStorage "kios-kamera"): on/off and the
     * chosen camera. Reading or writing it is wrapped in try/catch; when the
     * storage cannot be used the kiosk works with the default "off".
     * The camera list shows when there is more than one camera; the back
     * camera (facingMode environment) is asked for when none was chosen.
     * Choosing another camera while one is loading or on restarts with the
     * new one; afterwards the focus goes back to the card field (see
     * kiosPresensi's fokus).
     *
     * Messages instead of a camera, while the keyboard keeps working: not
     * https (camera needs a secure page), permission refused, no camera,
     * camera busy in another app, reader failed to load, any other failure.
     * "Matikan kamera" clears the message and saves "off", so it does not
     * come back on the next load.
     */
    window.kiosKamera = function (sumber) {
        const BACA_PER_DETIK = 5;
        const SELANG_BACA_MS = 1000 / BACA_PER_DETIK;
        const HILANG_MS = 3000;
        const JEDA_ULANG_MS = 10000;
        const LUPAKAN_MS = 60000;
        const GAGAL_BERTURUT_MAKS = 5;
        const KUNCI = 'kios-kamera';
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

        // Kept outside Alpine's reactive state: a MediaStream or the detector
        // must not be wrapped in a reactive proxy.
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

                this.fokus();
            },

            gantiKamera(id) {
                this.kamera.dipilih = id;
                simpanPilihan({ nyala: bacaPilihan().nyala, kamera: id });

                if (this.kamera.status === 'menyala' || this.kamera.status === 'memuat') {
                    this.hentikanAliran();
                    this.kamera.status = 'mati';
                    this.nyalakanKamera();
                }

                this.fokus(true);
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
                const video = this.$refs.video;
                video.srcObject = milikSesi;

                try {
                    await video.play();
                } catch (e) {}

                // Stopped or restarted while the video was starting: the
                // stop already ended this stream.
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
             * Only the start (or reading) numbered `nomor` may still fail:
             * one that was overtaken leaves the state to the newer one.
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
             * Ends the current start or stream: every start still waiting is
             * overtaken (new number), reading stops, and every track of the
             * current stream is stopped.
             */
            hentikanAliran() {
                sesi++;
                clearInterval(pewaktu);
                pewaktu = null;
                hentikanTrack(aliran);
                aliran = null;

                if (this.$refs.video) {
                    this.$refs.video.srcObject = null;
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
                const video = this.$refs.video;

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
                this.masukkan(kode);
            },
        };
    };
</script>
