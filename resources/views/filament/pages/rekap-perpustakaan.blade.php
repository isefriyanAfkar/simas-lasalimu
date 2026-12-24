{{--
    Rekap Perpustakaan bulanan (angka dari RekapPerpustakaan, tanpa nama
    siswa). Dipakai halaman /guru (petugas, kepala sekolah) dan /admin
    (operator, super admin).
--}}
@php
    $rupiah = fn (int $nominal): string => 'Rp'.number_format($nominal, 0, ',', '.');
    $angka = fn (int $nilai): string => number_format($nilai, 0, ',', '.');
    $koleksi = $rekap['koleksi'];
    $sirkulasi = $rekap['sirkulasi'];
    $belumKembali = $rekap['belum_kembali'];
    $kunjungan = $rekap['kunjungan'];
    $denda = $rekap['denda'];
    $acuan = \Carbon\CarbonImmutable::parse($rekap['tanggal_acuan'])->translatedFormat('j F Y');
@endphp
<x-filament-panels::page>
    <style>
        .rekap-perpustakaan table { width: 100%; border-collapse: collapse; font-size: 0.875rem; }
        .rekap-perpustakaan th, .rekap-perpustakaan td { padding: 0.5rem 0.75rem; border-bottom: 1px solid rgb(229 231 235 / 0.6); text-align: left; }
        .rekap-perpustakaan td.angka, .rekap-perpustakaan th.angka { text-align: right; }
        .rekap-perpustakaan h2 { font-weight: 600; font-size: 1rem; margin: 1.5rem 0 0.5rem; }
        .rekap-perpustakaan .keterangan { font-size: 0.875rem; color: rgb(107 114 128); margin: 0.25rem 0 0.5rem; }
        .rekap-perpustakaan .saringan { display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: center; }
        .rekap-perpustakaan select { border: 1px solid rgb(209 213 219); border-radius: 0.375rem; padding: 0.25rem 0.5rem; }
    </style>

    <div class="rekap-perpustakaan">
        <div class="saringan">
            <label>Bulan
                <select wire:model.live="bulan">
                    @foreach ($pilihanBulan as $nilai => $nama)
                        <option value="{{ $nilai }}" @selected($nilai === $bulanTerpilih)>{{ $nama }}</option>
                    @endforeach
                </select>
            </label>
        </div>
        <p class="keterangan">Hanya angka, tanpa nama siswa. Keadaan akhir bulan dihitung pada {{ $acuan }}{{ $rekap['bulan_berjalan'] ? ' (hari ini, bulan masih berjalan)' : '' }}.</p>

        <h2>Koleksi</h2>
        <p class="keterangan">Judul aktif dan eksemplar adalah keadaan saat ini.</p>
        <table>
            <thead>
                <tr>
                    <th>Jenis buku</th>
                    <th class="angka">Judul aktif</th>
                    <th class="angka">Eksemplar</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($koleksi['per_jenis'] as $baris)
                    <tr>
                        <td>{{ $baris['label'] }}</td>
                        <td class="angka">{{ $angka($baris['judul']) }}</td>
                        <td class="angka">{{ $angka($baris['eksemplar']) }}</td>
                    </tr>
                @endforeach
                <tr>
                    <th>Jumlah</th>
                    <th class="angka">{{ $angka($koleksi['total_judul']) }}</th>
                    <th class="angka">{{ $angka($koleksi['total_eksemplar']) }}</th>
                </tr>
            </tbody>
        </table>
        <p class="keterangan">Dinyatakan hilang bulan ini: {{ $angka($koleksi['hilang_bulan_ini']) }} eksemplar.</p>

        <h2>Sirkulasi bulan ini</h2>
        <table>
            <thead>
                <tr>
                    <th>Pinjaman menurut tanggal pinjam</th>
                    <th class="angka">Eksemplar</th>
                </tr>
            </thead>
            <tbody>
                <tr><td>Perorangan siswa</td><td class="angka">{{ $angka($sirkulasi['perorangan']) }}</td></tr>
                <tr><td>Massal per rombel ({{ $angka($sirkulasi['massal_kelompok']) }} kelompok)</td><td class="angka">{{ $angka($sirkulasi['massal_eksemplar']) }}</td></tr>
                <tr><td>PTK</td><td class="angka">{{ $angka($sirkulasi['ptk']) }}</td></tr>
                <tr><th>Jumlah dipinjam</th><th class="angka">{{ $angka($sirkulasi['total_eksemplar']) }}</th></tr>
                <tr><td>Eksemplar kembali bulan ini (menurut tanggal kembali)</td><td class="angka">{{ $angka($sirkulasi['kembali']) }}</td></tr>
                <tr><td>Siswa peminjam (perorangan dan massal, tiap siswa sekali)</td><td class="angka">{{ $angka($sirkulasi['peminjam_siswa']) }}</td></tr>
                <tr><td>PTK peminjam (tiap PTK sekali)</td><td class="angka">{{ $angka($sirkulasi['peminjam_ptk']) }}</td></tr>
            </tbody>
        </table>

        <h2>Judul paling sering dipinjam</h2>
        <p class="keterangan">Dihitung per eksemplar yang dipinjam bulan ini, termasuk pinjam massal.</p>
        <table>
            <thead>
                <tr>
                    <th>Judul</th>
                    <th class="angka">Eksemplar dipinjam</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($sirkulasi['judul_terbanyak'] as $baris)
                    <tr><td>{{ $baris['judul'] }}</td><td class="angka">{{ $angka($baris['jumlah']) }}</td></tr>
                @empty
                    <tr><td colspan="2">Belum ada pinjaman pada bulan ini.</td></tr>
                @endforelse
            </tbody>
        </table>

        <h2>Belum kembali pada {{ $acuan }}</h2>
        <table>
            <tbody>
                <tr><td>Eksemplar belum kembali</td><td class="angka">{{ $angka($belumKembali['jumlah']) }}</td></tr>
                <tr><td>Di antaranya lewat jatuh tempo</td><td class="angka">{{ $angka($belumKembali['lewat_jatuh_tempo']) }}</td></tr>
            </tbody>
        </table>

        <h2>Kunjungan perpustakaan</h2>
        <p class="keterangan">Kunjungan yang dibatalkan tidak dihitung. Angka kosong berarti belum ada kunjungan yang tercatat pada masa itu.</p>
        <table>
            <tbody>
                <tr><td>Jumlah kunjungan</td><td class="angka">{{ $kunjungan['dicatat'] ? $angka($kunjungan['jumlah']) : 'Belum dicatat' }}</td></tr>
                <tr><td>Orang berbeda (siswa dan guru atau staf, tiap orang sekali)</td><td class="angka">{{ $kunjungan['dicatat'] ? $angka($kunjungan['orang']) : 'Belum dicatat' }}</td></tr>
            </tbody>
        </table>

        <h2>Denda</h2>
        <p class="keterangan">Ditagih menurut tanggal tagihan dibuat; lunas dan dibebaskan menurut tanggal diselesaikan; belum dibayar menurut keadaan pada {{ $acuan }}. Tanpa pembukuan kas.</p>
        <table>
            <thead>
                <tr>
                    <th>Denda</th>
                    <th class="angka">Jumlah tagihan</th>
                    <th class="angka">Nominal</th>
                </tr>
            </thead>
            <tbody>
                @foreach (\App\Domains\Perpustakaan\Enums\JenisDenda::cases() as $jenis)
                    <tr>
                        <td>Ditagih bulan ini: {{ $jenis->label() }}</td>
                        <td class="angka">{{ $angka($denda['ditagih_per_jenis'][$jenis->value]['jumlah']) }}</td>
                        <td class="angka">{{ $rupiah($denda['ditagih_per_jenis'][$jenis->value]['nominal']) }}</td>
                    </tr>
                @endforeach
                <tr><th>Ditagih bulan ini (jumlah)</th><th class="angka">{{ $angka($denda['ditagih']['jumlah']) }}</th><th class="angka">{{ $rupiah($denda['ditagih']['nominal']) }}</th></tr>
                <tr><td>Lunas bulan ini</td><td class="angka">{{ $angka($denda['lunas']['jumlah']) }}</td><td class="angka">{{ $rupiah($denda['lunas']['nominal']) }}</td></tr>
                <tr><td>Dibebaskan bulan ini</td><td class="angka">{{ $angka($denda['dibebaskan']['jumlah']) }}</td><td class="angka">{{ $rupiah($denda['dibebaskan']['nominal']) }}</td></tr>
                <tr><td>Belum dibayar pada {{ $acuan }}</td><td class="angka">{{ $angka($denda['belum_dibayar']['jumlah']) }}</td><td class="angka">{{ $rupiah($denda['belum_dibayar']['nominal']) }}</td></tr>
            </tbody>
        </table>
    </div>
</x-filament-panels::page>
