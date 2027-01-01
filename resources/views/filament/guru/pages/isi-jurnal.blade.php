{{--
    Isi jurnal (panel guru), dirancang untuk layar HP (sekitar 390 px):
    satu kolom. Semua siswa dianggap hadir; siswa bertanda (sakit, izin,
    belum masuk gerbang) di atas. Isi blok dari $tampilan (dibaca sekali
    saat halaman dibuka). Logika dan penyimpanan di IsiJurnal dan
    JurnalMengajarService; ringkasan kehadiran, draf lokal, kirim ulang, dan
    pindai kartu di isi-jurnal/skrip (kamera dari kamera kios).
--}}
<x-filament-panels::page>
    {{-- Pembaca QR kamera (ponyfill dan logika kamera), dilayani server ini (public/vendor/kios-qr/README.md). --}}
    @include('filament.kamera-qr.skrip', ['sekaliNavigasi' => true])
    @include('filament.guru.pages.isi-jurnal.skrip')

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
        .isi-jurnal .siswa .status-tetap { width: 9.5rem; flex: none; font-weight: 600; color: rgb(75 85 99); }
        .isi-jurnal .galat { color: rgb(220 38 38); font-size: 0.85rem; }
        .isi-jurnal .foto-tersimpan { max-width: 12rem; border-radius: 0.5rem; }
        .isi-jurnal .foto-terpilih { display: flex; flex-direction: column; gap: 0.35rem; }
        .isi-jurnal .tombol-foto { text-align: center; cursor: pointer; }
        .isi-jurnal .tautan-galeri { align-self: center; font-size: 0.875rem; color: rgb(180 83 9); text-decoration: underline; cursor: pointer; }
        .isi-jurnal .input-tersembunyi { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; opacity: 0; }
        .isi-jurnal .tombol { background: rgb(217 119 6); color: white; font-weight: 600; border-radius: 0.5rem; padding: 0.7rem 1rem; width: 100%; }
        .isi-jurnal .tombol[disabled] { opacity: 0.6; }
        .isi-jurnal .tombol-kedua { border: 1px solid rgb(217 119 6); color: rgb(180 83 9); font-weight: 600; border-radius: 0.5rem; padding: 0.55rem 1rem; background: white; }
        .isi-jurnal .tombol-kedua[disabled] { opacity: 0.6; }
        .isi-jurnal .pemberitahuan { border-color: rgb(252 211 77); background: rgb(255 251 235); }
        .isi-jurnal .kamera-jurnal { width: 100%; max-height: 16rem; border-radius: 0.5rem; background: black; object-fit: cover; }
        .isi-jurnal [x-cloak] { display: none !important; }
    </style>

    <div class="isi-jurnal">
        <a class="kembali" href="{{ $kembali }}" wire:navigate>← Hari ini</a>

        @if ($tampilan === [])
            <div class="bagian">Jam ini bukan jam mengajar Anda hari ini.</div>
        @else
            <div class="kepala">
                <div class="sasaran">{{ $tampilan['label'] }}</div>
                <div class="jam">{{ $tampilan['jam'] }} · {{ $tampilan['pukul'] }}</div>
                @if ($tukar !== '')
                    <div class="jam">Di luar jadwal · Ganti {{ $tampilan['asli'] ?? 'jam asli yang dipilih' }}</div>
                @endif
            </div>

            @foreach (['tanggal', 'blok', 'sasaran', 'jam_mulai_ke', 'asli_tanggal', 'asli_blok'] as $isian)
                @error($isian) <div class="galat">{{ $message }}</div> @enderror
            @endforeach

            <form wire:submit="simpan" class="isi-jurnal"
                data-draf="{{ $kunciDraf }}"
                data-versi="{{ $versiDraf }}"
                data-wasm="{{ asset('vendor/kios-qr/zxing-wasm-3.1.8.reader.wasm') }}"
                data-pesan-foto="{{ \App\Filament\Guru\Pages\IsiJurnal::PESAN_GAGAL_TERKIRIM }}"
                x-data="jurnalGuru($el.dataset)"
                x-on:input.debounce.400ms="simpanDraf()"
                x-on:change="simpanDraf()"
            >
                <div class="bagian pemberitahuan" x-show="draf !== null" x-cloak>
                    <div x-text="draf"></div>
                    <button type="button" class="tombol-kedua" x-on:click="buangDraf()">Buang draf</button>
                </div>

                @if ($tukar === '')
                    <div class="bagian">
                        <div class="judul-bagian">Pertemuan</div>
                        <div class="pilihan">
                            <label class="opsi"><input type="radio" wire:model.live="status" value="terlaksana"> Terlaksana</label>
                            <label class="opsi"><input type="radio" wire:model.live="status" value="tidak_terlaksana"> Tidak terlaksana</label>
                        </div>
                        @error('status') <div class="galat">{{ $message }}</div> @enderror
                    </div>
                @endif

                @if ($terlaksana)
                    <div class="bagian">
                        <div class="judul-bagian">Pindai kartu siswa</div>
                        <div class="petunjuk">Arahkan kamera ke QR kartu siswa; pemiliknya ditandai hadir.</div>
                        <button type="button" class="tombol-kedua" x-on:click="tombolKamera()" x-text="kamera.status === 'mati' ? 'Nyalakan kamera' : 'Matikan kamera'">Nyalakan kamera</button>
                        <div class="galat" x-show="kamera.pesan" x-text="kamera.pesan" x-cloak></div>
                        <div class="galat" x-show="pesanPindai" x-text="pesanPindai" x-cloak></div>
                        <div wire:ignore>
                            <video class="kamera-jurnal" x-ref="video" x-show="kamera.status === 'menyala' || kamera.status === 'memuat'" playsinline muted x-cloak></video>
                        </div>
                    </div>

                    <div class="bagian" x-data="jurnalKehadiran()" x-on:change="hitung()" x-on:jurnal-hitung-ulang.window="hitung()">
                        <div class="judul-bagian">Kehadiran · <span x-text="ringkasan">{{ $ringkasanAwal }}</span></div>
                        <div class="petunjuk">Semua siswa dianggap hadir. Ubah siswa yang tidak hadir.</div>
                        @error('kehadiran') <div class="galat">{{ $message }}</div> @enderror
                        <div>
                            @foreach ($tampilan['peserta'] as $satu)
                                <div class="siswa" wire:key="siswa-{{ $satu['id'] }}">
                                    <div>
                                        <div class="nama">{{ $satu['nama'] }}</div>
                                        @if ($satu['penanda'] !== null)
                                            <div class="penanda">{{ $satu['penanda'] }}</div>
                                        @endif
                                        @error('kehadiran.'.$satu['id']) <div class="galat">{{ $message }}</div> @enderror
                                    </div>
                                    @if ($satu['skorsing'])
                                        <span class="status-tetap" data-skorsing>Skorsing</span>
                                    @else
                                        <select data-kehadiran data-siswa="{{ $satu['id'] }}" wire:model="kehadiran.{{ $satu['id'] }}" aria-label="Kehadiran {{ $satu['nama'] }}">
                                            @foreach ($pilihanStatus as $nilai => $label)
                                                <option value="{{ $nilai }}" @selected(($kehadiran[$satu['id']] ?? null) === $nilai)>{{ $label }}</option>
                                            @endforeach
                                        </select>
                                    @endif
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
                        <div class="judul-bagian">Foto bukti mengajar *</div>
                        @if ($tampilan['fotoTersimpan'] !== null)
                            <img class="foto-tersimpan" src="{{ $tampilan['fotoTersimpan'] }}" alt="Foto bukti yang tersimpan">
                            <div class="petunjuk">Ambil atau pilih foto baru hanya kalau ingin menggantinya.</div>
                        @endif
                        @if ($foto)
                            <div class="foto-terpilih">
                                @if ($foto->isPreviewable())
                                    <img class="foto-tersimpan" src="{{ $foto->temporaryUrl() }}" alt="Pratinjau foto terpilih">
                                @endif
                                <div>Foto terpilih: <strong>{{ $foto->getClientOriginalName() }}</strong></div>
                                <div class="petunjuk">Ganti foto dengan Ambil foto atau pilih dari galeri.</div>
                            </div>
                        @endif
                        {{-- Dua input mengisi properti foto yang sama. capture membuka kamera belakang langsung; tanpa capture, Chrome Android membuka galeri (pemilih foto). --}}
                        <label class="tombol-kedua tombol-foto" for="foto-kamera">Ambil foto</label>
                        <input id="foto-kamera" type="file" class="input-tersembunyi" accept="image/jpeg,image/png,image/webp" capture="environment" wire:model="foto">
                        <label class="tautan-galeri" for="foto-galeri">atau pilih dari galeri</label>
                        <input id="foto-galeri" type="file" class="input-tersembunyi" accept="image/jpeg,image/png,image/webp" wire:model="foto">
                        <div class="petunjuk">Kamera tidak terbuka? Pakai pilih dari galeri.</div>
                        {{-- Penanda dan pesan gagal unggahan diatur jurnalGuru (isi-jurnal/skrip), bukan wire:loading: unggahan yang macet karena sambungan putus dibatalkan di browser. Pesan galat foto tampil satu kali. --}}
                        <div class="petunjuk" data-mengunggah x-show="mengunggah" x-cloak>Mengunggah foto…</div>
                        <div class="petunjuk">JPG, PNG, atau WebP, paling besar 15 MB.</div>
                        <div class="galat" x-show="pesanFoto !== null" x-text="pesanFoto" x-cloak></div>
                        <div x-show="pesanFoto === null">
                            @error('foto') <div class="galat">{{ $message }}</div> @enderror
                        </div>
                    </div>
                @else
                    <div class="bagian">
                        <label class="judul-bagian" for="alasan">Alasan *</label>
                        @if ($tampilan['alasanSistem'] !== null)
                            <div class="petunjuk">Ditandai sistem: {{ $tampilan['alasanSistem'] }}. Pilih alasan lain atau isi sebagai terlaksana.</div>
                        @endif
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

                <div class="bagian pemberitahuan" x-show="belumTerkirim !== null" x-cloak>
                    <div x-text="belumTerkirim"></div>
                    <button type="button" class="tombol-kedua" x-on:click="kirimUlang()" wire:loading.attr="disabled" wire:target="simpan" x-bind:disabled="mengunggah">Kirim ulang</button>
                </div>
                <button type="submit" class="tombol" wire:loading.attr="disabled" wire:target="simpan" x-bind:disabled="mengunggah">Simpan jurnal</button>
                @if ($tukar === '')
                    <div class="petunjuk">Terlaksana bisa disimpan mulai pukul {{ $tampilan['terlaksanaMulai'] }} sampai 23.59 hari ini. Tidak terlaksana bisa disimpan kapan saja hari ini.</div>
                @else
                    <div class="petunjuk">Bisa disimpan mulai pukul {{ $tampilan['terlaksanaMulai'] }} sampai 23.59 hari ini.</div>
                @endif
            </form>
        @endif
    </div>
</x-filament-panels::page>
