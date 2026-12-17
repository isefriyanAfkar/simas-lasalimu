{{--
    Hari ini (panel guru), dirancang untuk layar HP (sekitar 390 px):
    satu kolom, kartu utama ("Sekarang" atau "Berikutnya") di atas, jam lain di bawahnya.
--}}
<x-filament-panels::page>
    <style>
        .hari-ini { display: flex; flex-direction: column; gap: 1rem; max-width: 36rem; }
        .hari-ini .kepala { line-height: 1.4; }
        .hari-ini .kepala .tanggal { font-weight: 600; }
        .hari-ini .kepala .guru { color: rgb(107 114 128); font-size: 0.875rem; }
        .hari-ini .kartu { border: 1px solid rgb(229 231 235); border-radius: 0.75rem; padding: 0.9rem 1rem; background: white; }
        .hari-ini .kartu.utama { border: 2px solid rgb(245 158 11); }
        .hari-ini .kartu .judul-kartu { font-size: 0.75rem; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: rgb(180 83 9); }
        .hari-ini .kartu .jam { font-weight: 600; margin-top: 0.25rem; }
        .hari-ini .kartu .sasaran { font-size: 1.05rem; }
        .hari-ini .kartu .keterangan { color: rgb(107 114 128); font-size: 0.875rem; margin-top: 0.25rem; }
        .hari-ini .judul-bagian { font-weight: 600; font-size: 0.9rem; }
        .hari-ini .daftar { display: flex; flex-direction: column; gap: 0.5rem; }
        .hari-ini .kosong { color: rgb(75 85 99); }
        .hari-ini .tombol { display: block; margin-top: 0.75rem; text-align: center; background: rgb(217 119 6); color: white; font-weight: 600; border-radius: 0.5rem; padding: 0.6rem 1rem; }
        .hari-ini .tautan { color: rgb(180 83 9); font-weight: 600; }
    </style>

    <div class="hari-ini">
        <div class="kepala">
            <div class="tanggal">{{ $tanggal }}</div>
            <div class="guru">{{ $namaGuru }}</div>
        </div>

        @if ($libur !== null)
            <div class="kartu kosong">Hari ini libur: {{ $libur }}.</div>
        @elseif ($sekarang === null)
            <div class="kartu kosong">
                Tidak ada jam mengajar hari ini.
                <div class="keterangan">Jadwal mengajar diatur operator di Roster Pelajaran. Kalau jadwal Anda seharusnya ada, hubungi operator.</div>
            </div>
        @else
            <div class="kartu utama">
                <div class="judul-kartu">{{ $judulSekarang }}</div>
                <div class="jam">{{ $sekarang->jam() }} · {{ $sekarang->pukul() }}</div>
                <div class="sasaran">{{ $sekarang->label() }}</div>
                <div class="keterangan">{{ $keadaanSekarang }}</div>
                @if ($rekan($sekarang) !== '')
                    <div class="keterangan">Bersama {{ $rekan($sekarang) }}</div>
                @endif
                <div class="keterangan">{{ $statusJurnal($sekarang) }}</div>
                @if ($bisaDiisi($sekarang))
                    <a class="tombol" href="{{ $tautanJurnal($sekarang) }}" wire:navigate>{{ $sekarang->jurnal === null ? 'Isi presensi & jurnal' : 'Ubah jurnal' }}</a>
                @endif
            </div>

            @if ($lain !== [])
                <div class="judul-bagian">Jam lain hari ini</div>
                <div class="daftar">
                    @foreach ($lain as $blok)
                        <div class="kartu">
                            <div class="jam">{{ $blok->jam() }} · {{ $blok->pukul() }}</div>
                            <div class="sasaran">{{ $blok->label() }}</div>
                            @if ($rekan($blok) !== '')
                                <div class="keterangan">Bersama {{ $rekan($blok) }}</div>
                            @endif
                            <div class="keterangan">
                                {{ $statusJurnal($blok) }}
                                @if ($bisaDiisi($blok))
                                    · <a class="tautan" href="{{ $tautanJurnal($blok) }}" wire:navigate>{{ $blok->jurnal === null ? 'Isi jurnal' : 'Ubah jurnal' }}</a>
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        @endif

        @if ($libur === null)
            <a class="tautan" href="{{ $tautanTukar }}" wire:navigate>Mengajar di luar jadwal</a>
        @endif

        @if ($dibuka !== [])
            <div class="judul-bagian">Jurnal yang dibuka</div>
            <div class="daftar">
                @foreach ($dibuka as $satu)
                    <div class="kartu">
                        <div class="jam">{{ $satu['waktu'] }}</div>
                        <div class="sasaran">{{ $satu['kelas'] }}</div>
                        <div class="keterangan">
                            {{ $satu['batas'] }}
                            · <a class="tautan" href="{{ $satu['tautan'] }}" wire:navigate>Isi jurnal</a>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</x-filament-panels::page>
