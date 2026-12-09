{{--
    Isi jurnal (panel guru), dirancang untuk layar HP (sekitar 390 px):
    satu kolom. Semua siswa dianggap hadir; siswa bertanda (sakit, izin,
    belum masuk gerbang) di atas. Logika dan penyimpanan di IsiJurnal dan
    JurnalMengajarService.
--}}
<x-filament-panels::page>
    <style>
        .isi-jurnal { display: flex; flex-direction: column; gap: 1rem; max-width: 36rem; }
        .isi-jurnal .kembali { font-size: 0.875rem; color: rgb(180 83 9); }
        .isi-jurnal .kepala .sasaran { font-weight: 600; font-size: 1.05rem; }
        .isi-jurnal .kepala .jam { color: rgb(75 85 99); font-size: 0.9rem; }
        .isi-jurnal .bagian { border: 1px solid rgb(229 231 235); border-radius: 0.75rem; padding: 0.9rem 1rem; background: white; display: flex; flex-direction: column; gap: 0.5rem; }
        .isi-jurnal .judul-bagian { font-weight: 600; }
        .isi-jurnal .petunjuk { color: rgb(107 114 128); font-size: 0.85rem; }
        .isi-jurnal .pilihan { display: flex; flex-direction: column; gap: 0.35rem; }
        .isi-jurnal label.opsi { display: flex; gap: 0.5rem; align-items: center; }
        .isi-jurnal input[type=text], .isi-jurnal textarea, .isi-jurnal select { width: 100%; border: 1px solid rgb(209 213 219); border-radius: 0.5rem; padding: 0.45rem 0.6rem; background: white; }
        .isi-jurnal .siswa { display: flex; justify-content: space-between; align-items: center; gap: 0.75rem; padding: 0.45rem 0; border-top: 1px solid rgb(243 244 246); }
        .isi-jurnal .siswa:first-child { border-top: 0; }
        .isi-jurnal .siswa .nama { font-weight: 500; }
        .isi-jurnal .siswa .penanda { color: rgb(180 83 9); font-size: 0.8rem; }
        .isi-jurnal .siswa select { width: 9.5rem; flex: none; }
        .isi-jurnal .galat { color: rgb(220 38 38); font-size: 0.85rem; }
        .isi-jurnal .foto-tersimpan { max-width: 12rem; border-radius: 0.5rem; }
        .isi-jurnal .tombol { background: rgb(217 119 6); color: white; font-weight: 600; border-radius: 0.5rem; padding: 0.7rem 1rem; width: 100%; }
        .isi-jurnal .tombol[disabled] { opacity: 0.6; }
    </style>

    <div class="isi-jurnal">
        <a class="kembali" href="{{ $kembali }}" wire:navigate>← Hari ini</a>

        @if ($blokPertemuan === null)
            <div class="bagian">Jam ini bukan jam mengajar Anda hari ini.</div>
        @else
            <div class="kepala">
                <div class="sasaran">{{ $blokPertemuan->label() }}</div>
                <div class="jam">{{ $blokPertemuan->jam() }} · {{ $blokPertemuan->pukul() }}</div>
            </div>

            @error('blok') <div class="galat">{{ $message }}</div> @enderror

            <form wire:submit="simpan" class="isi-jurnal">
                <div class="bagian">
                    <div class="judul-bagian">Pertemuan</div>
                    <div class="pilihan">
                        <label class="opsi"><input type="radio" wire:model.live="status" value="terlaksana"> Terlaksana</label>
                        <label class="opsi"><input type="radio" wire:model.live="status" value="tidak_terlaksana"> Tidak terlaksana</label>
                    </div>
                    @error('status') <div class="galat">{{ $message }}</div> @enderror
                </div>

                @if ($terlaksana)
                    <div class="bagian">
                        <div class="judul-bagian">Kehadiran · {{ $ringkasan }}</div>
                        <div class="petunjuk">Semua siswa dianggap hadir. Ubah siswa yang tidak hadir.</div>
                        @error('kehadiran') <div class="galat">{{ $message }}</div> @enderror
                        <div>
                            @foreach ($peserta as $satu)
                                <div class="siswa" wire:key="siswa-{{ $satu->siswa->getKey() }}">
                                    <div>
                                        <div class="nama">{{ $namaPeserta($satu) }}</div>
                                        @if ($satu->penanda !== null)
                                            <div class="penanda">{{ $satu->penanda->keterangan() }}</div>
                                        @endif
                                        @error('kehadiran.'.$satu->siswa->getKey()) <div class="galat">{{ $message }}</div> @enderror
                                    </div>
                                    <select wire:model.live="kehadiran.{{ $satu->siswa->getKey() }}" aria-label="Kehadiran {{ $namaPeserta($satu) }}">
                                        @foreach ($pilihanStatus as $nilai => $label)
                                            <option value="{{ $nilai }}">{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    <div class="bagian">
                        <label class="judul-bagian" for="materi">Materi *</label>
                        <textarea id="materi" rows="3" wire:model="materi" maxlength="2000"></textarea>
                        @error('materi') <div class="galat">{{ $message }}</div> @enderror
                    </div>

                    <div class="bagian">
                        <label class="judul-bagian" for="foto">Foto bukti mengajar *</label>
                        @if ($fotoTersimpan !== null)
                            <img class="foto-tersimpan" src="{{ $fotoTersimpan }}" alt="Foto bukti yang tersimpan">
                            <div class="petunjuk">Pilih foto baru hanya kalau ingin menggantinya.</div>
                        @endif
                        <input id="foto" type="file" accept="image/jpeg,image/png,image/webp" wire:model="foto">
                        <div class="petunjuk" wire:loading wire:target="foto">Mengunggah foto…</div>
                        @if ($foto)
                            <div class="petunjuk">Foto baru terlampir.</div>
                        @endif
                        <div class="petunjuk">JPG, PNG, atau WebP, paling besar 15 MB.</div>
                        @error('foto') <div class="galat">{{ $message }}</div> @enderror
                    </div>
                @else
                    <div class="bagian">
                        <label class="judul-bagian" for="alasan">Alasan *</label>
                        <select id="alasan" wire:model.live="alasan">
                            <option value="">Pilih alasan</option>
                            @foreach ($pilihanAlasan as $nilai => $label)
                                <option value="{{ $nilai }}">{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('alasan') <div class="galat">{{ $message }}</div> @enderror
                        <label class="judul-bagian" for="keterangan-alasan">Keterangan</label>
                        <input id="keterangan-alasan" type="text" wire:model="keteranganAlasan" maxlength="500">
                        @error('keterangan_alasan') <div class="galat">{{ $message }}</div> @enderror
                    </div>
                @endif

                <button type="submit" class="tombol" wire:loading.attr="disabled" wire:target="simpan,foto">Simpan jurnal</button>
                <div class="petunjuk">Bisa diubah sampai pukul 23.59 hari ini.</div>
            </form>
        @endif
    </div>
</x-filament-panels::page>
