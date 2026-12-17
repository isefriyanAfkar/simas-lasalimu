{{--
    Ringkasan poin (panel guru), dirancang untuk layar HP: hanya angka tahun
    ajaran aktif, tanpa nama siswa dan tanpa butir. Tautan hanya ada bila
    penonton boleh membuka halamannya ($urlTindakLanjut dan $urlSkorsing).
--}}
<x-filament-panels::page>
    <style>
        .ringkasan-poin { display: flex; flex-direction: column; gap: 1rem; max-width: 56rem; }
        .ringkasan-poin .kartu { border: 1px solid rgb(229 231 235); border-radius: 0.75rem; padding: 0.9rem 1rem; background: white; }
        .ringkasan-poin .judul-bagian { font-weight: 600; margin-bottom: 0.5rem; }
        .ringkasan-poin .angka-besar { font-size: 1.5rem; font-weight: 600; }
        .ringkasan-poin .label { font-size: 0.8rem; color: rgb(75 85 99); }
        .ringkasan-poin .baris { display: flex; flex-wrap: wrap; gap: 1.5rem; }
        .ringkasan-poin .tautan { font-size: 0.9rem; text-decoration: underline; }
    </style>

    <div class="ringkasan-poin">
        <div class="kartu">
            <div class="judul-bagian">Tindak lanjut</div>
            <div class="label">Menunggu penanganan BK</div>
            <div class="angka-besar">{{ $angka['menunggu'] }}</div>
            @if ($urlTindakLanjut !== null)
                <a href="{{ $urlTindakLanjut }}" class="tautan">Buka Tindak Lanjut</a>
            @endif
        </div>

        <div class="kartu">
            <div class="judul-bagian">Jumlah siswa per tahap</div>
            <div class="baris">
                @foreach ($daftarTahap as $tahap)
                    <div>
                        <div class="label">{{ $tahap['label'] }}</div>
                        <div class="angka-besar">{{ $tahap['jumlah'] }}</div>
                    </div>
                @endforeach
            </div>
        </div>

        <div class="kartu">
            <div class="judul-bagian">Skorsing</div>
            <div class="label">Berlaku hari ini</div>
            <div class="angka-besar">{{ $angka['skorsing_hari_ini'] }}</div>
            @if ($urlSkorsing !== null)
                <a href="{{ $urlSkorsing }}" class="tautan">Buka Skorsing</a>
            @endif
        </div>
    </div>
</x-filament-panels::page>
