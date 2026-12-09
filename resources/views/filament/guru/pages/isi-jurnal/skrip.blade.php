{{--
    Logika browser halaman Isi jurnal, di satu tempat. Tidak diuji PHPUnit:
    diuji dengan docs/uji-manual-jurnal.md dan uji Edge headless. Sisi
    server (peserta, status awal, penyimpanan) ada di
    App\Filament\Guru\Pages\IsiJurnal.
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
     * dirender server, termasuk sesudah bagian ini muncul lagi) dan setiap
     * kali sebuah pilihan berubah (event change yang naik ke bagian ini).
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
</script>
