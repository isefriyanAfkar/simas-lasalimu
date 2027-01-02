<nav class="akses" id="akses-cepat" aria-label="Akses cepat">
    <ul>
        @foreach ($aksesCepat as $kartu)
            <li>
                <a href="{{ $kartu['tautan'] }}" @class(['utama' => $kartu['tautan'] === '#pendaftaran'])>
                    <strong>{{ $kartu['judul'] }}</strong>
                    <span>{{ $kartu['teks'] }}</span>
                </a>
            </li>
        @endforeach
    </ul>
</nav>
