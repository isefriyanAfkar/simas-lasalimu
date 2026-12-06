@php
    use App\Domains\Academic\Enums\JenisSlotJam;
    use App\Domains\Academic\Services\RosterService;
    use App\Domains\Foundation\Enums\Hari;
    use App\Filament\Pages\KelolaRosterPelajaran;
@endphp

<x-filament-panels::page>
    <style>
        .susun-roster .saringan { display: flex; flex-wrap: wrap; gap: 1rem; align-items: center; margin-bottom: 1rem; }
        .susun-roster .saringan select, .susun-roster .saringan input { border: 1px solid rgb(209 213 219); border-radius: 0.375rem; padding: 0.25rem 0.5rem; }
        .susun-roster .tata { display: flex; flex-wrap: wrap; gap: 1.5rem; align-items: flex-start; }
        .susun-roster .wadah-kisi { overflow-x: auto; flex: 1 1 40rem; }
        .susun-roster table.kisi { border-collapse: collapse; font-size: 0.8rem; }
        .susun-roster .kisi th, .susun-roster .kisi td { border: 1px solid rgb(229 231 235); padding: 0.2rem 0.35rem; text-align: center; vertical-align: top; min-width: 4.5rem; }
        .susun-roster .kisi th.jam { text-align: left; white-space: nowrap; min-width: 5.5rem; }
        .susun-roster .kisi tr.kisi-hari th { text-align: left; background: rgb(243 244 246); text-transform: uppercase; letter-spacing: 0.05em; }
        .susun-roster .kisi tr.kisi-pemisah td { background: rgb(249 250 251); color: rgb(107 114 128); font-style: italic; text-align: left; }
        .susun-roster .kisi td.kisi-bentrok { background: rgb(254 226 226); color: rgb(153 27 27); font-weight: 600; }
        .susun-roster .kisi td.kisi-mc { background: repeating-linear-gradient(45deg, rgb(237 233 254), rgb(237 233 254) 4px, rgb(221 214 254) 4px, rgb(221 214 254) 8px); color: rgb(91 33 182); }
        .susun-roster .kisi .isi { display: flex; justify-content: center; gap: 0.25rem; white-space: nowrap; }
        .susun-roster .kisi button { color: rgb(107 114 128); }
        .susun-roster .kisi button.tambah { width: 100%; }
        .susun-roster .panel { flex: 0 1 18rem; border: 1px solid rgb(229 231 235); border-radius: 0.5rem; padding: 0.75rem; font-size: 0.85rem; }
        .susun-roster .panel h3 { font-weight: 600; margin-bottom: 0.5rem; }
        .susun-roster .panel h4 { font-weight: 600; margin-top: 0.5rem; }
    </style>

    <div class="susun-roster" wire:poll.60s>
        <div class="saringan">
            <label>
                Semester
                <select wire:model.live="semester">
                    @foreach ($opsiSemester as $id => $label)
                        <option value="{{ $id }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>

            @if ($draf !== null)
                <label>
                    Jadwal jam acuan
                    <input type="date" wire:model.live="acuan" />
                </label>
            @endif
        </div>

        @if ($pesanKosong !== null)
            <p>{{ $pesanKosong }}</p>

            @if ($draf === null && $opsiSemester !== [])
                <x-filament::button tag="a" :href="KelolaRosterPelajaran::getUrl()" class="mt-2">
                    Buka Roster Pelajaran
                </x-filament::button>
            @endif
        @else
            <h2 class="text-lg font-semibold mb-2">{{ $judul }}</h2>

            <div class="tata">
                <div class="wadah-kisi">
                    @php
                        $jumlahKolom = 1 + array_sum(array_map(fn (array $satu): int => count($satu['rombel']) + ($satu['pilihan'] ? 1 : 0), $kolom));
                    @endphp

                    @if ($hari === [])
                        <p>Jadwal jam mingguan pada tanggal acuan belum punya hari berpelajaran. Atur di halaman Jadwal Jam Pelajaran.</p>
                    @else
                        <table class="kisi">
                            <thead>
                                <tr>
                                    <th class="jam" rowspan="2">Jam</th>
                                    @foreach ($kolom as $satu)
                                        <th colspan="{{ count($satu['rombel']) + ($satu['pilihan'] ? 1 : 0) }}">Kelas {{ $satu['tingkat']->label() }}</th>
                                    @endforeach
                                </tr>
                                <tr>
                                    @foreach ($kolom as $satu)
                                        @foreach ($satu['rombel'] as $rombel)
                                            <th>{{ $rombel->nama }}</th>
                                        @endforeach
                                        @if ($satu['pilihan'])
                                            <th>Pilihan {{ $satu['tingkat']->label() }}</th>
                                        @endif
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($hari as $nilaiHari => $hariPelajaran)
                                    @php
                                        $hariIni = Hari::from($nilaiHari);
                                    @endphp
                                    <tr class="kisi-hari">
                                        <th colspan="{{ $jumlahKolom }}">{{ $hariIni->label() }}</th>
                                    </tr>

                                    @foreach ($hariPelajaran->slot as $slot)
                                        @if ($slot->jenis !== JenisSlotJam::Pelajaran || $slot->jamKe === null)
                                            <tr class="kisi-pemisah">
                                                <td colspan="{{ $jumlahKolom }}">{{ $slot->jenis->label() }} {{ $this->jam($slot->mulai) }}–{{ $this->jam($slot->selesai) }}</td>
                                            </tr>
                                        @else
                                            <tr wire:key="sel-{{ $nilaiHari }}-{{ $slot->jamKe }}">
                                                <th class="jam">{{ $slot->jamKe }} · {{ $this->jam($slot->mulai) }}</th>

                                                @foreach ($kolom as $satu)
                                                    @foreach ($satu['rombel'] as $rombel)
                                                        @php
                                                            $kunci = RosterService::kunciSel($hariIni, $slot->jamKe, $rombel);
                                                            $isi = $roster->rombelDi($hariIni, $slot->jamKe, (int) $rombel->getKey());
                                                            $mc = $roster->movingClass($hariIni, $slot->jamKe, (int) $rombel->getKey());
                                                        @endphp
                                                        @include('filament.pages.susun-roster.sel', ['kolomSel' => 'r'.$rombel->getKey()])
                                                    @endforeach

                                                    @if ($satu['pilihan'])
                                                        @php
                                                            $kunci = RosterService::kunciSel($hariIni, $slot->jamKe, $satu['tingkat']);
                                                            $isi = $roster->kelompokDi($hariIni, $slot->jamKe, $satu['tingkat']);
                                                            $mc = [];
                                                        @endphp
                                                        @include('filament.pages.susun-roster.sel', ['kolomSel' => 't'.$satu['tingkat']->value])
                                                    @endif
                                                @endforeach
                                            </tr>
                                        @endif
                                    @endforeach
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>

                <aside class="panel">
                    <h3>Belum terjadwal</h3>

                    @forelse ($belum as $kelompokBelum => $daftar)
                        <h4>{{ $kelompokBelum }}</h4>
                        <ul>
                            @foreach ($daftar as $kurang)
                                <li>{{ $kurang->teks() }}</li>
                            @endforeach
                        </ul>
                    @empty
                        <p>Semua penugasan dan kelompok sudah mendapat jam sesuai JP-nya.</p>
                    @endforelse
                </aside>
            </div>
        @endif
    </div>
</x-filament-panels::page>
