{{--
    Rekap bulanan buku tamu (angka dari RekapBukuTamu). Daftar tamunya hanya
    ada di PDF; di layar, daftar ada di halaman Daftar Tamu.
--}}
<x-filament-panels::page>
    <style>
        .rekap-tamu table { width: 100%; border-collapse: collapse; font-size: 0.875rem; }
        .rekap-tamu th, .rekap-tamu td { padding: 0.5rem 0.75rem; border-bottom: 1px solid rgb(229 231 235 / 0.6); text-align: left; }
        .rekap-tamu .angka { text-align: right; }
        .rekap-tamu select { border: 1px solid rgb(209 213 219); border-radius: 0.375rem; padding: 0.25rem 0.5rem; }
        .rekap-tamu .keterangan { font-size: 0.875rem; color: rgb(107 114 128); margin: 0.5rem 0; }
    </style>

    <div class="rekap-tamu">
        <label>Bulan
            <select wire:model.live="bulan">
                @foreach ($pilihanBulan as $nilai => $nama)
                    <option value="{{ $nilai }}" @selected($nilai === $bulanTerpilih)>{{ $nama }}</option>
                @endforeach
            </select>
        </label>
        <p class="keterangan">Isian yang ditandai sampah tidak dihitung.</p>

        <table>
            <thead>
                <tr><th>Golongan</th><th class="angka">Kunjungan</th><th class="angka">Jumlah orang</th></tr>
            </thead>
            <tbody>
                @foreach ($rekap['golongan'] as $kunci => $baris)
                    <tr data-golongan="{{ $kunci }}"><td>{{ $baris['label'] }}</td><td class="angka">{{ $baris['kunjungan'] }}</td><td class="angka">{{ $baris['orang'] }}</td></tr>
                @endforeach
                <tr data-golongan="total"><th>Jumlah</th><th class="angka">{{ $rekap['total']['kunjungan'] }}</th><th class="angka">{{ $rekap['total']['orang'] }}</th></tr>
            </tbody>
        </table>
    </div>
</x-filament-panels::page>
