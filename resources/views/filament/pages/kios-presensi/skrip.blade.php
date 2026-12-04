{{--
    The kiosk's browser logic, in one place. Not covered by PHPUnit: tested by
    hand with docs/uji-manual-kios.md. The server side (what a scan records,
    which kind of result it answers, the server time for the clock) is in
    App\Filament\Pages\KiosPresensi.
--}}
<script>
    /**
     * Alpine component of the gate kiosk (x-data="kiosPresensi()").
     *
     * Queue: a card reader or QR scanner types the code into the hidden,
     * always-focused field and presses Enter. Every reading goes into a
     * queue and is sent to $wire.pindai() one at a time, oldest first, so a
     * card tapped while the previous scan is still on its way is never
     * dropped. At most MAKS_ANTREAN readings wait; more are ignored (a
     * reader stuck sending).
     *
     * Old result hidden: as soon as a reading is being sent, the previous
     * result card is hidden and "Memproses…" shows, so the next person
     * never mistakes the previous person's card for their own. A new result
     * stays for TAMPIL_MS, or until the next queued reading is sent, but at
     * least TAMPIL_MIN_MS, so each person in a quick line still sees theirs.
     *
     * Tone per kind of result (the answer of pindai()):
     * - diterima (arrival or leaving recorded): two rising high tones
     * - ganda (already recorded, nothing changed): one middle tone
     * - ditolak, and a failed request: three low buzzes
     *
     * Clock: the time shown is the server time (waktuServerMs, from
     * tetapHidup()) plus the time passed on the device since, drawn every
     * second in the school's time zone. It never counts seconds itself, so a
     * timer held back while the window is hidden cannot make it wrong; the
     * device's own clock and time zone do not matter. When the page is seen
     * again (visibilitychange, focus) it asks the server at once
     * (tetapHidup), which also renews the session or, if the session is
     * gone, reloads the page (see Errors) before anyone scans.
     *
     * Errors: the Livewire error window never covers the kiosk.
     * - 419 (page expired, for example after the laptop slept past the
     *   session on plain HTTP): the page reloads by itself, the "remember
     *   me" cookie signs the device in again, and the page asks for the scan
     *   once more
     * - any other server error, or no connection: the screen shows
     *   "Tidak terhubung ke server. Ulangi scan." with the refusal tone, and
     *   the next reading in the queue is sent as usual
     * Two layers, so that a missed interceptor cannot bring the window back:
     * a Livewire request interceptor (preventDefault), and a fallback that
     * answers Livewire's "This page has expired" / empty-response question
     * by reloading, and closes an error window that still appears. When the
     * interceptor is in place, <html data-kios-sesi="aktif"> is set, to check
     * in the browser console during manual tests.
     *
     * Focus: the hidden field takes the focus back every second, after it
     * loses it, and after every scan, so the reader always types into it.
     * The camera list (data-kios-tetap-fokus) may keep the focus while
     * someone is choosing, at most TAHAN_FOKUS_MS (10 s); after a camera is
     * chosen the focus goes back at once. A card read while the list has the
     * focus is lost, so choose the camera when nobody is in line. The field
     * asks for no on-screen keyboard (inputmode="none").
     *
     * Camera: merged in from kamera.blade.php (window.kiosKamera); a code
     * read by the camera goes into the same queue through masukkan().
     */
    window.kiosPresensi = function (sumber = {}) {
        const MAKS_ANTREAN = 20;
        const TAMPIL_MS = 6000;
        const TAMPIL_MIN_MS = 1500;
        const JEDA_SINKRON_MS = 2000;
        const TAHAN_FOKUS_MS = 10000;
        const NADA = {
            diterima: { frekuensi: [880, 1320], bentuk: 'sine' },
            ganda: { frekuensi: [660], bentuk: 'sine' },
            ditolak: { frekuensi: [220, 180, 220], bentuk: 'square' },
        };

        return {
            ...(window.kiosKamera ? window.kiosKamera(sumber) : {}),
            kode: '',
            antrean: [],
            sibuk: false,
            tampil: false,
            galat: null,
            ulangi: false,
            pemutar: null,
            penghapus: null,
            jam: '',
            selisihMs: 0,
            zona: undefined,
            sinkronTerakhir: 0,
            tertahanSejak: null,

            mulai() {
                try {
                    this.ulangi = sessionStorage.getItem('kios-ulangi') === '1';
                    sessionStorage.removeItem('kios-ulangi');
                } catch (e) {}

                this.aturJam(this.$wire.waktuServerMs, this.$wire.zonaWaktu, 0);
                setInterval(() => this.gambarJam(), 1000);
                document.addEventListener('visibilitychange', () => {
                    if (! document.hidden) {
                        this.sinkron();
                    }
                });
                window.addEventListener('focus', () => this.sinkron());

                this.mulaiKamera?.();
                this.fokus();
                setInterval(() => this.fokus(), 1000);
            },

            /**
             * Server time $ms seen $perjalananMs after the request left:
             * half of the round trip is taken as the way back.
             */
            aturJam(ms, zona, perjalananMs) {
                if (ms > 0) {
                    this.selisihMs = ms + perjalananMs / 2 - Date.now();
                }

                this.zona = zona || undefined;
                this.gambarJam();
            },

            gambarJam() {
                try {
                    this.jam = new Intl.DateTimeFormat('id-ID', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: this.zona })
                        .format(new Date(Date.now() + this.selisihMs))
                        .replace(':', '.');
                } catch (e) {}
            },

            async sinkron() {
                if (Date.now() - this.sinkronTerakhir < JEDA_SINKRON_MS) {
                    return;
                }

                this.sinkronTerakhir = Date.now();
                this.gambarJam();
                const berangkat = Date.now();

                try {
                    const waktu = await this.$wire.tetapHidup();
                    this.aturJam(waktu.ms, waktu.zona, Date.now() - berangkat);
                } catch (e) {}

                this.fokus();
            },

            /**
             * Gives the focus back to the hidden field. The camera list
             * (data-kios-tetap-fokus) may keep it for TAHAN_FOKUS_MS while
             * someone is choosing, unless `paksa` (a camera was just chosen).
             */
            fokus(paksa = false) {
                const aktif = document.activeElement;

                if (! paksa && aktif?.closest?.('[data-kios-tetap-fokus]')) {
                    this.tertahanSejak ??= Date.now();

                    if (Date.now() - this.tertahanSejak < TAHAN_FOKUS_MS) {
                        return;
                    }
                }

                this.tertahanSejak = null;

                if (aktif !== this.$refs.kode) {
                    this.$refs.kode.focus();
                }
            },

            kirim() {
                const kode = this.kode.trim();
                this.kode = '';
                this.masukkan(kode);
                this.fokus();
            },

            /**
             * A reading from the keyboard field or the camera joins the queue.
             */
            masukkan(kode) {
                if (kode !== '' && this.antrean.length < MAKS_ANTREAN) {
                    this.antrean.push(kode);
                    this.proses();
                }
            },

            async proses() {
                if (this.sibuk) {
                    return;
                }

                this.sibuk = true;

                try {
                    while (this.antrean.length > 0) {
                        const kode = this.antrean.shift();
                        this.ulangi = false;
                        this.sembunyikan();

                        let jenis;

                        try {
                            jenis = await this.$wire.pindai(kode);
                        } catch (e) {
                            jenis = 'gagal';
                        }

                        if (jenis === null || jenis === undefined) {
                            continue;
                        }

                        this.galat = jenis === 'gagal' ? 'Tidak terhubung ke server. Ulangi scan.' : null;
                        this.bunyi(jenis === 'gagal' ? 'ditolak' : jenis);
                        this.tampil = true;
                        this.penghapus = setTimeout(() => this.tampil = false, TAMPIL_MS);

                        if (this.antrean.length > 0) {
                            await new Promise((selesai) => setTimeout(selesai, TAMPIL_MIN_MS));
                        }
                    }
                } finally {
                    this.sibuk = false;
                    this.fokus();
                }
            },

            sembunyikan() {
                clearTimeout(this.penghapus);
                this.tampil = false;
                this.galat = null;
            },

            bunyi(jenis) {
                const nada = NADA[jenis] ?? NADA.ditolak;

                try {
                    this.pemutar ??= new (window.AudioContext || window.webkitAudioContext)();

                    nada.frekuensi.forEach((frekuensi, urutan) => {
                        const osilator = this.pemutar.createOscillator();
                        const penguat = this.pemutar.createGain();
                        const mulai = this.pemutar.currentTime + urutan * 0.16;
                        osilator.type = nada.bentuk;
                        osilator.frequency.value = frekuensi;
                        penguat.gain.value = 0.2;
                        osilator.connect(penguat);
                        penguat.connect(this.pemutar.destination);
                        osilator.start(mulai);
                        osilator.stop(mulai + 0.14);
                    });
                } catch (e) {}
            },

            layarPenuh() {
                document.documentElement.requestFullscreen?.();
                this.fokus();
            },
        };
    };

    (() => {
        const muatUlang = () => {
            try {
                sessionStorage.setItem('kios-ulangi', '1');
            } catch (e) {}

            window.location.reload();
        };

        // Layer 1: the request interceptor. This script runs before
        // livewire.js, so it is installed on livewire:init; the other events
        // and the direct call are spare chances, guarded by `terpasang`.
        let terpasang = false;
        const pasang = () => {
            if (terpasang || ! window.Livewire?.interceptRequest) {
                return;
            }

            terpasang = true;
            document.documentElement.dataset.kiosSesi = 'aktif';
            window.Livewire.interceptRequest(({ onError }) => {
                onError(({ response, preventDefault }) => {
                    preventDefault();

                    if (response.status === 419) {
                        muatUlang();
                    }
                });
            });
        };

        pasang();
        document.addEventListener('livewire:init', pasang);
        document.addEventListener('livewire:initialized', pasang);
        document.addEventListener('alpine:init', pasang);
        document.addEventListener('DOMContentLoaded', pasang);

        // Layer 2: Livewire asks window.confirm() on an unhandled 419 or an
        // empty response; on the kiosk the answer is always to reload.
        const tanyaAsli = window.confirm.bind(window);
        window.confirm = (pertanyaan) => {
            if (typeof pertanyaan === 'string' && (pertanyaan.startsWith('This page has expired') || pertanyaan.startsWith('The server returned an empty response'))) {
                muatUlang();

                return false;
            }

            return tanyaAsli(pertanyaan);
        };

        // ...and an unhandled server error window (<dialog id="livewire-error">)
        // is closed as soon as it appears; the scan itself already shows the
        // "Tidak terhubung" card.
        new MutationObserver(() => {
            const jendela = document.getElementById('livewire-error');

            if (jendela) {
                jendela.close?.();
                jendela.remove();
                document.body.style.overflow = '';
            }
        }).observe(document.documentElement, { childList: true, subtree: true });
    })();
</script>
