@php
    // Enam layanan SIMAS. Jalur ikon mengikuti gambar di berkas desain.
    $layanan = [
        [
            'judul' => 'Presensi Gerbang',
            'teks' => 'Kehadiran datang dan pulang dicatat dengan kartu di gerbang.',
            'ikon' => 'M10 12h32a5 5 0 0 1 5 5v19a5 5 0 0 1-5 5H10a5 5 0 0 1-5-5V17a5 5 0 0 1 5-5zM12.5 24a4.5 4.5 0 1 0 9 0 4.5 4.5 0 1 0-9 0M10 35c1-4 13-4 14 0M31 22h9M31 30h9',
            'tautan' => $urlMasuk,
        ],
        [
            'judul' => 'Jurnal dan Presensi Kelas',
            'teks' => 'Guru mencatat pelajaran dan kehadiran siswa di kelas.',
            'ikon' => 'M12 10h28a5 5 0 0 1 5 5v26a5 5 0 0 1-5 5H12a5 5 0 0 1-5-5V15a5 5 0 0 1 5-5zM7 21h38M17 5v9M35 5v9M16 30h20M16 38h12',
            'tautan' => $urlMasukGuru,
        ],
        [
            'judul' => 'E-POIN',
            'teks' => 'Guru BK dan pembina mencatat tata tertib dan prestasi siswa.',
            'ikon' => 'M26 5l18 7v13c0 11-8 18-18 22C16 43 8 36 8 25V12zM18 26l6 6 11-12',
            'tautan' => $urlMasukGuru,
        ],
        [
            'judul' => 'Perpustakaan',
            'teks' => 'Petugas mencatat peminjaman dan pengembalian buku.',
            'ikon' => 'M26 14c-5-5-12-6-20-5v30c8-1 15 0 20 5 5-5 12-6 20-5V9c-8-1-15 0-20 5zM26 14v30',
            'tautan' => $urlMasukGuru,
        ],
        [
            'judul' => 'Persuratan dan Dokumen',
            'teks' => 'Surat resmi sekolah ber-QR. Keasliannya diperiksa dengan memindai QR di dokumen.',
            'ikon' => 'M13 5h18l10 10v32H13zM31 5v10h10M20 25h14M20 33h14',
            'tautan' => $urlMasukGuru,
        ],
        [
            'judul' => 'Buku Tamu',
            'teks' => 'Terbuka untuk umum. Tamu mengisi sendiri dari HP.',
            'ikon' => 'M10 5h26a6 6 0 0 1 6 6v36H16a6 6 0 0 1-6-6zM10 41a6 6 0 0 1 6-6h26M19 15h14M19 23h9',
            'tautan' => $bukuTamuDibuka ? route('tamu') : null,
            'tombol' => 'Isi Buku Tamu',
        ],
    ];
@endphp
<section class="layanan" id="layanan" aria-labelledby="judul-layanan">
    <div class="wadah">
        <h2 class="judul-bagian" id="judul-layanan">Layanan digital</h2>
        <p>Akun SIMAS saat ini untuk guru dan petugas.</p>
        <ul>
            @foreach ($layanan as $nomor => $satu)
                <li>
                    <svg aria-hidden="true" width="46" height="46" viewBox="0 0 52 52" fill="none" stroke="#b3161b" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round">
                        <path d="{{ $satu['ikon'] }}" />
                    </svg>
                    <div>
                        <h3 id="layanan-{{ $nomor }}">{{ $satu['judul'] }}</h3>
                        <p>{{ $satu['teks'] }}</p>
                        @if ($satu['tautan'])
                            <a href="{{ $satu['tautan'] }}" aria-describedby="layanan-{{ $nomor }}">{{ $satu['tombol'] ?? 'Masuk SIMAS' }}</a>
                        @else
                            <span class="tutup">Sedang ditutup sementara</span>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    </div>
</section>
