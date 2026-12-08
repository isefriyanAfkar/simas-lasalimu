@php
    use App\Domains\Foundation\Enums\Hari;
    use App\Filament\Pages\KelolaRosterPelajaran;
@endphp

<x-filament-panels::page>
    <style>
        .lihat-jadwal .saringan { display: flex; flex-wrap: wrap; gap: 1rem; align-items: center; margin-bottom: 1rem; }
        .lihat-jadwal .saringan select { border: 1px solid rgb(209 213 219); border-radius: 0.375rem; padding: 0.25rem 0.5rem; }
        .lihat-jadwal .wadah-jadwal { overflow-x: auto; }
        .lihat-jadwal table.jadwal { border-collapse: collapse; font-size: 0.85rem; }
        .lihat-jadwal .jadwal th, .lihat-jadwal .jadwal td { border: 1px solid rgb(229 231 235); padding: 0.3rem 0.5rem; vertical-align: top; min-width: 9rem; }
        .lihat-jadwal .jadwal thead th { background: rgb(243 244 246); }
        .lihat-jadwal .jadwal th.jam { min-width: 4rem; text-align: center; }
        .lihat-jadwal .jadwal .waktu { display: block; color: rgb(107 114 128); font-size: 0.75rem; }
        .lihat-jadwal .jadwal .mc { color: rgb(91 33 182); font-style: italic; }
        .lihat-jadwal .pemberitahuan-draf { display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: center; margin-bottom: 1rem; padding: 0.6rem 0.8rem; border: 1px solid rgb(253 230 138); border-radius: 0.375rem; background: rgb(255 251 235); color: rgb(146 64 14); font-size: 0.875rem; }
    </style>

    <div class="lihat-jadwal">
        <div class="saringan">
            <label>
                Semester
                <select wire:model.live="semester">
                    @foreach ($opsiSemester as $id => $label)
                        <option value="{{ $id }}">{{ $label }}</option>
                    @endforeach
                </select>
            </label>

            @if ($opsiVersi !== [])
                <label>
                    Versi
                    <select wire:model.live="versi">
                        @foreach ($opsiVersi as $id => $label)
                            <option value="{{ $id }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>

                <label>
                    Tampilan
                    <select wire:model.live="tampilan">
                        <option value="rombel">Per rombel</option>
                        <option value="guru">Per guru</option>
                    </select>
                </label>
            @endif

            @if ($opsiPilihan !== [])
                <label>
                    {{ $tampilan === 'guru' ? 'Guru' : 'Rombel' }}
                    <select wire:model.live="pilihan">
                        @foreach ($opsiPilihan as $id => $label)
                            <option value="{{ $id }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            @endif
        </div>

        @if ($tautanDraf !== null)
            <div class="pemberitahuan-draf">
                <span>Anda melihat roster yang berlaku. Perubahan di draf belum tampil di sini.</span>
                <x-filament::link :href="$tautanDraf">Buka draf</x-filament::link>
            </div>
        @endif

        @if ($pesanKosong !== null)
            <p>{{ $pesanKosong }}</p>

            @if ($tautanRoster)
                <x-filament::button tag="a" :href="KelolaRosterPelajaran::getUrl()" class="mt-2">
                    Buka Roster Pelajaran
                </x-filament::button>
            @endif
        @elseif ($hari === [])
            <p>Jadwal jam mingguan untuk versi ini belum punya hari berpelajaran. Atur di halaman Jadwal Jam Pelajaran.</p>
        @else
            <h2 class="text-lg font-semibold mb-2">{{ $judul }}</h2>

            <div class="wadah-jadwal">
                <table class="jadwal">
                    <thead>
                        <tr>
                            <th class="jam">Jam</th>
                            @foreach ($hari as $nilaiHari => $hariPelajaran)
                                <th>{{ Hari::from($nilaiHari)->label() }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($jamKe as $nomor)
                            <tr>
                                <th class="jam">{{ $nomor }}</th>
                                @foreach ($hari as $nilaiHari => $hariPelajaran)
                                    @php
                                        $slot = collect($hariPelajaran->slot)->first(fn ($satu): bool => $satu->jamKe === $nomor);
                                    @endphp
                                    <td>
                                        @if ($slot !== null)
                                            <span class="waktu">{{ $this->jam($slot->mulai) }}–{{ $this->jam($slot->selesai) }}</span>
                                            @foreach ($this->isiSel(Hari::from($nilaiHari), $nomor) as $baris)
                                                <div @class(['mc' => str_starts_with($baris, 'Moving class')])>{{ $baris }}</div>
                                            @endforeach
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</x-filament-panels::page>
