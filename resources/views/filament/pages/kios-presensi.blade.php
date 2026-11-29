<div
    class="kios"
    wire:poll.300s="tetapHidup"
    x-data="{
        kode: '',
        tampil: false,
        sibuk: false,
        pemutar: null,
        penghapus: null,
        ulangi: false,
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
        async kirim() {
            const kode = this.kode.trim();
            this.kode = '';

            if (kode === '' || this.sibuk) {
                return;
            }

            this.sibuk = true;
            this.ulangi = false;

            try {
                const diterima = await $wire.pindai(kode);

                if (diterima !== null) {
                    this.bunyi(diterima);
                    this.tampil = true;
                    clearTimeout(this.penghapus);
                    this.penghapus = setTimeout(() => this.tampil = false, 6000);
                }
            } finally {
                this.sibuk = false;
                this.fokus();
            }
        },
        bunyi(diterima) {
            try {
                this.pemutar ??= new (window.AudioContext || window.webkitAudioContext)();
                const nada = diterima ? [880, 1320] : [220, 180, 220];

                nada.forEach((frekuensi, urutan) => {
                    const osilator = this.pemutar.createOscillator();
                    const penguat = this.pemutar.createGain();
                    const mulai = this.pemutar.currentTime + urutan * 0.16;
                    osilator.type = diterima ? 'sine' : 'square';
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
    }"
    x-init="mulai()"
>
    <style>
        .kios { position: fixed; inset: 0; display: flex; flex-direction: column; background: #0f172a; color: #f8fafc; font-family: inherit; }
        .kios-atas { display: flex; justify-content: space-between; align-items: center; padding: 1rem 1.5rem; font-size: 1.25rem; }
        .kios-atas button { background: #1e293b; color: #f8fafc; border: 1px solid #334155; border-radius: 0.5rem; padding: 0.4rem 0.9rem; font-size: 0.9rem; cursor: pointer; }
        .kios-tengah { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 1.5rem; text-align: center; padding: 1rem; }
        .kios-masukan { position: absolute; opacity: 0; width: 1px; height: 1px; }
        .kios-ajakan { font-size: 3rem; font-weight: 700; color: #94a3b8; }
        .kios-hasil { border-radius: 1.5rem; padding: 2rem 3rem; min-width: 60%; }
        .kios-hasil.diterima { background: #14532d; }
        .kios-hasil.ditolak { background: #7f1d1d; }
        .kios-foto { width: 12rem; height: 12rem; object-fit: cover; border-radius: 1rem; background: #1e293b; margin: 0 auto 1rem; }
        .kios-nama { font-size: 3.5rem; font-weight: 800; line-height: 1.1; }
        .kios-keterangan { font-size: 1.75rem; color: #cbd5e1; }
        .kios-status { font-size: 3rem; font-weight: 800; margin-top: 0.75rem; }
        .kios-pesan { font-size: 1.5rem; margin-top: 0.5rem; }
        .kios-jam { font-size: 1.5rem; color: #e2e8f0; }
    </style>

    <div class="kios-atas">
        <span>{{ filament()->getBrandName() }} · Kios Presensi</span>
        <span>
            <strong>{{ $jamServer }}</strong>
            <button type="button" x-on:click="layarPenuh()">Layar penuh</button>
            <form method="POST" action="{{ filament()->getLogoutUrl() }}" style="display:inline">
                @csrf
                <button type="submit">Keluar</button>
            </form>
        </span>
    </div>

    <div class="kios-tengah">
        <input
            x-ref="kode"
            x-model="kode"
            x-on:keydown.enter.prevent="kirim()"
            x-on:blur="setTimeout(() => fokus(), 50)"
            class="kios-masukan"
            type="text"
            autocomplete="off"
            autofocus
            aria-label="Kode kartu"
        />

        <div x-show="! tampil" class="kios-ajakan">
            <div>Tempelkan kartu atau pindai QR</div>
            <div x-show="ulangi" x-cloak class="kios-pesan">Sesi diperbarui. Ulangi scan.</div>
        </div>

        @if ($hasil !== null)
            <div x-show="tampil" x-cloak @class(['kios-hasil', 'diterima' => $hasil['diterima'], 'ditolak' => ! $hasil['diterima']])>
                @if ($hasil['foto'] !== null)
                    <img class="kios-foto" src="{{ $hasil['foto'] }}" alt="Foto {{ $hasil['nama'] }}" />
                @endif

                @if ($hasil['nama'] !== null)
                    <div class="kios-nama">{{ $hasil['nama'] }}</div>
                    <div class="kios-keterangan">{{ $hasil['keterangan'] }}</div>
                @endif

                <div class="kios-status">{{ $hasil['diterima'] ? $hasil['status'] : 'Ditolak' }}</div>

                @if (! $hasil['diterima'])
                    <div class="kios-pesan">{{ $hasil['pesan'] }}</div>
                @endif

                <div class="kios-jam">Pukul {{ $hasil['jam'] }}</div>
            </div>
        @endif
    </div>
</div>

@script
<script>
    // An expired page (419, for example after the laptop slept past the
    // session) reloads by itself; the "remember me" cookie signs the device
    // in again, and the page asks for the scan once more.
    Livewire.interceptRequest(({ onError }) => {
        onError(({ response, preventDefault }) => {
            if (response.status === 419) {
                preventDefault();

                try {
                    sessionStorage.setItem('kios-ulangi', '1');
                } catch (e) {}

                window.location.reload();
            }
        });
    });
</script>
@endscript
