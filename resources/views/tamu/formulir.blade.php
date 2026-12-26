{{--
    Formulir publik buku tamu. Data: $daftarJenis (semua JenisTamu),
    $jenisTerpilih (JenisTamu atau null), $namaSekolah, $isian (isian kiriman
    yang ditolak, dari permintaan itu sendiri, bukan sesi), $errors. Semua
    isian dicetak lewat {{ }}. Skrip kecil di bawah hanya menampilkan kolom sesuai
    pilihan "Saya datang sebagai"; aturan sebenarnya diperiksa di server.
--}}
@extends('tamu.kerangka')

@section('isi')
    <form class="kartu" method="POST" action="{{ route('tamu.kirim') }}" novalidate>
        @csrf

        @error('formulir')
            <div class="galat-umum" role="alert">{{ $message }}</div>
        @enderror

        @if ($errors->any() && ! $errors->has('formulir'))
            <div class="galat-umum" role="alert">Ada isian yang perlu diperbaiki. Periksa tulisan merah di bawah.</div>
        @endif

        <fieldset class="pilihan">
            <legend>Saya datang sebagai</legend>
            @foreach ($daftarJenis as $jenis)
                <label>
                    <input type="radio" name="jenis" value="{{ $jenis->value }}" @checked($jenisTerpilih === $jenis) required>
                    <span>{{ $jenis->label() }}</span>
                </label>
            @endforeach
            @error('jenis')<p class="galat">{{ $message }}</p>@enderror
        </fieldset>

        <div class="kolom">
            <label for="nama">Nama Anda</label>
            <input type="text" id="nama" name="nama" maxlength="100" value="{{ $isian['nama'] ?? '' }}" autocomplete="name" required>
            @error('nama')<p class="galat">{{ $message }}</p>@enderror
        </div>

        <div class="kolom" data-untuk="bukan-orang-tua">
            <label for="asal">Asal atau instansi</label>
            <input type="text" id="asal" name="asal" maxlength="150" value="{{ $isian['asal'] ?? '' }}">
            @error('asal')<p class="galat">{{ $message }}</p>@enderror
        </div>

        <div class="kolom" data-untuk="orang-tua">
            <label for="nama_siswa">Nama siswa</label>
            <input type="text" id="nama_siswa" name="nama_siswa" maxlength="100" value="{{ $isian['nama_siswa'] ?? '' }}">
            @error('nama_siswa')<p class="galat">{{ $message }}</p>@enderror
        </div>

        <div class="kolom" data-untuk="orang-tua">
            <label for="kelas">Kelas siswa</label>
            <input type="text" id="kelas" name="kelas" maxlength="20" value="{{ $isian['kelas'] ?? '' }}" placeholder="Contoh: X-2">
            @error('kelas')<p class="galat">{{ $message }}</p>@enderror
        </div>

        <div class="kolom">
            <label for="keperluan">Keperluan</label>
            <textarea id="keperluan" name="keperluan" maxlength="500" required>{{ $isian['keperluan'] ?? '' }}</textarea>
            @error('keperluan')<p class="galat">{{ $message }}</p>@enderror
        </div>

        <div class="kolom">
            <label for="jumlah_orang">Jumlah orang yang datang</label>
            <input type="number" id="jumlah_orang" name="jumlah_orang" min="1" max="200" inputmode="numeric" value="{{ $isian['jumlah_orang'] ?? 1 }}">
            <p class="keterangan">Bila datang berombongan, cukup satu orang yang mengisi.</p>
            @error('jumlah_orang')<p class="galat">{{ $message }}</p>@enderror
        </div>

        <div class="kolom">
            <label for="nama_anggota">Nama anggota rombongan (boleh dikosongkan)</label>
            <textarea id="nama_anggota" name="nama_anggota" maxlength="1000">{{ $isian['nama_anggota'] ?? '' }}</textarea>
            @error('nama_anggota')<p class="galat">{{ $message }}</p>@enderror
        </div>

        <div class="kolom">
            <label for="nomor_hp">Nomor HP (boleh dikosongkan)</label>
            <input type="tel" id="nomor_hp" name="nomor_hp" maxlength="20" inputmode="tel" value="{{ $isian['nomor_hp'] ?? '' }}" autocomplete="tel">
            @error('nomor_hp')<p class="galat">{{ $message }}</p>@enderror
        </div>

        <div class="kolom">
            <label for="saran">Saran (boleh dikosongkan)</label>
            <textarea id="saran" name="saran" maxlength="1000">{{ $isian['saran'] ?? '' }}</textarea>
            @error('saran')<p class="galat">{{ $message }}</p>@enderror
        </div>

        <div class="jebakan" aria-hidden="true">
            <label for="situs_web">Situs web (jangan diisi)</label>
            <input type="text" id="situs_web" name="situs_web" tabindex="-1" autocomplete="off">
        </div>

        <button type="submit">Kirim</button>
    </form>

    <script>
        (function () {
            function atur() {
                var terpilih = document.querySelector('input[name="jenis"]:checked');
                var orangTua = terpilih !== null && terpilih.value === 'orang_tua';

                document.querySelectorAll('[data-untuk]').forEach(function (kolom) {
                    kolom.hidden = (kolom.getAttribute('data-untuk') === 'orang-tua') !== orangTua;
                });
            }

            document.querySelectorAll('input[name="jenis"]').forEach(function (radio) {
                radio.addEventListener('change', atur);
            });
            atur();
        })();
    </script>
@endsection
