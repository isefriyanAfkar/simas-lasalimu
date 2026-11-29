{{--
    The kiosk's browser logic, in one place. Not covered by PHPUnit: tested by
    hand with docs/uji-manual-kios.md. The server side (what a scan records
    and which kind of result it answers) is in App\Filament\Pages\KiosPresensi.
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
     * Errors: the Livewire error window never covers the kiosk.
     * - 419 (page expired, for example after the laptop slept past the
     *   session): the page reloads by itself, the "remember me" cookie signs
     *   the device in again, and the page asks for the scan once more
     * - any other server error, or no connection: the screen shows
     *   "Tidak terhubung ke server. Ulangi scan." with the refusal tone, and
     *   the next reading in the queue is sent as usual
     *
     * Focus: the hidden field takes the focus back every second, after it
     * loses it, and after every scan, so the reader always types into it.
     */
    window.kiosPresensi = function () {
        const MAKS_ANTREAN = 20;
        const TAMPIL_MS = 6000;
        const TAMPIL_MIN_MS = 1500;
        const NADA = {
            diterima: { frekuensi: [880, 1320], bentuk: 'sine' },
            ganda: { frekuensi: [660], bentuk: 'sine' },
            ditolak: { frekuensi: [220, 180, 220], bentuk: 'square' },
        };

        return {
            kode: '',
            antrean: [],
            sibuk: false,
            tampil: false,
            galat: null,
            ulangi: false,
            pemutar: null,
            penghapus: null,

            mulai() {
                try {
                    this.ulangi = sessionStorage.getItem('kios-ulangi') === '1';
                    sessionStorage.removeItem('kios-ulangi');
                } catch (e) {}

                this.fokus();
                setInterval(() => this.fokus(), 1000);
            },

            fokus() {
                if (document.activeElement !== this.$refs.kode) {
                    this.$refs.kode.focus();
                }
            },

            kirim() {
                const kode = this.kode.trim();
                this.kode = '';

                if (kode !== '' && this.antrean.length < MAKS_ANTREAN) {
                    this.antrean.push(kode);
                    this.proses();
                }

                this.fokus();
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
        let terpasang = false;

        const pasang = () => {
            if (terpasang || ! window.Livewire?.interceptRequest) {
                return;
            }

            terpasang = true;
            window.Livewire.interceptRequest(({ onError }) => {
                onError(({ response, preventDefault }) => {
                    preventDefault();

                    if (response.status === 419) {
                        try {
                            sessionStorage.setItem('kios-ulangi', '1');
                        } catch (e) {}

                        window.location.reload();
                    }
                });
            });
        };

        pasang();
        document.addEventListener('livewire:init', pasang);
    })();
</script>
