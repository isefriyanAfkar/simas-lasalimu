{{--
    Rekap kehadiran kelas (panel guru), dirancang untuk layar HP: filter di
    atas, lalu bagian-bagian yang boleh dilihat pengguna ini. Tabel lebar
    digulir ke samping.
--}}
<x-filament-panels::page>
    <style>
        .rekap { display: flex; flex-direction: column; gap: 1rem; max-width: 56rem; }
        .rekap .filter { display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: end; }
        .rekap .filter label { display: flex; flex-direction: column; font-size: 0.8rem; color: rgb(75 85 99); gap: 0.25rem; }
        .rekap .filter select, .rekap .filter input { border: 1px solid rgb(209 213 219); border-radius: 0.5rem; padding: 0.4rem 0.6rem; font-size: 0.95rem; background: white; }
        .rekap .kartu { border: 1px solid rgb(229 231 235); border-radius: 0.75rem; padding: 0.9rem 1rem; background: white; }
        .rekap .judul-bagian { font-weight: 600; margin-bottom: 0.5rem; }
        .rekap .catatan { color: rgb(107 114 128); font-size: 0.85rem; margin-bottom: 0.5rem; }
        .rekap .galat { color: rgb(185 28 28); font-size: 0.9rem; }
        .rekap .kosong { color: rgb(75 85 99); font-size: 0.9rem; }
        .rekap .gulir { overflow-x: auto; }
        .rekap table { border-collapse: collapse; width: 100%; font-size: 0.875rem; }
        .rekap th, .rekap td { border-bottom: 1px solid rgb(229 231 235); padding: 0.35rem 0.5rem; text-align: left; white-space: nowrap; }
        .rekap th { font-weight: 600; color: rgb(55 65 81); }
        .rekap td.angka, .rekap th.angka { text-align: right; }
    </style>

    <div class="rekap">
        <div class="filter">
            @if ($pilihanRombel !== [])
                <label>
                    Rombel
                    <select wire:model.live="rombel">
                        @foreach ($pilihanRombel as $id => $nama)
                            <option value="{{ $id }}">{{ $nama }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
            <label>
                Dari
                <input type="date" wire:model="isianDari">
            </label>
            <label>
                Sampai
                <input type="date" wire:model="isianSampai">
            </label>
            <x-filament::button type="button" size="sm" wire:click="terapkan">Terapkan</x-filament::button>
        </div>

        @if ($perSiswa !== null || isset($galat['perSiswa']))
            <div class="kartu">
                <div class="judul-bagian">Per siswa · {{ $namaRombel }}</div>
                <div class="catatan">Satu pertemuan dihitung satu. Tidak hadir = tanggalnya belum ditutup; menjadi alpa atau bolos sesudah penutupan harian.</div>
                @isset($galat['perSiswa'])
                    <div class="galat">{{ $galat['perSiswa'] }}</div>
                @elseif ($perSiswa === [])
                    <div class="kosong">Belum ada kehadiran kelas di rentang ini.</div>
                @else
                    <div class="gulir">
                        <table>
                            <thead><tr><th>Nama</th>@foreach ($kolom as $label)<th class="angka">{{ $label }}</th>@endforeach</tr></thead>
                            <tbody>
                                @foreach ($perSiswa as $baris)
                                    <tr><td>{{ $baris['nama'] }}</td>@foreach (array_keys($kolom) as $kunci)<td class="angka">{{ $baris[$kunci] }}</td>@endforeach</tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endisset
            </div>
        @endif

        @if ($pertemuan !== null || ($perSiswa !== null && isset($galat['rinci'])))
            <div class="kartu">
                <div class="judul-bagian">Pertemuan · {{ $namaRombel }}</div>
                @isset($galat['rinci'])
                    <div class="galat">{{ $galat['rinci'] }}</div>
                @elseif ($pertemuan === [])
                    <div class="kosong">Belum ada pertemuan di rentang ini.</div>
                @else
                    <div class="gulir">
                        <table>
                            <thead><tr><th>Tanggal</th><th>Jam</th><th>Mapel</th><th>Guru</th><th>Status</th><th>Keterangan</th></tr></thead>
                            <tbody>
                                @foreach ($pertemuan as $baris)
                                    <tr><td>{{ $baris['tanggal'] }}</td><td>{{ $baris['jam'] }}</td><td>{{ $baris['mapel'] }}</td><td>{{ $baris['guru'] }}</td><td>{{ $baris['status'] }}</td><td>{{ $baris['keterangan'] ?? '' }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endisset
            </div>
        @endif

        @if ($namaRombel !== null)
            <div class="kartu">
                <div class="judul-bagian">Alpa dan bolos · {{ $namaRombel }}</div>
                @isset($galat['rinci'])
                    <div class="galat">{{ $galat['rinci'] }}</div>
                @elseif ($alpaBolos === [])
                    <div class="kosong">Tidak ada alpa atau bolos di rentang ini.</div>
                @else
                    <div class="gulir">
                        <table>
                            <thead><tr><th>Tanggal</th><th>Jam</th><th>Nama</th><th>Mapel</th><th>Status</th></tr></thead>
                            <tbody>
                                @foreach ($alpaBolos ?? [] as $baris)
                                    <tr><td>{{ $baris['tanggal'] }}</td><td>{{ $baris['jam'] }}</td><td>{{ $baris['nama'] }}</td><td>{{ $baris['mapel'] }}</td><td>{{ $baris['status'] }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endisset
            </div>
        @endif

        @if ($tampilSemuaRombel)
            <div class="kartu">
                <div class="judul-bagian">Semua rombel</div>
                @isset($galat['semuaRombel'])
                    <div class="galat">{{ $galat['semuaRombel'] }}</div>
                @elseif ($semuaRombel === [])
                    <div class="kosong">Belum ada kehadiran kelas di rentang ini.</div>
                @else
                    <div class="gulir">
                        <table>
                            <thead><tr><th>Rombel</th>@foreach ($kolomSemua as $label)<th class="angka">{{ $label }}</th>@endforeach</tr></thead>
                            <tbody>
                                @foreach ($semuaRombel ?? [] as $baris)
                                    <tr><td>{{ $baris['rombel'] }}</td>@foreach (array_keys($kolomSemua) as $kunci)<td class="angka">{{ $baris[$kunci] }}</td>@endforeach</tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endisset
            </div>
        @endif

        @if ($tampilJamTidakTerisi)
            <div class="kartu">
                <div class="judul-bagian">Jam tidak terisi per guru</div>
                <div class="catatan">Dihitung dari jadwal: team teaching terhitung bagi setiap gurunya; jam yang digantikan terhitung bagi guru pengganti.</div>
                @isset($galat['jamTidakTerisi'])
                    <div class="galat">{{ $galat['jamTidakTerisi'] }}</div>
                @elseif ($jamTidakTerisi === [])
                    <div class="kosong">Tidak ada jam tidak terisi di rentang ini.</div>
                @else
                    <div class="gulir">
                        <table>
                            <thead><tr><th>Guru</th><th class="angka">Pertemuan</th><th class="angka">Jam</th></tr></thead>
                            <tbody>
                                @foreach ($jamTidakTerisi ?? [] as $baris)
                                    <tr><td>{{ $baris['nama'] }}</td><td class="angka">{{ $baris['blok'] }}</td><td class="angka">{{ $baris['jam'] }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endisset
            </div>
        @endif

        @if ($gerbang !== null)
            <div class="kartu">
                <div class="judul-bagian">Kehadiran harian (gerbang) semester ini · {{ $namaRombel }}</div>
                <div class="catatan">Dari presensi gerbang, sejak awal semester sampai hari ini, untuk mengisi rapor.</div>
                @if ($gerbang === [])
                    <div class="kosong">Belum ada catatan gerbang semester ini.</div>
                @else
                    <div class="gulir">
                        <table>
                            <thead><tr><th>Nama</th><th class="angka">Sakit</th><th class="angka">Izin</th><th class="angka">Alpa</th><th class="angka">Bolos</th><th class="angka">Skorsing</th></tr></thead>
                            <tbody>
                                @foreach ($gerbang as $baris)
                                    <tr><td>{{ $baris['nama'] }}</td><td class="angka">{{ $baris['sakit'] }}</td><td class="angka">{{ $baris['izin'] }}</td><td class="angka">{{ $baris['alpa'] }}</td><td class="angka">{{ $baris['bolos'] }}</td><td class="angka">{{ $baris['skorsing'] }}</td></tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        @endif
    </div>
</x-filament-panels::page>
