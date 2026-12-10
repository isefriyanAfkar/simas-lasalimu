{{--
    Logika browser halaman Isi jurnal, di satu tempat: ringkasan kehadiran
    (jurnalKehadiran), serta draf lokal, kirim ulang, dan pindai kartu
    dengan kamera (jurnalGuru). Tidak diuji PHPUnit: diuji dengan
    docs/uji-manual-jurnal.md dan uji Edge headless. Sisi server (peserta,
    status awal, kunci draf, pindaiKartu, penyimpanan) ada di
    App\Filament\Guru\Pages\IsiJurnal. Kamera memakai window.kiosKamera
    dari filament/pages/kios-presensi/kamera.blade.php tanpa mengubahnya.
--}}
<script>
    /**
     * Komponen Alpine ringkasan kehadiran (x-data="jurnalKehadiran()") pada
     * bagian Kehadiran.
     *
     * Ringkasan "N hadir · M tidak" dihitung dari pilihan di layar, bukan
     * dari server: setiap select bertanda data-kehadiran dihitung, yang
     * nilainya "hadir" masuk hadir, sisanya (sakit, izin, dispensasi, tidak
     * hadir) masuk tidak. Dihitung saat komponen mulai (dari pilihan yang
     * dirender server, termasuk sesudah bagian ini muncul lagi), setiap
     * kali sebuah pilihan berubah (event change yang naik ke bagian ini),
     * dan saat jurnalGuru mengubah pilihan tanpa event change (draf
     * dipulihkan atau kartu dipindai: event jurnal-hitung-ulang di window).
     *
     * Pilihan kehadiran memakai wire:model tanpa .live, jadi tidak dikirim
     * per ketukan; Livewire mengirimnya bersama request berikutnya (simpan,
     * unggah foto, atau ganti status pertemuan).
     */
    window.jurnalKehadiran = function () {
        return {
            hadir: 0,
            tidak: 0,

            init() {
                this.hitung();
            },

            hitung() {
                const pilihan = Array.from(this.$root.querySelectorAll('select[data-kehadiran]'));

                this.hadir = pilihan.filter((satu) => satu.value === 'hadir').length;
                this.tidak = pilihan.length - this.hadir;
            },

            get ringkasan() {
                return `${this.hadir} hadir · ${this.tidak} tidak`;
            },
        };
    };

    /**
     * Komponen Alpine form Isi jurnal (x-data="jurnalGuru($el.dataset)"),
     * dengan data-draf (kunci draf dari IsiJurnal::kunciDraf), data-versi
     * (versi jurnal saat halaman dibuka, kosong kalau belum ada), dan
     * data-wasm (alamat pembaca QR di server ini).
     *
     * Draf lokal: setiap kali isian berubah (input, ditunda 400 ms, dan
     * change), status, alasan, keterangan alasan, materi, dan kehadiran
     * disimpan di localStorage dengan kunci data-draf, bersama versi dan
     * waktunya. Isian yang sama dengan isi dari server tidak disimpan
     * (drafnya dihapus). Foto tidak pernah ikut: berkasnya tidak bisa
     * disimpan di localStorage.
     *
     * Pemulihan: saat halaman dibuka, draf dengan versi yang SAMA dengan
     * data-versi dipasang ke isian ($wire.$set tanpa request), lalu satu
     * $refresh menggambar ulang halaman, dan pemberitahuan menyebut jam
     * draf itu dan meminta foto dipilih lagi. "Buang draf" menghapus draf
     * dan memuat ulang halaman dengan isi dari server. Draf dengan versi
     * lain (jurnalnya sudah disimpan sesudah draf dibuat, oleh guru ini atau
     * guru lain) dihapus tanpa dipasang. Draf dihapus juga saat simpan
     * berhasil (server mengalihkan ke Hari ini) dan saat umurnya lebih dari
     * SIMPAN_HARI hari (dibersihkan setiap halaman ini dibuka). Draf tidak
     * dihapus saat keluar akun; kuncinya memuat id pengguna, jadi guru lain
     * di perangkat yang sama tidak mendapatkannya.
     *
     * Kirim ulang: simpan yang gagal tanpa jawaban server (sambungan putus)
     * atau dengan galat HTTP menyimpan draf dan memunculkan pesan "Jurnal
     * belum terkirim" dengan tombol "Kirim ulang". Tidak pernah dikirim
     * ulang otomatis: saat sambungan kembali (event online) pesannya hanya
     * berganti menjadi ajakan menekan Kirim ulang. Foto yang sudah terunggah
     * ikut terkirim ulang; kalau halaman dimuat ulang, foto harus dipilih
     * lagi.
     *
     * Pindai kartu: kamera dari window.kiosKamera (pembaca ZXing-WASM yang
     * sama dengan kios, satu tombol Nyalakan/Matikan kamera), tanpa
     * pilihan tersimpan kios (localStorage kios-kamera tidak disentuh) dan
     * tanpa pilihan kamera: selalu kamera belakang. Kode yang terbaca
     * dikirim ke $wire.pindaiKartu; kalau server mengembalikan id siswa,
     * pilihan siswa itu menjadi Hadir, ringkasan dihitung ulang (event
     * jurnal-hitung-ulang), dan draf disimpan. Kartu yang ditolak tampil
     * sebagai notifikasi server. Kode yang sama tidak dikirim lagi selama
     * masih di depan kamera (aturan kios). Kiriman pindai yang gagal karena
     * sambungan menampilkan pesan di bagian kamera; pesan itu hilang saat
     * pindai berikutnya dikirim dan saat kamera dimatikan, dengan cara apa
     * pun. Kamera dimatikan saat halaman tersembunyi, saat status berganti dari Terlaksana, dan saat
     * komponen dibongkar (pindah halaman lewat wire:navigate). Pesan galat
     * kamera dari kios berakhir dengan kalimat kios tentang kartu dan
     * pemindai; di sini kalimat itu diganti TETAP.
     */
    window.jurnalGuru = function (data) {
        const SIMPAN_HARI = 3;
        const AWALAN = 'jurnal-draf:';
        const TETAP_KIOS = 'Kartu dan pemindai tetap bisa dipakai.';
        const TETAP = 'Kehadiran tetap bisa diubah lewat daftar siswa.';
        const PESAN = {
            gagal: 'Jurnal belum terkirim. Isian tetap tersimpan di perangkat ini. Periksa sambungan internet, lalu tekan Kirim ulang.',
            luring: 'Jurnal belum terkirim karena perangkat tidak tersambung ke internet. Isian tetap tersimpan di perangkat ini. Tekan Kirim ulang setelah sambungan kembali.',
            kembali: 'Sambungan internet kembali. Tekan Kirim ulang untuk mengirim jurnal.',
            pindai: 'Kartu belum terkirim. Periksa sambungan internet, lalu pindai lagi.',
        };

        const kamera = window.kiosKamera({ wasm: data.wasm });
        const kameraGagalKios = kamera.kameraGagal;
        let lepas = [];
        let awal = '';
        let memulihkan = false;

        const baca = (kunci) => {
            try {
                return JSON.parse(window.localStorage.getItem(kunci) ?? 'null');
            } catch (e) {
                return null;
            }
        };

        const tulis = (kunci, nilai) => {
            try {
                window.localStorage.setItem(kunci, JSON.stringify(nilai));
            } catch (e) {}
        };

        const hapus = (kunci) => {
            try {
                window.localStorage.removeItem(kunci);
            } catch (e) {}
        };

        const bersihkanDrafLama = () => {
            try {
                const batas = Date.now() - SIMPAN_HARI * 86400000;

                Object.keys(window.localStorage)
                    .filter((kunci) => kunci.startsWith(AWALAN))
                    .forEach((kunci) => {
                        const simpanan = baca(kunci);

                        if (typeof simpanan?.waktu !== 'number' || simpanan.waktu < batas) {
                            hapus(kunci);
                        }
                    });
            } catch (e) {}
        };

        return {
            ...kamera,
            draf: null,
            belumTerkirim: null,
            pesanPindai: null,

            init() {
                bersihkanDrafLama();
                awal = JSON.stringify(this.isian());
                this.pulihkanDraf();

                const putus = this.$wire.interceptRequest('simpan', ({ onSend, onRedirect, onFailure, onError }) => {
                    onSend(() => this.belumTerkirim = null);
                    onRedirect(() => hapus(data.draf));
                    onFailure(() => {
                        this.simpanDraf();
                        this.belumTerkirim = navigator.onLine === false ? PESAN.luring : PESAN.gagal;
                    });
                    onError(() => {
                        this.simpanDraf();
                        this.belumTerkirim = PESAN.gagal;
                    });
                });
                const putusPindai = this.$wire.interceptRequest('pindaiKartu', ({ onSend, onFailure }) => {
                    onSend(() => this.pesanPindai = null);
                    onFailure(() => this.pesanPindai = PESAN.pindai);
                });
                const diAwasi = this.$wire.$watch('status', (status) => {
                    if (status !== 'terlaksana') {
                        this.matikanKamera();
                    }
                });
                const tersambung = () => {
                    if (this.belumTerkirim !== null) {
                        this.belumTerkirim = PESAN.kembali;
                    }
                };
                const tersembunyi = () => {
                    if (document.hidden) {
                        this.matikanKamera();
                    }
                };

                window.addEventListener('online', tersambung);
                document.addEventListener('visibilitychange', tersembunyi);
                lepas = [putus, putusPindai, diAwasi, () => window.removeEventListener('online', tersambung), () => document.removeEventListener('visibilitychange', tersembunyi)];
            },

            destroy() {
                this.matikanKamera();
                lepas.forEach((lepaskan) => typeof lepaskan === 'function' && lepaskan());
                lepas = [];
            },

            isian() {
                const w = this.$wire;

                return {
                    status: w.status,
                    alasan: w.alasan,
                    keteranganAlasan: w.keteranganAlasan,
                    materi: w.materi,
                    kehadiran: { ...w.kehadiran },
                };
            },

            simpanDraf() {
                if (memulihkan) {
                    return;
                }

                const isian = this.isian();

                if (JSON.stringify(isian) === awal) {
                    hapus(data.draf);

                    return;
                }

                tulis(data.draf, { versi: data.versi, waktu: Date.now(), isian });
            },

            pulihkanDraf() {
                const simpanan = baca(data.draf);

                if (simpanan === null) {
                    return;
                }

                const isian = simpanan?.isian;

                if (simpanan?.versi !== data.versi || typeof isian !== 'object' || isian === null || JSON.stringify(isian) === awal) {
                    hapus(data.draf);

                    return;
                }

                memulihkan = true;

                ['status', 'alasan', 'keteranganAlasan', 'materi'].forEach((nama) => {
                    if (nama in isian) {
                        this.$wire.$set(nama, isian[nama], false);
                    }
                });

                Object.entries(isian.kehadiran ?? {}).forEach(([id, status]) => {
                    if (id in this.$wire.kehadiran) {
                        this.$wire.$set(`kehadiran.${id}`, status, false);
                    }
                });

                const pukul = new Date(simpanan.waktu).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
                this.draf = `Isian yang belum terkirim dipulihkan dari perangkat ini (pukul ${pukul}). Foto tidak ikut tersimpan; pilih foto lagi.`;

                Promise.resolve(this.$wire.$refresh()).catch(() => {}).finally(() => {
                    memulihkan = false;
                    window.dispatchEvent(new CustomEvent('jurnal-hitung-ulang'));
                });
            },

            buangDraf() {
                hapus(data.draf);
                window.location.reload();
            },

            kirimUlang() {
                this.belumTerkirim = null;
                this.$wire.simpan();
            },

            fokus() {},

            tombolKamera() {
                if (this.kamera.status === 'mati') {
                    this.pesanPindai = null;
                    this.nyalakanKamera();
                } else {
                    this.matikanKamera();
                }
            },

            matikanKamera() {
                this.hentikanAliran();
                this.kamera.status = 'mati';
                this.kamera.pesan = null;
                this.pesanPindai = null;
            },

            kameraGagal(pesan, nomor) {
                return kameraGagalKios.call(this, String(pesan).replace(TETAP_KIOS, TETAP), nomor);
            },

            async masukkan(kode) {
                let id = null;

                try {
                    id = await this.$wire.pindaiKartu(kode);
                } catch (e) {
                    return;
                }

                if (typeof id !== 'number') {
                    return;
                }

                const pilihan = this.$root.querySelector(`select[data-kehadiran][data-siswa="${id}"]`);

                if (pilihan) {
                    pilihan.value = 'hadir';
                }

                window.dispatchEvent(new CustomEvent('jurnal-hitung-ulang'));
                this.simpanDraf();
            },
        };
    };
</script>
