<x-filament-panels::page>
    <style>
        .rekap-presensi table { width: 100%; border-collapse: collapse; font-size: 0.875rem; }
        .rekap-presensi th, .rekap-presensi td { padding: 0.5rem 0.75rem; border-bottom: 1px solid rgb(229 231 235 / 0.6); text-align: left; }
        .rekap-presensi td.angka, .rekap-presensi th.angka { text-align: right; }
        .rekap-presensi h2 { font-weight: 600; font-size: 1rem; margin: 1.5rem 0 0.5rem; }
        .rekap-presensi .saringan { display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: center; }
        .rekap-presensi .keterangan { font-size: 0.875rem; color: rgb(107 114 128); margin: 0.25rem 0 0.5rem; }
        .rekap-presensi button { border: 1px solid rgb(209 213 219); border-radius: 0.375rem; padding: 0.25rem 0.75rem; }
    </style>

    <div class="rekap-presensi">
        <div class="saringan">
            <label>Dari <input type="date" wire:model.live="dari" /></label>
            <label>Sampai <input type="date" wire:model.live="sampai" /></label>
            <button type="button" wire:click="pilihRentang('bulan')">Bulan ini</button>
            <button type="button" wire:click="pilihRentang('semester')">Semester aktif</button>
            <button type="button" wire:click="pilihRentang('tahun_ajaran')">Tahun ajaran aktif</button>
        </div>

        <h2>Per rombel</h2>
        @if ($keteranganPerRombel !== null)
            <p class="keterangan">{{ $keteranganPerRombel }}</p>
        @endif
        <table>
            <thead>
                <tr>
                    <th>Rombel</th>
                    <th class="angka">Hadir</th>
                    <th class="angka">Terlambat</th>
                    <th class="angka">Menit terlambat</th>
                    <th class="angka">Dispensasi</th>
                    <th class="angka">Izin</th>
                    <th class="angka">Sakit</th>
                    <th class="angka">Alpa</th>
                    <th class="angka">Bolos</th>
                    <th class="angka">Skorsing</th>
                    <th class="angka">% hadir</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($perRombel as $baris)
                    <tr>
                        <td>{{ $baris['rombel'] }}</td>
                        <td class="angka">{{ $baris['hadir'] }}</td>
                        <td class="angka">{{ $baris['terlambat'] }}</td>
                        <td class="angka">{{ $baris['menit_terlambat'] }}</td>
                        <td class="angka">{{ $baris['dispensasi'] }}</td>
                        <td class="angka">{{ $baris['izin'] }}</td>
                        <td class="angka">{{ $baris['sakit'] }}</td>
                        <td class="angka">{{ $baris['alpa'] }}</td>
                        <td class="angka">{{ $baris['bolos'] }}</td>
                        <td class="angka">{{ $baris['skorsing'] }}</td>
                        <td class="angka">{{ $baris['persen_hadir'] === null ? '—' : number_format($baris['persen_hadir'], 1, ',', '.') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="11">Belum ada catatan pada rentang ini.</td></tr>
                @endforelse
            </tbody>
        </table>

        <h2>Per orang</h2>
        <div class="saringan">
            <label>
                Kelompok
                <select wire:model.live="kelompok">
                    @foreach (\App\Domains\Attendance\Enums\KelompokPresensi::options() as $nilai => $label)
                        <option value="{{ $nilai }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>
            @if ($kelompok === 'siswa')
                <label>
                    Rombel
                    <select wire:model.live="rombelId">
                        <option value="">Semua rombel</option>
                        @foreach ($opsiRombel as $id => $nama)
                            <option value="{{ $id }}">{{ $nama }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
        </div>
        @if ($keteranganPerOrang !== null)
            <p class="keterangan">{{ $keteranganPerOrang }}</p>
        @endif
        <table>
            <thead>
                <tr>
                    <th>Nama</th>
                    <th class="angka">Hadir</th>
                    <th class="angka">Terlambat</th>
                    <th class="angka">Menit terlambat</th>
                    <th class="angka">{{ $kelompok === 'ptk' ? 'Dinas Luar (DL)' : 'Dispensasi' }}</th>
                    <th class="angka">Izin</th>
                    <th class="angka">Sakit</th>
                    <th class="angka">Alpa</th>
                    <th class="angka">Bolos</th>
                    <th class="angka">Skorsing</th>
                    <th class="angka">% hadir</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($perOrang as $baris)
                    <tr>
                        <td>{{ $baris['nama'] }}</td>
                        <td class="angka">{{ $baris['hadir'] }}</td>
                        <td class="angka">{{ $baris['terlambat'] }}</td>
                        <td class="angka">{{ $baris['menit_terlambat'] }}</td>
                        <td class="angka">{{ $kelompok === 'ptk' ? $baris['dinas_luar'] : $baris['dispensasi'] }}</td>
                        <td class="angka">{{ $baris['izin'] }}</td>
                        <td class="angka">{{ $baris['sakit'] }}</td>
                        <td class="angka">{{ $baris['alpa'] }}</td>
                        <td class="angka">{{ $baris['bolos'] }}</td>
                        <td class="angka">{{ $baris['skorsing'] }}</td>
                        <td class="angka">{{ $baris['persen_hadir'] === null ? '—' : number_format($baris['persen_hadir'], 1, ',', '.') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="11">Belum ada catatan pada rentang ini.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-filament-panels::page>
