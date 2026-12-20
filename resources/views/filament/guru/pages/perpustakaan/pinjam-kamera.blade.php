{{--
    Markup kamera di dialog Pinjam, berdampingan dengan kolom Kartu. Logikanya
    ada di pinjam-skrip (window.pinjamKamera). data-kartu: jalur state
    Livewire kolom Kartu pada dialog ini.
--}}
<div
    class="pinjam-kamera"
    data-wasm="{{ asset('vendor/kios-qr/zxing-wasm-3.1.8.reader.wasm') }}"
    data-kartu="{{ $jalurKartu }}"
    x-data="pinjamKamera($el.dataset)"
>
    <div class="baris-kamera">
        <button type="button" class="tombol-kamera" x-on:click="tombolKamera()" x-text="kamera.status === 'mati' ? 'Nyalakan kamera' : 'Matikan kamera'">Nyalakan kamera</button>
        <select aria-label="Pilih kamera" x-show="kamera.perangkat.length > 1" x-cloak x-on:change="gantiKamera($event.target.value)">
            <template x-for="perangkat in kamera.perangkat" :key="perangkat.id">
                <option :value="perangkat.id" :selected="perangkat.id === kamera.dipilih" x-text="perangkat.label"></option>
            </template>
        </select>
    </div>
    <p class="galat-kamera" x-show="kamera.pesan" x-text="kamera.pesan" x-cloak></p>
    <div wire:ignore>
        <video x-ref="video" x-show="kamera.status === 'menyala' || kamera.status === 'memuat'" playsinline muted x-cloak></video>
    </div>
</div>
