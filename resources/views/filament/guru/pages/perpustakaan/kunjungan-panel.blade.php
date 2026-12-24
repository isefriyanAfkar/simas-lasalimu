{{--
    Panel Kunjungan di meja petugas: pilihan tujuan (tetap terpilih), kolom
    kartu, pencarian nama, dan hasil tap terakhir dengan nama besar. Aturannya
    ada di KunjunganService; berkas ini hanya tampilan.

    Data (semua variabel, tanpa $this, supaya bisa dirender mandiri oleh
    scripts/uji-fokus-kunjungan.ps1): $pilihanTujuan (nilai => label),
    $tujuan (nilai terpilih), $hasil (status dicatat, sudah, atau tolak, atau
    null), $cari, $hasilCari (kunci => label).

    Perilaku fokus dan kiriman (Alpine, diuji di Edge):
    - Tujuan dan isi kolom kartu dipegang Alpine dan dikirim bersama:
      $wire.catat(kode, tujuan). Tidak ada kiriman terpisah untuk tujuan, jadi
      kartu yang ditempel segera sesudah memilih tujuan memakai tujuan baru.
    - Klik label tujuan memindahkan fokus ke kolom kartu sesudah klik selesai
      diproses (setTimeout 0: browser lebih dulu memfokuskan radio lewat
      label, dan fokus itu yang harus dikalahkan). Pengguna papan ketik
      (detail klik 0) tidak dipindahkan, supaya panah di antara pilihan
      tetap bisa dipakai.
    - Form kartu ber-wire:ignore: render ulang Livewire tidak menimpa
      ketikan yang sedang berjalan.
    - Fokus kembali ke kolom kartu sesudah tiap tap (peristiwa fokus-kartu)
      dan sesudah dialog ditutup (modal-closed), tetapi TIDAK direbut saat
      petugas sedang mengetik di kolom cari atau saat dialog masih terbuka
      (.fi-modal-open).
--}}
<div
    class="kunjungan-panel"
    x-data="{
        tujuan: @js($tujuan),
        kartu: '',
        pilihTujuan(nilai) {
            this.tujuan = nilai;
            setTimeout(() => this.fokusKartu(), 0);
        },
        fokusKartu() {
            const aktif = document.activeElement;

            if (aktif && aktif.matches && aktif.matches('.kunjungan-panel .cari input')) {
                return;
            }

            if (document.querySelector('.fi-modal-open')) {
                return;
            }

            this.$refs.kartu.focus();
        },
        kirim() {
            const kode = this.kartu.trim();
            this.kartu = '';

            if (kode === '') {
                this.fokusKartu();

                return;
            }

            this.$wire.catat(kode, this.tujuan);
        },
    }"
    x-init="$nextTick(() => $refs.kartu.focus())"
    x-on:fokus-kartu.window="$nextTick(() => fokusKartu())"
    x-on:modal-closed.window="setTimeout(() => fokusKartu(), 100)"
>
    <style>
        .kunjungan-panel .tujuan { display: flex; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 1rem; }
        .kunjungan-panel .tujuan label { cursor: pointer; border: 1px solid rgb(209 213 219); border-radius: 9999px; padding: 0.4rem 1rem; font-size: 0.95rem; }
        .kunjungan-panel .tujuan input { position: absolute; opacity: 0; pointer-events: none; }
        .kunjungan-panel .tujuan label:has(input:checked) { background: rgb(37 99 235); border-color: rgb(37 99 235); color: #fff; font-weight: 600; }
        .kunjungan-panel .kartu input[type=text], .kunjungan-panel .cari input[type=text] { width: 100%; border: 2px solid rgb(209 213 219); border-radius: 0.5rem; padding: 0.75rem 1rem; font-size: 1.25rem; }
        .kunjungan-panel .cari { margin-top: 1rem; }
        .kunjungan-panel .cari input[type=text] { font-size: 1rem; padding: 0.5rem 0.75rem; }
        .kunjungan-panel .cari ul { margin-top: 0.25rem; border: 1px solid rgb(229 231 235); border-radius: 0.5rem; }
        .kunjungan-panel .cari li button { width: 100%; text-align: left; padding: 0.5rem 0.75rem; }
        .kunjungan-panel .cari li button:hover { background: rgb(243 244 246); }
        .kunjungan-panel .hasil { margin: 1rem 0; border-radius: 0.75rem; padding: 1.25rem 1.5rem; text-align: center; }
        .kunjungan-panel .hasil .nama { font-size: 2.25rem; font-weight: 700; line-height: 1.2; }
        .kunjungan-panel .hasil .keterangan { font-size: 1.1rem; margin-top: 0.25rem; }
        .kunjungan-panel .hasil .pesan { font-size: 1.5rem; margin-top: 0.5rem; font-weight: 600; }
        .kunjungan-panel .hasil.dicatat { background: rgb(220 252 231); color: rgb(22 101 52); }
        .kunjungan-panel .hasil.sudah { background: rgb(254 243 199); color: rgb(146 64 14); }
        .kunjungan-panel .hasil.tolak { background: rgb(254 226 226); color: rgb(153 27 27); }
    </style>

    <div class="tujuan" role="radiogroup" aria-label="Tujuan kunjungan">
        @foreach ($pilihanTujuan as $nilai => $label)
            <label x-on:click="if ($event.detail > 0) { pilihTujuan('{{ $nilai }}') }">
                <input type="radio" name="tujuan" value="{{ $nilai }}" x-model="tujuan">
                {{ $label }}
            </label>
        @endforeach
    </div>

    <form class="kartu" wire:ignore x-on:submit.prevent="kirim()">
        <input
            type="text"
            x-ref="kartu"
            x-model="kartu"
            placeholder="Tempel kartu di pembaca"
            autocomplete="off"
            autofocus
            aria-label="Kartu"
        >
    </form>

    @if ($hasil !== null)
        <div class="hasil {{ $hasil['status'] }}" role="status" aria-live="polite">
            @if ($hasil['nama'] !== '')
                <div class="nama">{{ $hasil['nama'] }}</div>
                <div class="keterangan">{{ $hasil['keterangan'] }}</div>
            @endif
            <div class="pesan">{{ $hasil['pesan'] }}</div>
        </div>
    @endif

    <div class="cari">
        <input
            type="text"
            wire:model.live.debounce.300ms="cari"
            placeholder="Tanpa kartu: cari nama atau NIS"
            autocomplete="off"
            aria-label="Cari nama atau NIS"
        >
        @if ($hasilCari !== [])
            <ul>
                @foreach ($hasilCari as $kunci => $label)
                    <li wire:key="cari-{{ $kunci }}">
                        <button type="button" x-on:click="$wire.pilihNama('{{ $kunci }}', tujuan)">{{ $label }}</button>
                    </li>
                @endforeach
            </ul>
        @elseif (mb_strlen(trim($cari)) >= 2)
            <p>Tidak ada siswa atau guru/staf aktif dengan nama atau NIS itu.</p>
        @endif
    </div>
</div>
