{{--
    Logika browser hitung mundur penolakan masuk (window.hitungMundurMasuk),
    di satu tempat. Dipakai halaman login panel admin dan panel guru (satu
    kelas App\Filament\Pages\Auth\Login) lewat login/hitung-mundur.blade.php.
    Tidak diuji PHPUnit: diuji dengan docs/uji-manual-pembatas-masuk.md dan
    scripts/uji-hitung-mundur-masuk.ps1 (Edge headless). File ini tidak
    boleh berisi sintaks Blade selain komentar ini, karena skrip uji
    memuatnya apa adanya.
--}}
<script>
    /**
     * Komponen Alpine hitung mundur penolakan masuk
     * (x-data="hitungMundurMasuk($el.dataset)"), dengan data-sisa-detik
     * (sisa detik dari server, RateLimiter::availableIn, kosong kalau
     * percobaan terakhir tidak ditolak) dan data-nama-pengguna (nama
     * pengguna yang ditolak, sudah dinormalisasi server: huruf kecil, tanpa
     * spasi tepi).
     *
     * Elemen komponen dirender ulang dengan wire:key baru setiap kali server
     * menjawab, jadi setiap jawaban memulai komponen baru dari angka server;
     * komponen lama dibersihkan (destroy) tanpa menyentuh tombol.
     *
     * Saat dimulai dengan sisa detik lebih dari 0:
     * - batas waktunya dihitung dari jam browser (sekarang + sisa detik),
     *   dan sisa detik dihitung ulang dari batas itu setiap 250 ms, jadi
     *   tidak melenceng walau tab sempat tidak terlihat;
     * - selama sisa detik lebih dari 0 DAN isi kolom nama pengguna
     *   (dinormalisasi sama seperti server) sama dengan nama yang ditolak,
     *   tombol Masuk mati (disabled) dan pesan galat kolom nama pengguna
     *   berbunyi "Terlalu banyak percobaan masuk. Coba lagi dalam N detik."
     *   dengan N yang turun;
     * - begitu isi kolom nama pengguna diubah menjadi nama lain, tombol
     *   langsung aktif dan pesan disembunyikan, supaya guru lain di
     *   perangkat yang sama tidak terhalang; kalau diubah kembali ke nama
     *   yang ditolak selagi waktunya belum habis, tombol mati lagi dan
     *   pesan tampil lagi dengan sisa detik saat itu;
     * - saat sisa detik habis, pesan disembunyikan dan tombol aktif.
     * Saat dimulai tanpa sisa detik, tombol diaktifkan dan pesan galat lain
     * (mis. kata sandi salah) dibiarkan.
     *
     * Rem per IP juga memakai nama pengguna yang dikirim: guru lain di IP
     * yang sama akan ditolak server lagi, dan hitung mundurnya mulai dari
     * angka server untuk nama itu.
     *
     * Elemen yang dipakai (markup Filament): form#form, kolom
     * #form.username, galat #form.username-error, dan tombol
     * button[type=submit] di dalam form itu. Kalau salah satunya tidak ada,
     * bagian itu dilewati tanpa galat.
     */
    window.hitungMundurMasuk = function (data) {
        const POLA_PESAN = (detik) => `Terlalu banyak percobaan masuk. Coba lagi dalam ${detik} detik.`;
        const normalisasi = (nama) => String(nama ?? '').trim().toLowerCase();

        return {
            batasWaktu: 0,
            namaTerkunci: normalisasi(data.namaPengguna),
            jeda: null,
            dengarKolom: null,

            init() {
                const sisaDetik = parseInt(data.sisaDetik ?? '', 10);

                if (!(sisaDetik > 0)) {
                    this.aturTombol(false);

                    return;
                }

                this.batasWaktu = Date.now() + sisaDetik * 1000;
                this.dengarKolom = () => this.perbarui();
                this.kolom()?.addEventListener('input', this.dengarKolom);
                this.jeda = setInterval(() => this.perbarui(), 250);
                this.perbarui();
            },

            destroy() {
                clearInterval(this.jeda);

                if (this.dengarKolom) {
                    this.kolom()?.removeEventListener('input', this.dengarKolom);
                }
            },

            form() {
                return document.getElementById('form');
            },

            kolom() {
                return document.getElementById('form.username');
            },

            sisaDetik() {
                return Math.max(0, Math.ceil((this.batasWaktu - Date.now()) / 1000));
            },

            perbarui() {
                const sisa = this.sisaDetik();
                const terkunci = sisa > 0 && normalisasi(this.kolom()?.value) === this.namaTerkunci;
                const pesan = document.getElementById('form.username-error');

                this.aturTombol(terkunci);

                if (pesan) {
                    pesan.hidden = !terkunci;

                    if (terkunci) {
                        pesan.textContent = POLA_PESAN(sisa);
                    }
                }

                if (sisa === 0) {
                    clearInterval(this.jeda);
                }
            },

            aturTombol(mati) {
                const tombol = this.form()?.querySelector('button[type="submit"]');

                if (tombol) {
                    tombol.disabled = mati;
                }
            },
        };
    };
</script>
