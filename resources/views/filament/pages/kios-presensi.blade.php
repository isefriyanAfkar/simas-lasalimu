<div
    class="kios"
    wire:poll.300s.keep-alive="tetapHidup"
    data-kios-wasm="{{ asset('vendor/kios-qr/zxing-wasm-3.1.8.reader.wasm') }}"
    x-data="kiosPresensi({ wasm: $el.dataset.kiosWasm })"
    x-init="mulai()"
>
    {{-- QR reader for the camera, served by this server (public/vendor/kios-qr/README.md). --}}
    <script src="{{ asset('vendor/kios-qr/barcode-detector-3.2.5.ponyfill.iife.js') }}"></script>
    @include('filament.pages.kios-presensi.kamera')
    @include('filament.pages.kios-presensi.skrip')

    <style>
        .kios { position: fixed; inset: 0; display: flex; flex-direction: column; background: #0f172a; color: #f8fafc; font-family: inherit; overflow-y: auto; }
        .kios-atas { display: flex; flex-wrap: wrap; gap: 0.5rem; justify-content: space-between; align-items: center; padding: 1rem 1.5rem; font-size: 1.25rem; }
        .kios-atas-kanan { display: flex; flex-wrap: wrap; gap: 0.5rem; align-items: center; }
        .kios-atas button, .kios-atas select { background: #1e293b; color: #f8fafc; border: 1px solid #334155; border-radius: 0.5rem; padding: 0.4rem 0.9rem; font-size: 0.9rem; cursor: pointer; }
        .kios-tengah { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 1.5rem; text-align: center; padding: 1rem; }
        .kios-masukan { position: absolute; opacity: 0; width: 1px; height: 1px; }
        .kios-ajakan { font-size: 3rem; font-weight: 700; color: #94a3b8; }
        .kios-hasil { border-radius: 1.5rem; padding: 2rem 3rem; min-width: 60%; }
        .kios-hasil.diterima { background: #14532d; }
        .kios-hasil.ganda { background: #1e3a8a; }
        .kios-hasil.ditolak { background: #7f1d1d; }
        .kios-foto { width: 12rem; height: 12rem; object-fit: cover; border-radius: 1rem; background: #1e293b; margin: 0 auto 1rem; }
        .kios-nama { font-size: 3.5rem; font-weight: 800; line-height: 1.1; }
        .kios-keterangan { font-size: 1.75rem; color: #cbd5e1; }
        .kios-status { font-size: 3rem; font-weight: 800; margin-top: 0.75rem; }
        .kios-pesan { font-size: 1.5rem; margin-top: 0.5rem; }
        .kios-jam { font-size: 1.5rem; color: #e2e8f0; }
        .kios-kamera { display: flex; flex-direction: column; align-items: center; gap: 0.5rem; }
        .kios-kamera video { width: 20rem; max-width: 100%; aspect-ratio: 4 / 3; object-fit: cover; border-radius: 1rem; background: #1e293b; }
        .kios-kamera-pesan { max-width: 36rem; font-size: 1.1rem; color: #fde68a; background: #422006; border-radius: 0.75rem; padding: 0.75rem 1rem; }
        .kios-petunjuk { padding: 0.75rem 1.5rem 1rem; text-align: center; font-size: 1rem; color: #94a3b8; }

        /* A phone held upright. */
        @media (max-width: 640px) {
            .kios-atas { padding: 0.75rem 1rem; font-size: 1rem; }
            .kios-tengah { justify-content: flex-start; gap: 1rem; padding: 0.75rem; }
            .kios-ajakan { font-size: 1.75rem; }
            .kios-hasil { min-width: 0; width: 100%; padding: 1.25rem; border-radius: 1rem; }
            .kios-foto { width: 8rem; height: 8rem; }
            .kios-nama { font-size: 2rem; }
            .kios-keterangan { font-size: 1.25rem; }
            .kios-status { font-size: 2rem; }
            .kios-pesan { font-size: 1.15rem; }
            .kios-jam { font-size: 1.15rem; }
            .kios-kamera video { width: 100%; }
        }
    </style>

    <div class="kios-atas">
        <span>{{ filament()->getBrandName() }} · Kios Presensi</span>
        <span class="kios-atas-kanan">
            <strong class="kios-jam-atas" wire:ignore x-text="jam">{{ $jamServer }}</strong>
            <button
                type="button"
                class="kios-tombol-kamera"
                x-on:click="tombolKamera()"
                x-text="kamera.status === 'menyala' || kamera.status === 'memuat' ? 'Matikan kamera' : 'Nyalakan kamera'"
            >Nyalakan kamera</button>
            <select
                data-kios-tetap-fokus
                class="kios-pilih-kamera"
                aria-label="Pilih kamera"
                x-show="kamera.perangkat.length > 1"
                x-cloak
                x-on:change="gantiKamera($event.target.value)"
            >
                <template x-for="perangkat in kamera.perangkat" :key="perangkat.id">
                    <option :value="perangkat.id" :selected="perangkat.id === kamera.dipilih" x-text="perangkat.label"></option>
                </template>
            </select>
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

        <div class="kios-kamera" wire:ignore x-show="kamera.status !== 'mati'" x-cloak>
            <video x-ref="video" x-show="kamera.status === 'menyala'" muted playsinline></video>
            <div x-show="kamera.status === 'memuat'" class="kios-pesan">Menyiapkan kamera…</div>
            <div x-show="kamera.pesan" class="kios-kamera-pesan" x-text="kamera.pesan"></div>
        </div>

        <div x-show="! tampil && ! sibuk" class="kios-ajakan">
            <div>Tempelkan kartu atau pindai QR</div>
            <div x-show="ulangi" x-cloak class="kios-pesan">Sesi diperbarui. Ulangi scan.</div>
        </div>

        <div x-show="sibuk && ! tampil" x-cloak class="kios-ajakan">Memproses…</div>

        <div x-show="tampil && galat" x-cloak class="kios-hasil ditolak">
            <div class="kios-status">Gagal</div>
            <div class="kios-pesan" x-text="galat"></div>
        </div>

        @if ($hasil !== null)
            <div x-show="tampil && ! galat" x-cloak @class(['kios-hasil', 'diterima' => $hasil['diterima'] && $hasil['hasil'] !== 'ganda', 'ganda' => $hasil['hasil'] === 'ganda', 'ditolak' => ! $hasil['diterima']])>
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

    <div class="kios-petunjuk">Kartu ketinggalan? Catat lewat Presensi Harian dengan akun Anda.</div>
</div>
