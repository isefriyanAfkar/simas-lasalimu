{{--
    Profil poin siswa (panel guru), dirancang untuk layar HP: tanpa siswa
    terpilih tampil daftar siswa; dengan siswa terpilih tampil ringkasan,
    catatan, tindak lanjut, dan skorsing tahun ajaran aktif. Semua data sudah disaring PoinSiswa menurut penonton; kolom teks
    bebas tindak lanjut dan skorsing hanya ditampilkan kalau $bolehRahasia.
--}}
<x-filament-panels::page>
    <style>
        .profil-poin { display: flex; flex-direction: column; gap: 1rem; max-width: 56rem; }
        .profil-poin .kartu { border: 1px solid rgb(229 231 235); border-radius: 0.75rem; padding: 0.9rem 1rem; background: white; }
        .profil-poin .judul-bagian { font-weight: 600; margin-bottom: 0.5rem; }
        .profil-poin .kosong { color: rgb(75 85 99); font-size: 0.9rem; }
        .profil-poin .angka-besar { font-size: 1.5rem; font-weight: 600; }
        .profil-poin .ringkasan { display: flex; flex-wrap: wrap; gap: 1.5rem; }
        .profil-poin .ringkasan .label { font-size: 0.8rem; color: rgb(75 85 99); }
        .profil-poin .gulir { overflow-x: auto; }
        .profil-poin table { border-collapse: collapse; width: 100%; font-size: 0.875rem; }
        .profil-poin th, .profil-poin td { border-bottom: 1px solid rgb(229 231 235); padding: 0.35rem 0.5rem; text-align: left; vertical-align: top; }
        .profil-poin th { font-weight: 600; color: rgb(55 65 81); white-space: nowrap; }
        .profil-poin .dibatalkan { color: rgb(107 114 128); text-decoration: line-through; }
    </style>

    <div class="profil-poin">
        @if ($siswa === null)
            @if ($hanyaWaliKelas)
                <div class="kosong">Wali kelas hanya melihat siswa rombelnya.</div>
            @endif
            @if ($tampilkanKeteranganRahasia)
                <div class="kosong">Total termasuk catatan yang hanya dapat dilihat BK dan kepala sekolah.</div>
            @endif

            {{ $this->table }}
        @else
            <div>
                <a href="{{ $urlDaftar }}" class="kosong" style="text-decoration: underline;">Kembali ke daftar</a>
            </div>

            <div class="kartu">
                <div class="judul-bagian">{{ $siswa->user->name }} (NIS {{ $siswa->nis }}) · {{ $rombel?->nama ?? 'Tanpa rombel di tahun ajaran aktif' }}</div>
                @if ($ringkasan === null)
                    <div class="kosong">Anda tidak berhak melihat poin siswa ini.</div>
                @else
                    <div class="ringkasan">
                        <div>
                            <div class="label">Total pelanggaran</div>
                            <div class="angka-besar">{{ $ringkasan['total_pelanggaran'] }}</div>
                        </div>
                        <div>
                            <div class="label">Total prestasi</div>
                            <div class="angka-besar">{{ $ringkasan['total_prestasi'] }}</div>
                        </div>
                        <div>
                            <div class="label">Tahap</div>
                            <div class="angka-besar">{{ $ringkasan['tahap']?->label() ?? 'Belum ada tahap' }}</div>
                        </div>
                    </div>
                    @if ($tampilkanKeteranganRahasia)
                        <div class="kosong" style="margin-top: 0.5rem;">Total termasuk catatan yang hanya dapat dilihat BK dan kepala sekolah.</div>
                    @endif
                @endif
            </div>

            <div class="kartu">
                <div class="judul-bagian">Catatan poin</div>
                @if ($catatan->isEmpty())
                    <div class="kosong">Belum ada catatan di tahun ajaran aktif.</div>
                @else
                    <div class="gulir">
                        <table>
                            <thead><tr><th>Tanggal</th><th>Butir</th><th>Jenis</th><th>Poin</th><th>Keterangan</th><th>Status</th></tr></thead>
                            <tbody>
                                @foreach ($catatan as $baris)
                                    <tr @class(['dibatalkan' => $baris->dibatalkan()])>
                                        <td>{{ $baris->tanggal->translatedFormat('d M Y') }}</td>
                                        <td>{{ $baris->aturan->kode }} — {{ $baris->aturan->uraian }}@if ($baris->rahasia) (rahasia)@endif</td>
                                        <td>{{ $baris->jenis === \App\Domains\Kesiswaan\Enums\JenisPoin::Pelanggaran ? 'Pelanggaran' : 'Prestasi' }}</td>
                                        <td>{{ $baris->poin }}</td>
                                        <td>{{ $baris->keterangan ?? '—' }}</td>
                                        <td>{{ $baris->dibatalkan() ? 'Dibatalkan' : 'Berlaku' }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            <div class="kartu">
                <div class="judul-bagian">Tindak lanjut</div>
                @if ($tindakLanjut->isEmpty())
                    <div class="kosong">Belum ada tindak lanjut tahap di tahun ajaran aktif.</div>
                @else
                    <div class="gulir">
                        <table>
                            <thead>
                                <tr>
                                    <th>Tahap</th><th>Tercapai</th><th>Status</th><th>Tanggal tindakan</th>
                                    @if ($bolehRahasia)<th>Hasil</th><th>Catatan</th><th>Nomor surat</th><th>Alasan gugur</th>@endif
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($tindakLanjut as $baris)
                                    <tr>
                                        <td>{{ $baris->tahap->label() }}</td>
                                        <td>{{ $baris->tercapai_pada->translatedFormat('d M Y') }}</td>
                                        <td>{{ $baris->status->label() }}</td>
                                        <td>{{ $baris->tanggal_tindakan?->translatedFormat('d M Y') ?? '—' }}</td>
                                        @if ($bolehRahasia)
                                            <td>{{ $baris->hasil ?? '—' }}</td>
                                            <td>{{ $baris->catatan ?? '—' }}</td>
                                            <td>{{ $baris->nomor_surat ?? '—' }}</td>
                                            <td>{{ $baris->alasan_gugur ?? '—' }}</td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            <div class="kartu">
                <div class="judul-bagian">Skorsing</div>
                @if ($skorsing->isEmpty())
                    <div class="kosong">Belum ada skorsing di tahun ajaran aktif.</div>
                @else
                    <div class="gulir">
                        <table>
                            <thead>
                                <tr>
                                    <th>Mulai</th><th>Selesai</th><th>Rombel</th><th>Status</th>
                                    @if ($bolehRahasia)<th>Dasar skorsing</th><th>Catatan</th><th>Alasan batal</th>@endif
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($skorsing as $baris)
                                    <tr @class(['dibatalkan' => $baris->dibatalkan()])>
                                        <td>{{ $baris->tanggal_mulai->translatedFormat('d M Y') }}</td>
                                        <td>{{ $baris->tanggal_selesai->translatedFormat('d M Y') }}</td>
                                        <td>{{ $baris->rombel->nama }}</td>
                                        <td>{{ $baris->dibatalkan() ? 'Dibatalkan' : 'Berlaku' }}</td>
                                        @if ($bolehRahasia)
                                            <td>{{ $baris->tindakLanjut?->tahap->label() ?? '—' }}</td>
                                            <td>{{ $baris->catatan ?? '—' }}</td>
                                            <td>{{ $baris->alasan_batal ?? '—' }}</td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>
        @endif
    </div>
</x-filament-panels::page>
