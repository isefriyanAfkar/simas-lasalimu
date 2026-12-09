{{--
    Mengajar di luar jadwal (panel guru), dirancang untuk layar HP: pilih
    kelas, jam hari ini, dan jam asli, lalu lanjut ke Isi jurnal mode tukar.
    Pilihan dari MengajarDiLuarJadwal (lewat PertemuanGuru).
--}}
<x-filament-panels::page>
    <style>
        .tukar-jam { display: flex; flex-direction: column; gap: 1rem; max-width: 36rem; }
        .tukar-jam .kembali { font-size: 0.875rem; color: rgb(180 83 9); }
        .tukar-jam .bagian { border: 1px solid rgb(229 231 235); border-radius: 0.75rem; padding: 0.9rem 1rem; background: white; display: flex; flex-direction: column; gap: 0.5rem; }
        .tukar-jam .judul-bagian { font-weight: 600; }
        .tukar-jam .petunjuk { color: rgb(107 114 128); font-size: 0.85rem; }
        .tukar-jam select { width: 100%; border: 1px solid rgb(209 213 219); border-radius: 0.5rem; padding: 0.45rem 0.6rem; background: white; }
        .tukar-jam .galat { color: rgb(220 38 38); font-size: 0.85rem; }
        .tukar-jam .tombol { background: rgb(217 119 6); color: white; font-weight: 600; border-radius: 0.5rem; padding: 0.7rem 1rem; width: 100%; }
    </style>

    <form wire:submit="lanjut" class="tukar-jam">
        <a class="kembali" href="{{ $kembali }}" wire:navigate>← Hari ini</a>
        <div class="petunjuk">Untuk jam yang dipindah ke hari ini. Jam asli akan tercatat ditukar.</div>

        <div class="bagian">
            <label class="judul-bagian" for="sasaran">Kelas *</label>
            <select id="sasaran" wire:model.live="sasaran">
                <option value="">Pilih kelas</option>
                @foreach ($pilihanSasaran as $nilai => $label)
                    <option value="{{ $nilai }}">{{ $label }}</option>
                @endforeach
            </select>
            @error('sasaran') <div class="galat">{{ $message }}</div> @enderror
        </div>

        <div class="bagian">
            <div class="judul-bagian">Jam hari ini *</div>
            @if ($pilihanJam === [])
                <div class="petunjuk">Tidak ada jam pelajaran kosong hari ini.</div>
            @endif
            <label for="jam-mulai">Dari</label>
            <select id="jam-mulai" wire:model="jamMulaiKe">
                <option value="">Pilih jam</option>
                @foreach ($pilihanJam as $nilai => $label)
                    <option value="{{ $nilai }}">{{ $label }}</option>
                @endforeach
            </select>
            @error('jamMulaiKe') <div class="galat">{{ $message }}</div> @enderror
            <label for="jam-selesai">Sampai</label>
            <select id="jam-selesai" wire:model="jamSelesaiKe">
                <option value="">Pilih jam</option>
                @foreach ($pilihanJam as $nilai => $label)
                    <option value="{{ $nilai }}">{{ $label }}</option>
                @endforeach
            </select>
            @error('jamSelesaiKe') <div class="galat">{{ $message }}</div> @enderror
        </div>

        <div class="bagian">
            <label class="judul-bagian" for="asli">Jam asli yang diganti *</label>
            @if ($sasaran === '')
                <div class="petunjuk">Pilih kelas lebih dulu.</div>
            @elseif ($pilihanAsli === [])
                <div class="petunjuk">Tidak ada jam asli kelas ini yang bisa ditukar (6 hari sebelum atau sesudah hari ini).</div>
            @endif
            <select id="asli" wire:model="asli">
                <option value="">Pilih jam asli</option>
                @foreach ($pilihanAsli as $nilai => $label)
                    <option value="{{ $nilai }}">{{ $label }}</option>
                @endforeach
            </select>
            @error('asli') <div class="galat">{{ $message }}</div> @enderror
        </div>

        <button type="submit" class="tombol">Lanjut isi jurnal</button>
    </form>
</x-filament-panels::page>
