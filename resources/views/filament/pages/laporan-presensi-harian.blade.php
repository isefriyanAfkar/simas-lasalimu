<x-filament-panels::page>
    <style>
        .laporan-presensi table { width: 100%; border-collapse: collapse; font-size: 0.875rem; }
        .laporan-presensi th, .laporan-presensi td { padding: 0.5rem 0.75rem; border-bottom: 1px solid rgb(229 231 235 / 0.6); text-align: left; }
        .laporan-presensi td.angka, .laporan-presensi th.angka { text-align: right; }
        .laporan-presensi h2 { font-weight: 600; font-size: 1rem; margin: 1.5rem 0 0.5rem; }
    </style>

    <div class="laporan-presensi">
        <label>
            Tanggal
            <input type="date" wire:model.live="tanggal" style="margin-left:0.5rem" />
        </label>

        <h2>Siswa per rombel</h2>
        <table>
            <thead>
                <tr>
                    <th>Rombel</th>
                    <th class="angka">Siswa</th>
                    <th class="angka">Hadir</th>
                    <th class="angka">Terlambat</th>
                    <th class="angka">Dispensasi</th>
                    <th class="angka">Izin</th>
                    <th class="angka">Sakit</th>
                    <th class="angka">Alpa</th>
                    <th class="angka">Bolos</th>
                    <th class="angka">Skorsing</th>
                    <th class="angka">Belum tercatat</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($perRombel as $baris)
                    <tr>
                        <td>{{ $baris['rombel'] }}</td>
                        <td class="angka">{{ $baris['siswa'] }}</td>
                        <td class="angka">{{ $baris['hadir'] }}</td>
                        <td class="angka">{{ $baris['terlambat'] }}</td>
                        <td class="angka">{{ $baris['dispensasi'] }}</td>
                        <td class="angka">{{ $baris['izin'] }}</td>
                        <td class="angka">{{ $baris['sakit'] }}</td>
                        <td class="angka">{{ $baris['alpa'] }}</td>
                        <td class="angka">{{ $baris['bolos'] }}</td>
                        <td class="angka">{{ $baris['skorsing'] }}</td>
                        <td class="angka">{{ $baris['belum'] }}</td>
                    </tr>
                @empty
                    <tr><td colspan="11">Belum ada rombel di tahun ajaran aktif.</td></tr>
                @endforelse
            </tbody>
        </table>

        <h2>Guru dan staf</h2>
        <table>
            <thead>
                <tr>
                    <th>Nama</th>
                    <th>Status</th>
                    <th>Masuk</th>
                    <th>Pulang</th>
                    <th class="angka">Terlambat (menit)</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($ptk as $baris)
                    <tr>
                        <td>{{ $baris['nama'] }}</td>
                        <td>{{ $baris['status'] === null ? 'Belum tercatat' : \App\Domains\Attendance\Enums\StatusPresensi::from($baris['status'])->label() }}</td>
                        <td>{{ $baris['jam_masuk'] === null ? '—' : \App\Domains\Attendance\Services\PresensiGerbangService::tampilJam($baris['jam_masuk']) }}</td>
                        <td>{{ $baris['jam_pulang'] === null ? '—' : \App\Domains\Attendance\Services\PresensiGerbangService::tampilJam($baris['jam_pulang']) }}</td>
                        <td class="angka">{{ $baris['menit_terlambat'] ?? '—' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5">Tidak ada guru atau staf aktif.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</x-filament-panels::page>
