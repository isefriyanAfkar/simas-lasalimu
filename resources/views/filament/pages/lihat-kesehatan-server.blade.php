{{--
    Kesehatan server: satu tabel, satu baris per pemeriksaan dari
    KesehatanServer::periksa (nama, nilai, tanda Cukup/Kurang/Perlu dicek,
    alasan).
--}}
<x-filament-panels::page>
    <style>
        .kesehatan-server { width: 100%; border-collapse: collapse; font-size: 0.9rem; }
        .kesehatan-server th, .kesehatan-server td { text-align: left; padding: 0.55rem 0.75rem; border-bottom: 1px solid rgb(229 231 235); vertical-align: top; }
        .kesehatan-server th { font-weight: 600; color: rgb(75 85 99); }
        .kesehatan-server .tanda { font-weight: 600; white-space: nowrap; }
        .kesehatan-server .cukup { color: rgb(21 128 61); }
        .kesehatan-server .kurang { color: rgb(220 38 38); }
        .kesehatan-server .info { color: rgb(107 114 128); }
        .kesehatan-server .alasan { color: rgb(107 114 128); }
    </style>

    <p>Nilai dibaca dari PHP yang melayani halaman web ini, bukan dari PHP baris perintah. Pengaturan PHP di hPanel bisa berbeda kalau situs memakai versi PHP lain lewat .htaccess.</p>

    <table class="kesehatan-server">
        <thead>
            <tr>
                <th>Pemeriksaan</th>
                <th>Nilai</th>
                <th>Tanda</th>
                <th>Alasan</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($baris as $satu)
                <tr>
                    <td>{{ $satu['nama'] }}</td>
                    <td>{{ $satu['nilai'] }}</td>
                    <td class="tanda {{ $satu['tanda'] === 'Info' ? 'info' : ($satu['cukup'] ? 'cukup' : 'kurang') }}">{{ $satu['tanda'] }}</td>
                    <td class="alasan">{{ $satu['alasan'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</x-filament-panels::page>
