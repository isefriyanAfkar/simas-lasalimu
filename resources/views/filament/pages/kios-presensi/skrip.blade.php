{{--
    Logika browser kios, di satu tempat. Tidak tercakup PHPUnit: diuji dengan
    tangan lewat docs/uji-manual-kios.md (bagian kamera juga otomatis lewat
    scripts/uji-kamera-kios.ps1). Sisi server (apa yang dicatat sebuah scan,
    jenis hasil yang dijawab, waktu server untuk jam) ada di
    App\Filament\Pages\KiosPresensi.
--}}
<script>
    /**
     * Komponen Alpine kios gerbang (x-data="kiosPresensi()").
     *
     * Antrean: pembaca kartu atau pemindai QR mengetikkan kode ke kolom
     * tersembunyi yang selalu berfokus, lalu menekan Enter. Setiap bacaan
     * masuk ke antrean dan dikirim ke $wire.pindai() satu per satu, yang
     * terlama dulu, sehingga kartu yang ditempelkan selagi scan sebelumnya
     * masih di jalan tidak pernah hilang. Paling banyak MAKS_ANTREAN bacaan
     * menunggu; selebihnya diabaikan (pembaca yang macet mengirim).
     *
     * Hasil lama disembunyikan: begitu sebuah bacaan dikirim, kartu hasil
     * sebelumnya disembunyikan dan "Memproses…" tampil, supaya orang
     * berikutnya tidak mengira kartu orang sebelumnya adalah miliknya. Hasil
     * baru tampil selama TAMPIL_MS, atau sampai bacaan berikutnya di antrean
     * dikirim, tetapi sekurang-kurangnya TAMPIL_MIN_MS, sehingga setiap orang
     * di antrean yang cepat tetap sempat melihat hasilnya.
     *
     * Nada per jenis hasil (jawaban pindai()):
     * - diterima (kedatangan atau kepulangan tercatat): dua nada tinggi naik
     * - ganda (sudah tercatat, tidak ada yang berubah): satu nada sedang
     * - ditolak, dan permintaan yang gagal: tiga dengung rendah
     *
     * Jam: waktu yang tampil adalah waktu server (waktuServerMs, dari
     * tetapHidup()) ditambah waktu yang berlalu di perangkat sejak itu,
     * digambar tiap detik dalam zona waktu sekolah. Jam tidak pernah menghitung
     * detik sendiri, jadi pewaktu yang tertahan selagi jendela tersembunyi
     * tidak bisa membuatnya salah; jam dan zona waktu perangkat sendiri tidak
     * berpengaruh. Saat halaman terlihat lagi (visibilitychange, focus) kios
     * langsung bertanya ke server (tetapHidup), yang sekaligus memperbarui
     * sesi atau, kalau sesi sudah hilang, memuat ulang halaman (lihat Galat)
     * sebelum ada yang melakukan scan.
     *
     * Galat: jendela galat Livewire tidak pernah menutupi kios.
     * - 419 (halaman kedaluwarsa, misalnya sesudah laptop tidur melewati
     *   masa sesi di HTTP biasa): halaman memuat ulang sendiri, cookie
     *   "ingat saya" memasukkan perangkat lagi, dan halaman meminta scan
     *   diulang
     * - galat server lain, atau tanpa koneksi: layar menampilkan "Tidak
     *   terhubung ke server. Ulangi scan." dengan nada tolak, dan bacaan
     *   berikutnya di antrean dikirim seperti biasa
     * Dua lapis, supaya interseptor yang terlewat tidak bisa mengembalikan
     * jendela itu: interseptor permintaan Livewire (preventDefault), dan
     * cadangan yang menjawab pertanyaan Livewire "This page has expired" /
     * respons kosong dengan memuat ulang, serta menutup jendela galat yang
     * masih muncul. Saat interseptor terpasang, <html data-kios-sesi="aktif">
     * diberi nilai, untuk diperiksa di konsol browser saat uji manual.
     *
     * Fokus: kolom tersembunyi mengambil fokus kembali tiap detik, sesudah
     * kehilangannya, dan sesudah setiap scan, sehingga pembaca selalu
     * mengetik ke kolom itu. Daftar kamera (data-kios-tetap-fokus) boleh
     * menahan fokus selagi seseorang memilih, paling lama TAHAN_FOKUS_MS
     * (10 detik); sesudah kamera dipilih fokus kembali seketika. Kartu yang
     * dibaca selagi daftar memegang fokus hilang, jadi pilih kamera saat tidak
     * ada antrean. Kolom itu tidak meminta keyboard layar (inputmode="none").
     *
     * Kamera: bagian kamera bersama (filament/kamera-qr/skrip.blade.php,
     * window.kameraQr) digabung ke komponen ini; kios menyerahkan kode yang
     * terbaca kamera ke antrean yang sama lewat masukkan() (opsi padaKode),
     * memakai x-ref="video", menyimpan pilihan di localStorage "kios-kamera",
     * dan mengembalikan fokus ke kolom kartu lewat fokus() (opsi
     * setelahKontrol).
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
            ...(window.kameraQr ? window.kameraQr(sumber, {
                kunci: 'kios-kamera',
                padaKode(kode) {
                    this.masukkan(kode);
                },
                setelahKontrol(paksa) {
                    this.fokus(paksa);
                },
            }) : {}),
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
