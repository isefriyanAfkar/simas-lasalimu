{{--
    Logika browser halaman Daftar UID, di satu tempat: kamera pemindai QR
    stiker siswa dan fokus kolom bacaan (daftarUid). Tidak diuji PHPUnit:
    diuji dengan docs/uji-manual-daftar-uid.md (bagian Kamera) dan otomatis
    di Edge headless dengan kamera palsu (scripts/uji-kamera-daftar-uid.ps1).
    Sisi server (pilihan siswa, penolakan, event fokus-bacaan) ada di
    App\Filament\Pages\DaftarUid::pindaiKamera. Kamera memakai window.kameraQr
    dari filament/kamera-qr/skrip.blade.php, bersama kios dan Isi jurnal.
--}}
<script>
    /**
     * Komponen Alpine halaman Daftar UID (x-data="daftarUid($el.dataset)"),
     * dipasang pada elemen akar halaman dengan data-wasm (alamat pembaca QR
     * di server ini). Markup kamera (tombol, daftar kamera, pesan, video)
     * hanya dirender server di tab Siswa sesudah rombel dipilih; kolom
     * bacaan (id kolom-bacaan) ada di semua tab.
     *
     * Kamera: window.kameraQr (pembaca ZXing-WASM yang sama dengan kios, satu
     * tombol Nyalakan/Matikan kamera, daftar kamera kalau lebih dari satu).
     * Kamera selalu mulai mati; pilihan nyala tidak dipulihkan saat halaman
     * dibuka, karena kamera hanya berarti sesudah rombel dipilih. Kunci
     * localStorage sendiri, daftar-uid-kamera, hanya dipakai untuk menulis
     * pilihan kamera; kunci kios dan Isi jurnal tidak tersentuh. Tanpa pilihan
     * kamera, yang diminta kamera belakang kalau ada.
     *
     * Kode yang terbaca kamera dikirim ke $wire.pindaiKamera(kode). Server
     * hanya memakai kode berbentuk QR stiker siswa: memilih siswa dan
     * menampilkannya besar, sama dengan QR yang ditempel di kolom bacaan,
     * termasuk penolakan siswa rombel lain. Kode lain (misalnya barcode
     * angka) ditolak server dengan galat di kolom bacaan dan tidak pernah
     * menjadi UID. Kode yang sama tidak dikirim lagi selama masih di depan
     * kamera (aturan bersama kameraQr: dibaca lagi sesudah hilang 3 detik dan
     * lewat 10 detik). Kiriman yang gagal karena sambungan menampilkan pesan
     * di bagian kamera (pesanKirim); pesan itu hilang saat kode berikutnya
     * dikirim dan saat kamera dimatikan, dengan cara apa pun.
     *
     * Fokus: kolom bacaan mendapat fokus kembali, supaya kartu RFID langsung
     * bisa ditempel (pembaca USB mengetik ke kolom yang terfokus):
     * - saat event browser fokus-bacaan (dikirim server sesudah memilih siswa,
     *   menyimpan UID, galat, batal, dan lanjut), ditunda satu putaran supaya
     *   dijalankan sesudah halaman digambar ulang;
     * - sesudah tombol kamera ditekan, dan sesudah kamera lain dipilih.
     * Kalau kolom bacaan tidak ada di halaman (belum ada rombel), tidak
     * terjadi apa-apa.
     *
     * Mati otomatis: kamera dimatikan (lampu kamera padam, setiap track
     * dihentikan) saat halaman tersembunyi (document.hidden), saat tab diganti
     * dari Siswa, saat rombel dikosongkan (markup kamera hilang), dan saat
     * komponen dibongkar (pindah halaman lewat wire:navigate). Sesudah halaman
     * terlihat lagi kamera tetap mati sampai tombolnya ditekan.
     *
     * Tanpa kamera: bukan alamat https, izin ditolak, tidak ada kamera,
     * kamera dipakai aplikasi lain, atau pembaca QR gagal dimuat tampil
     * sebagai pesan di bagian kamera (kamera.pesan), dengan kalimat penutup
     * bahwa kolom bacaan dan pencarian tetap bisa dipakai. Kolom bacaan dan
     * pencarian tidak pernah bergantung pada kamera.
     */
    window.daftarUid = function (data) {
        const KOLOM_BACAAN = 'kolom-bacaan';
        const TETAP_KIOS = 'Kartu dan pemindai tetap bisa dipakai.';
        const TETAP = 'Kolom bacaan dan pencarian tetap bisa dipakai.';
        const PESAN = {
            kirim: 'Kode QR belum terkirim. Periksa sambungan internet, lalu pindai lagi.',
        };

        const kamera = window.kameraQr({ wasm: data.wasm }, {
            kunci: 'daftar-uid-kamera',
            padaKode(kode) {
                this.masukkan(kode);
            },
            setelahKontrol() {
                this.fokusKolom();
            },
        });
        const kameraGagalBersama = kamera.kameraGagal;
        let lepas = [];

        return {
            ...kamera,
            pesanKirim: null,

            init() {
                const putusKirim = this.$wire.interceptRequest('pindaiKamera', ({ onSend, onFailure }) => {
                    onSend(() => this.pesanKirim = null);
                    onFailure(() => this.pesanKirim = PESAN.kirim);
                });
                const awasMode = this.$wire.$watch('mode', (mode) => {
                    if (mode !== 'siswa') {
                        this.matikanKamera();
                    }
                });
                const awasRombel = this.$wire.$watch('rombelId', (rombel) => {
                    if (! rombel) {
                        this.matikanKamera();
                    }
                });
                const fokusDiminta = () => setTimeout(() => this.fokusKolom(), 0);
                const tersembunyi = () => {
                    if (document.hidden) {
                        this.matikanKamera();
                    }
                };

                window.addEventListener('fokus-bacaan', fokusDiminta);
                document.addEventListener('visibilitychange', tersembunyi);
                lepas = [
                    putusKirim,
                    awasMode,
                    awasRombel,
                    () => window.removeEventListener('fokus-bacaan', fokusDiminta),
                    () => document.removeEventListener('visibilitychange', tersembunyi),
                ];
            },

            destroy() {
                this.matikanKamera();
                lepas.forEach((lepaskan) => typeof lepaskan === 'function' && lepaskan());
                lepas = [];
            },

            fokusKolom() {
                document.getElementById(KOLOM_BACAAN)?.focus();
            },

            tombolKamera() {
                if (this.kamera.status === 'mati') {
                    this.pesanKirim = null;
                    this.nyalakanKamera();
                } else {
                    this.matikanKamera();
                }

                this.fokusKolom();
            },

            matikanKamera() {
                this.hentikanAliran();
                this.kamera.status = 'mati';
                this.kamera.pesan = null;
                this.pesanKirim = null;
            },

            kameraGagal(pesan, nomor) {
                return kameraGagalBersama.call(this, String(pesan).replace(TETAP_KIOS, TETAP), nomor);
            },

            async masukkan(kode) {
                try {
                    await this.$wire.pindaiKamera(kode);
                } catch (e) {}
            },
        };
    };
</script>
