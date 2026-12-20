{{--
    Logika browser kamera QR pada dialog Pinjam (Pinjam perorangan), di satu
    tempat: pembaca QR dan kamera bersama (filament/kamera-qr/skrip) ditambah
    komponen Alpine pinjamKamera. Dimuat pada halaman (bukan di dalam dialog),
    karena skrip yang datang lewat render ulang Livewire tidak dijalankan.
    Tidak diuji PHPUnit: diuji dengan docs/uji-manual-perpustakaan.md (bagian
    Kamera di Pinjam) dan otomatis di Edge headless dengan kamera palsu
    (scripts/uji-kamera-pinjam.ps1). Markup kameranya ada di pinjam-kamera.
--}}
@include('filament.kamera-qr.skrip', ['sekaliNavigasi' => true])

<style>
    .pinjam-kamera [x-cloak] { display: none !important; }
    .pinjam-kamera { display: flex; flex-direction: column; gap: 0.5rem; align-items: flex-start; }
    .pinjam-kamera .baris-kamera { display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: center; }
    .pinjam-kamera video { width: 100%; max-width: 24rem; max-height: 16rem; border-radius: 0.5rem; background: black; object-fit: cover; }
    .pinjam-kamera .galat-kamera { color: rgb(220 38 38); font-weight: 600; }
    .pinjam-kamera button.tombol-kamera, .pinjam-kamera select { border: 1px solid rgb(209 213 219); border-radius: 0.375rem; padding: 0.25rem 0.9rem; background: transparent; }
</style>

<script>
    /**
     * Komponen Alpine kamera pada dialog Pinjam
     * (x-data="pinjamKamera($el.dataset)"), dipasang pada elemen akar markup
     * pinjam-kamera dengan data-wasm (alamat pembaca QR di server ini) dan
     * data-kartu (jalur state Livewire kolom Kartu, misalnya
     * mountedActions.0.data.kartu).
     *
     * Kamera: window.kameraQr (pembaca ZXing-WASM yang sama dengan kios,
     * Daftar UID, dan Isi jurnal; satu tombol Nyalakan/Matikan kamera, daftar
     * kamera kalau lebih dari satu). Kamera selalu mulai mati, dan kunci
     * localStorage sendiri (pinjam-kamera) hanya dipakai untuk pilihan kamera.
     *
     * Hasil pindai MENGISI kolom Kartu yang sama dengan yang diketik atau
     * dipindai pembaca RFID (this.$wire.$set pada jalur kartu, tanpa kirim),
     * jadi validasi dan pencatatan tetap satu jalur lewat tombol Catat;
     * kamera tidak pernah mencatat sendiri. Kode berikutnya yang terbaca
     * menggantikan isi kolom. Kolom Kartu tetap bisa dipakai kapan saja,
     * dengan atau tanpa kamera (pembaca RFID dan pemindai QR USB tidak
     * bergantung pada kamera).
     *
     * Mati otomatis: kamera dimatikan (lampu padam, setiap track dihentikan)
     * saat halaman tersembunyi dan saat komponen dibongkar, yaitu ketika
     * dialog ditutup.
     */
    window.pinjamKamera = function (data) {
        const kamera = window.kameraQr({ wasm: data.wasm }, {
            kunci: 'pinjam-kamera',
            padaKode(kode) {
                this.isiKartu(kode);
            },
            setelahKontrol() {
                this.fokusKartu();
            },
        });
        let lepas = [];

        return {
            ...kamera,

            init() {
                const tersembunyi = () => {
                    if (document.hidden) {
                        this.matikanKamera();
                    }
                };

                document.addEventListener('visibilitychange', tersembunyi);
                lepas = [() => document.removeEventListener('visibilitychange', tersembunyi)];
            },

            destroy() {
                this.matikanKamera();
                lepas.forEach((lepaskan) => lepaskan());
                lepas = [];
            },

            fokusKartu() {
                document.querySelector(`[wire\\:model="${data.kartu}"]`)?.focus();
            },

            tombolKamera() {
                if (this.kamera.status === 'mati') {
                    this.nyalakanKamera();
                } else {
                    this.matikanKamera();
                }

                this.fokusKartu();
            },

            matikanKamera() {
                this.hentikanAliran();
                this.kamera.status = 'mati';
                this.kamera.pesan = null;
            },

            isiKartu(kode) {
                this.$wire.$set(data.kartu, kode, false);
                this.fokusKartu();
            },
        };
    };
</script>
