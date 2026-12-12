{{--
    Periksa Kartu. Kolom bacaan (id kolom-bacaan) menerima pembaca RFID dan
    pemindai QR USB. Pendengar x-on:fokus-bacaan.window memfokuskan kolom
    kembali sesudah setiap bacaan (event dikirim server); bagian JavaScript
    kecil ini tidak diuji PHPUnit, lihat docs/uji-manual-periksa-kartu.md.
--}}
@php
    use App\Domains\Attendance\Enums\StatusPeriksaKartu;
@endphp
<x-filament-panels::page>
    <style>
        .periksa-kartu input[type=text] { border: 1px solid rgb(209 213 219); border-radius: 0.375rem; padding: 0.4rem 0.6rem; background: transparent; width: 100%; max-width: 32rem; font-size: 1.25rem; }
        .periksa-kartu .status { font-size: 1.5rem; font-weight: 800; margin: 1rem 0 0.5rem; }
        .periksa-kartu .status.aktif { color: rgb(21 128 61); }
        .periksa-kartu .status.nonaktif, .periksa-kartu .status.tidak-sah { color: rgb(220 38 38); }
        .periksa-kartu .status.tidak-terdaftar { color: rgb(217 119 6); }
        .periksa-kartu .terpilih { display: flex; gap: 1.25rem; align-items: center; border: 2px solid rgb(37 99 235); border-radius: 1rem; padding: 1rem 1.5rem; margin: 0.5rem 0; }
        .periksa-kartu .terpilih.nonaktif { border-color: rgb(220 38 38); }
        .periksa-kartu .foto { width: 9rem; height: 9rem; border-radius: 0.75rem; object-fit: cover; background: rgb(226 232 240); }
        .periksa-kartu .inisial { width: 9rem; height: 9rem; border-radius: 0.75rem; background: rgb(226 232 240); color: rgb(71 85 105); display: flex; align-items: center; justify-content: center; font-size: 3.5rem; font-weight: 700; }
        .periksa-kartu .nama { font-size: 2.25rem; font-weight: 800; line-height: 1.1; }
        .periksa-kartu .keterangan { font-size: 1.1rem; color: rgb(107 114 128); }
        .periksa-kartu .rincian p { margin: 0.2rem 0; }
    </style>

    <div class="periksa-kartu" x-data x-on:fokus-bacaan.window="setTimeout(() => document.getElementById('kolom-bacaan')?.focus(), 0)">
        <div>
            <label>Bacaan (tempelkan kartu RFID atau pindai QR stiker, lalu Enter)
                <input
                    id="kolom-bacaan"
                    type="text"
                    autocomplete="off"
                    autofocus
                    wire:model="bacaan"
                    wire:keydown.enter="periksa"
                >
            </label>
        </div>

        @if ($this->hasil !== null)
            @php($hasil = $this->hasil)

            @if ($hasil['status'] === StatusPeriksaKartu::TidakSah->value)
                <p class="status tidak-sah">Bacaan tidak sah</p>
                <div class="rincian">
                    <p>{{ $hasil['alasanTidakSah'] }}</p>
                    <p>Bacaan: {{ $hasil['bacaan'] }}</p>
                </div>
            @elseif ($hasil['status'] === StatusPeriksaKartu::TidakTerdaftar->value)
                <p class="status tidak-terdaftar">Kartu belum terdaftar</p>
                <div class="rincian">
                    <p>Kode {{ $hasil['kodeDibaca'] }} tidak ada di sistem sebagai kartu presensi.</p>
                </div>
            @else
                @php($aktif = $hasil['status'] === StatusPeriksaKartu::Aktif->value)
                <p class="status {{ $aktif ? 'aktif' : 'nonaktif' }}">{{ $aktif ? 'Kartu aktif' : 'Kartu TIDAK aktif' }}</p>
                <div class="terpilih {{ $aktif ? '' : 'nonaktif' }}">
                    @if ($fotoUrl !== null)
                        <img class="foto" src="{{ $fotoUrl }}" alt="Foto {{ $hasil['nama'] }}">
                    @else
                        <div class="inisial" aria-hidden="true">{{ $inisial }}</div>
                    @endif
                    <div>
                        <div class="nama">{{ $hasil['nama'] ?? 'Pemilik tidak diketahui' }}</div>
                        <div class="keterangan">{{ $hasil['keterangan'] }}</div>
                    </div>
                </div>
                <div class="rincian">
                    @if ($hasil['statusPemilik'] !== null)
                        <p>Status: {{ $hasil['statusPemilik'] }}</p>
                    @endif
                    <p>Jenis: {{ $hasil['jenis'] }}</p>
                    <p>Kode: {{ $hasil['kodeTampil'] }}</p>
                    @unless ($aktif)
                        <p>Alasan nonaktif: {{ $hasil['alasanNonaktif'] ?? '-' }}</p>
                        <p>Dinonaktifkan: {{ $hasil['dinonaktifkanPada'] ?? '-' }}</p>
                    @endunless
                </div>
            @endif
        @endif
    </div>
</x-filament-panels::page>
