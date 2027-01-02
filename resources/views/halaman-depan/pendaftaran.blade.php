<section class="daftar" id="pendaftaran">
    <div class="wadah">
        <div class="pokok">
            <div>
                <h2 class="judul-bagian">Pendaftaran siswa baru</h2>
                <p class="status">{{ $pendaftaran['status'] }}</p>
            </div>
            @if ($pendaftaran['tautan'] !== null)
                <a class="tombol-daftar" href="{{ $pendaftaran['tautan'] }}" target="_blank" rel="noopener">Informasi pendaftaran</a>
            @endif
        </div>
        @if ($pendaftaran['keterangan'] !== null)
            <p class="keterangan">{{ $pendaftaran['keterangan'] }}</p>
        @endif
    </div>
</section>
