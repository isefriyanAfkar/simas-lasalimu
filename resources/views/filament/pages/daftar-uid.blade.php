<x-filament-panels::page>
    <style>
        .daftar-uid .tab { display: flex; gap: 0.5rem; margin-bottom: 1rem; }
        .daftar-uid button.pilih-mode { border: 1px solid rgb(209 213 219); border-radius: 0.375rem; padding: 0.25rem 0.9rem; }
        .daftar-uid button.pilih-mode.aktif { background: rgb(37 99 235); color: white; border-color: rgb(37 99 235); }
        .daftar-uid .baris-isian { display: flex; flex-wrap: wrap; gap: 0.75rem; align-items: center; margin-bottom: 0.75rem; }
        .daftar-uid input[type=text], .daftar-uid select { border: 1px solid rgb(209 213 219); border-radius: 0.375rem; padding: 0.4rem 0.6rem; background: transparent; }
        .daftar-uid .kolom-bacaan { width: 100%; max-width: 32rem; font-size: 1.25rem; }
        .daftar-uid .galat { color: rgb(220 38 38); margin: 0.25rem 0 0.75rem; font-weight: 600; }
        .daftar-uid .berhasil { color: rgb(21 128 61); margin: 0.5rem 0; font-weight: 600; }
        .daftar-uid .terpilih { display: flex; gap: 1.25rem; align-items: center; border: 2px solid rgb(37 99 235); border-radius: 1rem; padding: 1rem 1.5rem; margin: 1rem 0; }
        .daftar-uid .terpilih .foto { width: 9rem; height: 9rem; border-radius: 0.75rem; object-fit: cover; background: rgb(226 232 240); }
        .daftar-uid .terpilih .inisial { width: 9rem; height: 9rem; border-radius: 0.75rem; background: rgb(226 232 240); color: rgb(71 85 105); display: flex; align-items: center; justify-content: center; font-size: 3.5rem; font-weight: 700; }
        .daftar-uid .terpilih .nama { font-size: 2.25rem; font-weight: 800; line-height: 1.1; }
        .daftar-uid .terpilih .keterangan { font-size: 1.1rem; color: rgb(107 114 128); }
        .daftar-uid .tawaran { border: 2px solid rgb(217 119 6); border-radius: 0.75rem; padding: 1rem 1.25rem; margin: 1rem 0; }
        .daftar-uid .tawaran p { margin: 0.25rem 0; }
        .daftar-uid .tawaran .tombol { display: flex; gap: 0.5rem; margin-top: 0.75rem; }
        .daftar-uid button.tombol-utama { background: rgb(37 99 235); color: white; border-radius: 0.375rem; padding: 0.4rem 1rem; }
        .daftar-uid button.tombol-biasa { border: 1px solid rgb(209 213 219); border-radius: 0.375rem; padding: 0.4rem 1rem; }
        .daftar-uid table { width: 100%; border-collapse: collapse; font-size: 0.9rem; margin-top: 0.75rem; }
        .daftar-uid th, .daftar-uid td { padding: 0.4rem 0.75rem; border-bottom: 1px solid rgb(229 231 235 / 0.6); text-align: left; }
        .daftar-uid tr.dipilih { background: rgb(219 234 254 / 0.6); }
        .daftar-uid .hasil-cari { list-style: none; padding: 0; margin: 0 0 0.75rem; }
        .daftar-uid .hasil-cari button { display: block; width: 100%; text-align: left; padding: 0.35rem 0.6rem; border-bottom: 1px solid rgb(229 231 235 / 0.6); }
    </style>

    <div class="daftar-uid">
        <div class="tab">
            <button type="button" class="pilih-mode {{ $this->mode === 'siswa' ? 'aktif' : '' }}" wire:click="$set('mode', 'siswa')">Siswa</button>
            <button type="button" class="pilih-mode {{ $this->mode === 'ptk' ? 'aktif' : '' }}" wire:click="$set('mode', 'ptk')">Guru dan staf</button>
        </div>

        @if ($this->mode === 'siswa')
            <div class="baris-isian">
                <label>Rombel
                    <select wire:model.live="rombelId">
                        <option value="">Pilih rombel</option>
                        @foreach ($opsiRombel as $id => $nama)
                            <option value="{{ $id }}">{{ $nama }}</option>
                        @endforeach
                    </select>
                </label>
                @if ($namaRombel !== null)
                    <button type="button" class="tombol-biasa" wire:click="lanjutKeBerikutnya">Lanjut ke siswa berikutnya yang belum punya UID</button>
                @endif
            </div>
        @endif

        @if ($this->mode === 'ptk' || $namaRombel !== null)
            <div class="baris-isian">
                <label>{{ $this->mode === 'siswa' ? 'Cari siswa (nama atau NIS)' : 'Cari guru atau staf (nama atau NIP)' }}
                    <input type="text" wire:model.live.debounce.300ms="cari" autocomplete="off">
                </label>
            </div>
            @error('cari')
                <p class="galat">{{ $message }}</p>
            @enderror
            @if ($hasilCari !== [])
                <ul class="hasil-cari">
                    @foreach ($hasilCari as $id => $label)
                        <li><button type="button" wire:click="pilihPemegang({{ $id }})">{{ $label }}</button></li>
                    @endforeach
                </ul>
            @elseif (trim($this->cari) !== '')
                <p>Tidak ada yang cocok.</p>
            @endif

            @if ($pemegang !== null)
                <div class="terpilih">
                    @if ($pemegang['foto'] !== null)
                        <img class="foto" src="{{ $pemegang['foto'] }}" alt="Foto {{ $pemegang['nama'] }}">
                    @else
                        <div class="inisial" aria-hidden="true">{{ mb_strtoupper(mb_substr($pemegang['nama'], 0, 1)) }}</div>
                    @endif
                    <div>
                        <div class="nama">{{ $pemegang['nama'] }}</div>
                        <div class="keterangan">{{ $pemegang['keterangan'] }}</div>
                    </div>
                </div>
            @elseif ($this->mode === 'siswa')
                <p>Pindai QR stiker siswa, atau pilih dari daftar, untuk memilih siswa.</p>
            @else
                <p>Cari guru atau staf, lalu pilih namanya.</p>
            @endif

            @if ($this->tawaran !== null)
                <div class="tawaran">
                    <p><strong>{{ $this->tawaran['jenisLabel'] }}?</strong></p>
                    <p>Untuk: <strong>{{ $this->tawaran['nama'] }}</strong></p>
                    <p>UID baru: <strong>{{ $this->tawaran['uidBaru'] }}</strong></p>
                    @if ($this->tawaran['pemilikLama'] !== null)
                        <p>UID ini masih tercatat atas {{ $this->tawaran['pemilikLama'] }} (status {{ $this->tawaran['statusPemilikLama'] }}); akan dipindahkan.</p>
                    @endif
                    @if ($this->tawaran['uidLama'] !== null)
                        <p>UID lama {{ $this->tawaran['nama'] }}: <strong>{{ $this->tawaran['uidLama'] }}</strong>; akan diganti.</p>
                    @endif
                    <div class="tombol">
                        <button type="button" class="tombol-utama" wire:click="konfirmasi">Konfirmasi</button>
                        <button type="button" class="tombol-biasa" wire:click="batal">Batal</button>
                    </div>
                </div>
            @endif

            <div>
                <label>Bacaan (tempelkan kartu RFID atau pindai QR stiker, lalu Enter)
                    <input
                        id="kolom-bacaan"
                        class="kolom-bacaan"
                        type="text"
                        autocomplete="off"
                        autofocus
                        wire:model="bacaan"
                        wire:keydown.enter="kirimBacaan"
                    >
                </label>
                @error('bacaan')
                    <p class="galat">{{ $message }}</p>
                @enderror
            </div>

            @if ($this->pesanBerhasil !== null)
                <p class="berhasil">{{ $this->pesanBerhasil }}</p>
            @endif

            @if ($this->selesai && $this->mode === 'siswa')
                @if ($belumPunyaUid === 0)
                    <p class="berhasil">Selesai. Semua siswa di rombel {{ $namaRombel }} sudah punya UID.</p>
                @else
                    <p>Akhir daftar tercapai. Masih ada {{ $belumPunyaUid }} siswa yang belum punya UID; tekan "Lanjut ke siswa berikutnya yang belum punya UID" untuk mengulang dari awal daftar.</p>
                @endif
            @endif

            @if ($this->mode === 'siswa')
                <table>
                    <thead>
                        <tr>
                            <th>Nama</th>
                            <th>NIS</th>
                            <th>UID</th>
                            <th>QR</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($daftar as $baris)
                            <tr wire:key="siswa-{{ $baris->siswaId }}" class="{{ $this->pemegangId === $baris->siswaId ? 'dipilih' : '' }}">
                                <td>{{ $baris->nama }}</td>
                                <td>{{ $baris->nis }}</td>
                                <td>{{ $baris->uidAktif ?? 'Belum ada UID' }}</td>
                                <td>{{ $baris->punyaQrAktif ? 'Ada' : 'Belum ada' }}</td>
                                <td><button type="button" class="tombol-biasa" wire:click="pilihPemegang({{ $baris->siswaId }})">Pilih</button></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        @endif
    </div>
</x-filament-panels::page>
