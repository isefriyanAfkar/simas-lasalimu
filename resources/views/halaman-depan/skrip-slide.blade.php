{{--
    Kendali slide. Hanya dimuat bila slide lebih dari satu. Tanpa JavaScript
    kendalinya tetap tersembunyi dan slide digeser sendiri.

    Perilaku:
    - berpindah sendiri tiap 7 detik;
    - berhenti selama tombol Jeda aktif, kursor atau fokus papan ketik ada di
      dalam slide, jari menyentuhnya, atau halaman tidak terlihat;
    - bila perangkat meminta gerakan dikurangi: tidak berputar sendiri, tombol
      Jeda tidak tampil, dan perpindahan tanpa animasi;
    - sesudah digeser dengan jari, titik mengikuti slide yang terlihat.
--}}
<script>
    (function () {
        var hero = document.querySelector('.hero');
        var deretan = hero.querySelector('.deretan');
        var kendali = hero.querySelector('.kendali');
        var titik = kendali.querySelectorAll('.titik');
        var tombolJeda = kendali.querySelector('.jeda');
        var gerakDikurangi = window.matchMedia('(prefers-reduced-motion: reduce)');
        var jumlah = deretan.children.length;
        var aktif = 0;
        var dijeda = false;
        var disorot = false;
        var difokus = false;
        var disentuh = false;
        var putaran = null;
        var tunda = null;

        function tandai() {
            titik.forEach(function (satu, nomor) {
                if (nomor === aktif) {
                    satu.setAttribute('aria-current', 'true');
                } else {
                    satu.removeAttribute('aria-current');
                }
            });
        }

        function aturPutaran() {
            clearInterval(putaran);
            putaran = null;
            tombolJeda.hidden = gerakDikurangi.matches;

            if (! gerakDikurangi.matches && ! dijeda && ! disorot && ! difokus && ! disentuh && ! document.hidden) {
                putaran = setInterval(function () { ke(aktif + 1); }, 7000);
            }
        }

        function ke(nomor) {
            aktif = (nomor + jumlah) % jumlah;
            deretan.scrollTo({ left: aktif * deretan.clientWidth, behavior: gerakDikurangi.matches ? 'auto' : 'smooth' });
            tandai();
        }

        kendali.querySelectorAll('[data-arah]').forEach(function (tombol) {
            tombol.addEventListener('click', function () {
                ke(aktif + Number(tombol.dataset.arah));
                aturPutaran();
            });
        });

        titik.forEach(function (satu, nomor) {
            satu.addEventListener('click', function () {
                ke(nomor);
                aturPutaran();
            });
        });

        tombolJeda.addEventListener('click', function () {
            dijeda = ! dijeda;
            tombolJeda.textContent = dijeda ? 'Putar' : 'Jeda';
            aturPutaran();
        });

        // Baru dibaca sesudah geseran berhenti, supaya titik tidak mundur di tengah animasi.
        deretan.addEventListener('scroll', function () {
            clearTimeout(tunda);
            tunda = setTimeout(function () {
                aktif = Math.round(deretan.scrollLeft / deretan.clientWidth);
                tandai();
            }, 120);
        }, { passive: true });

        hero.addEventListener('pointerenter', function (peristiwa) {
            disorot = peristiwa.pointerType === 'mouse';
            aturPutaran();
        });
        hero.addEventListener('pointerleave', function () {
            disorot = false;
            aturPutaran();
        });
        hero.addEventListener('focusin', function (peristiwa) {
            difokus = difokus || peristiwa.target.matches(':focus-visible');
            aturPutaran();
        });
        hero.addEventListener('focusout', function (peristiwa) {
            if (! hero.contains(peristiwa.relatedTarget)) {
                difokus = false;
                aturPutaran();
            }
        });
        hero.addEventListener('touchstart', function () {
            disentuh = true;
            aturPutaran();
        }, { passive: true });
        ['touchend', 'touchcancel'].forEach(function (nama) {
            hero.addEventListener(nama, function () {
                disentuh = false;
                aturPutaran();
            }, { passive: true });
        });

        document.addEventListener('visibilitychange', aturPutaran);
        gerakDikurangi.addEventListener('change', aturPutaran);
        window.addEventListener('resize', function () {
            deretan.scrollTo({ left: aktif * deretan.clientWidth, behavior: 'auto' });
        });

        kendali.hidden = false;
        hero.classList.add('berkendali');
        aturPutaran();
    })();
</script>
