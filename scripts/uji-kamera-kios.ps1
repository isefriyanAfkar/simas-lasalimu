<#
.SYNOPSIS
    Menguji logika kamera QR kios di Edge headless dengan KAMERA PALSU yang menampilkan QR.

.DESCRIPTION
    Hanya untuk pemeriksaan di laptop pengembang; tidak dipakai aplikasi.
    Skrip ini:
    - membangkitkan video palsu berisi satu kode QR (scripts/buat-video-qr.php,
      berkas .y4m I420, dibuat dengan chillerlan/php-qrcode yang sudah
      terpasang) di folder sementara,
    - merakit halaman uji dari skrip kios yang SAMA PERSIS dengan yang dimuat
      halaman kios (komentar Blade dibuang, asset() diganti alamat lokal):
      kamera QR bersama (resources/views/filament/kamera-qr/skrip.blade.php)
      dan skrip kios (resources/views/filament/pages/kios-presensi/skrip.blade.php),
      ditambah ponyfill dan .wasm dari public/vendor/kios-qr, Alpine dari
      vendor/livewire/livewire/dist/livewire.js, dan tiruan markup kamera
      kios (tombol, daftar kamera, kolom kartu, video). Magic $wire Livewire
      ditiru supaya antrean kios (masukkan -> $wire.pindai) bisa diperiksa,
    - melayani halaman itu lewat server HTTP lokal 127.0.0.1 (jadi
      isSecureContext benar dan .wasm dilayani sebagai application/wasm), dan
    - menjalankan Edge tiga kali (satu profil baru tiap skenario) dengan flag
      --use-fake-ui-for-media-stream --use-fake-device-for-media-stream
      --use-file-for-fake-video-capture; hasil dikirim halaman ke server lokal.

    Skenario dan yang dibuktikan:
    - normal: (1) kamera menyala dan QR terbaca lalu diteruskan ke antrean kios
      dengan kode yang benar, sekali saja selama QR tetap terlihat; tombol
      berubah menjadi Matikan kamera dan pilihan "nyala" tersimpan; ketikan
      kolom keyboard tetap masuk ke antrean yang sama saat kamera menyala;
      (2) tombol Matikan menghentikan kamera: tidak ada track hidup, video
      kosong, tidak ada kode baru masuk, pilihan "mati" tersimpan.
    - izin: (3) izin kamera ditolak (--deny-permission-prompts, tanpa
      --use-fake-ui-for-media-stream) -> pesan galat izin, kamera tetap mati,
      Matikan kamera membersihkan pesan.
    - wasm404: (4) berkas .wasm dijawab 404 -> pesan pembaca gagal dimuat,
      kamera tidak pernah diminta (getUserMedia tidak dipanggil).

    Sumber skrip bisa dipilih: -Sumber kerja (bawaan) memakai berkas di
    folder kerja; -Sumber <rujukan git> (mis. 579fd81 atau HEAD) memakai isi
    commit itu, supaya uji yang sama dijalankan sebelum dan sesudah refaktor.
    Letak skrip kamera menyesuaikan commit yang dibaca: commit sebelum 287a508
    memakai resources/views/filament/pages/kios-presensi/kamera.blade.php
    (window.kiosKamera), dan sejak 287a508 memakai
    resources/views/filament/kamera-qr/skrip.blade.php (window.kameraQr).
    Skrip memilih letak yang ada di commit itu.

    Keluar dengan kode 0 kalau semua LULUS, 1 kalau ada yang GAGAL atau hasil
    tidak terbaca.

.PARAMETER Edge
    Path msedge.exe (bawaan lokasi pemasangan Edge di Windows).

.PARAMETER Sumber
    'kerja' (berkas di folder kerja) atau rujukan git (commit/cabang).

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\uji-kamera-kios.ps1
    powershell -ExecutionPolicy Bypass -File scripts\uji-kamera-kios.ps1 -Sumber 579fd81
#>
param(
    [string]$Edge = 'C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe',
    [string]$Sumber = 'kerja'
)

$ErrorActionPreference = 'Stop'

$akar = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$livewireJs = Join-Path $akar 'vendor\livewire\livewire\dist\livewire.js'
$folderPustaka = Join-Path $akar 'public\vendor\kios-qr'
$kodeQr = 'SIMAS-UJI-KAMERA-12345'

$folder = Join-Path ([System.IO.Path]::GetTempPath()) 'uji-kamera-kios'
New-Item -ItemType Directory -Force -Path $folder | Out-Null
$video = Join-Path $folder 'qr.y4m'

& php (Join-Path $akar 'scripts\buat-video-qr.php') $video $kodeQr
if ($LASTEXITCODE -ne 0) {
    Write-Output 'GAGAL video QR palsu tidak bisa dibuat.'
    exit 1
}

function Ambil-Berkas([string]$jalur) {
    if ($Sumber -eq 'kerja') {
        $penuh = Join-Path $akar $jalur
        if (-not (Test-Path -LiteralPath $penuh)) {
            return $null
        }

        return [System.IO.File]::ReadAllText($penuh, [System.Text.Encoding]::UTF8)
    }

    $sementara = Join-Path $folder 'git-keluaran.txt'
    $rujukan = ($Sumber + ':' + ($jalur -replace '\\', '/'))
    & $env:ComSpec /c "git -C `"$akar`" cat-file -e $rujukan 2>nul"
    if ($LASTEXITCODE -ne 0) {
        return $null
    }

    # Lewat cmd supaya byte keluaran git tidak diubah penyandian konsol.
    & $env:ComSpec /c "git -C `"$akar`" show $rujukan > `"$sementara`""

    return [System.IO.File]::ReadAllText($sementara, [System.Text.Encoding]::UTF8)
}

function Bersihkan-Blade([string]$teks, [string]$nama) {
    $teks = [regex]::Replace($teks, '(?s)\{\{--.*?--\}\}', '')
    $teks = [regex]::Replace($teks, '@php\(\$sekaliNavigasi \?\?= false\)\r?\n', '')
    $teks = [regex]::Replace($teks, '\s*@if \(\$sekaliNavigasi\) data-navigate-once @endif', '')
    $teks = [regex]::Replace($teks, "\{\{ asset\('([^']+)'\) \}\}", '/$1')

    if ($teks -match '\{\{|@if|@php|@include|@endif') {
        throw "Sisa sintaks Blade di $nama."
    }

    return $teks
}

$ponyfill = '<script src="/vendor/kios-qr/barcode-detector-3.2.5.ponyfill.iife.js"></script>'
$bersama = Ambil-Berkas 'resources\views\filament\kamera-qr\skrip.blade.php'
$skripKios = Bersihkan-Blade (Ambil-Berkas 'resources\views\filament\pages\kios-presensi\skrip.blade.php') 'skrip kios'

if ($null -ne $bersama) {
    # Partial bersama sudah memuat ponyfill sendiri.
    $skripKamera = Bersihkan-Blade $bersama 'kamera bersama'
} else {
    $skripKamera = $ponyfill + "`n" + (Bersihkan-Blade (Ambil-Berkas 'resources\views\filament\pages\kios-presensi\kamera.blade.php') 'kamera lama')
}

$skenarioJs = @'
<script>
    const KODE = '__KODE__';
    const skenario = new URLSearchParams(location.search).get('skenario');
    const hasil = [];
    const tunggu = (ms) => new Promise((selesai) => setTimeout(selesai, ms));
    const kios = () => Alpine.$data(document.querySelector('.kios'));
    const tombol = () => document.querySelector('.kios-tombol-kamera');
    const videoEl = () => document.querySelector('.kios video');
    const simpanan = () => JSON.parse(localStorage.getItem('kios-kamera') ?? 'null');
    let panggilanKamera = 0;

    const asliMinta = navigator.mediaDevices.getUserMedia.bind(navigator.mediaDevices);
    navigator.mediaDevices.getUserMedia = (...argumen) => {
        panggilanKamera++;

        return asliMinta(...argumen);
    };

    function cek(nama, kondisi, info) {
        hasil.push(`${kondisi ? 'LULUS' : 'GAGAL'} ${nama} [${info}]`);
    }

    async function tungguSampai(kondisi, batasMs) {
        const mulai = Date.now();

        while (Date.now() - mulai < batasMs) {
            if (kondisi()) {
                return true;
            }

            await tunggu(100);
        }

        return kondisi();
    }

    function trackHidup() {
        return (videoEl().srcObject?.getTracks() ?? []).filter((track) => track.readyState === 'live').length;
    }

    async function lapor(teks) {
        await fetch('/hasil', { method: 'POST', body: teks });
    }

    async function normal() {
        cek('awal: kamera mati, tombol Nyalakan', kios().kamera.status === 'mati' && tombol().textContent.trim() === 'Nyalakan kamera', `status ${kios().kamera.status}, tombol "${tombol().textContent.trim()}"`);

        tombol().click();
        const menyala = await tungguSampai(() => kios().kamera.status === 'menyala', 20000);
        cek('(1a) kamera menyala', menyala, `status ${kios().kamera.status}, pesan ${kios().kamera.pesan}`);
        cek('(1b) tombol menjadi Matikan kamera dan pilihan nyala tersimpan', tombol().textContent.trim() === 'Matikan kamera' && simpanan()?.nyala === true, `tombol "${tombol().textContent.trim()}", simpanan ${JSON.stringify(simpanan())}`);

        const terbaca = await tungguSampai(() => window.__pindai.includes(KODE), 20000);
        cek('(1c) QR terbaca dan diteruskan ke antrean dengan kode yang benar', terbaca && window.__pindai[0] === KODE, `antrean ${JSON.stringify(window.__pindai)}`);

        const track = videoEl().srcObject?.getTracks() ?? [];
        cek('(1d) ada track kamera hidup', trackHidup() >= 1, `${trackHidup()} hidup dari ${track.length}`);

        await tunggu(4000);
        cek('(1e) kode yang tetap terlihat tidak dibaca ulang', window.__pindai.filter((kode) => kode === KODE).length === 1, `antrean ${JSON.stringify(window.__pindai)}`);

        kios().kode = 'RFID-KEYBOARD-1';
        document.querySelector('[x-ref="kode"]').dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
        const diketik = await tungguSampai(() => window.__pindai.includes('RFID-KEYBOARD-1'), 5000);
        cek('(1f) keyboard bersamaan: ketikan masuk antrean yang sama saat kamera menyala', diketik && kios().kamera.status === 'menyala', `antrean ${JSON.stringify(window.__pindai)}`);

        tombol().click();
        await tunggu(300);
        const sesudahMati = window.__pindai.length;
        cek('(2a) Matikan: status mati, tombol Nyalakan, video kosong', kios().kamera.status === 'mati' && tombol().textContent.trim() === 'Nyalakan kamera' && videoEl().srcObject === null, `status ${kios().kamera.status}, tombol "${tombol().textContent.trim()}", srcObject ${videoEl().srcObject}`);
        cek('(2b) tidak ada track hidup (semua ended)', track.length >= 1 && track.every((satu) => satu.readyState === 'ended'), `${track.filter((satu) => satu.readyState === 'ended').length} ended dari ${track.length}`);
        cek('(2c) pilihan mati tersimpan', simpanan()?.nyala === false, `simpanan ${JSON.stringify(simpanan())}`);

        await tunggu(1500);
        cek('(2d) sesudah mati tidak ada kode baru masuk antrean', window.__pindai.length === sesudahMati, `antrean ${window.__pindai.length}, sebelumnya ${sesudahMati}`);
    }

    async function izin() {
        tombol().click();
        const galat = await tungguSampai(() => kios().kamera.status === 'galat', 20000);
        cek('(3a) izin ditolak: status galat dengan pesan izin', galat && String(kios().kamera.pesan).startsWith('Izin kamera ditolak.'), `status ${kios().kamera.status}, pesan "${kios().kamera.pesan}"`);
        cek('(3b) kamera tetap mati: video kosong, tidak ada track hidup, tidak ada kode', videoEl().srcObject === null && window.__pindai.length === 0, `srcObject ${videoEl().srcObject}, antrean ${window.__pindai.length}`);

        tombol().click();
        await tunggu(300);
        cek('(3c) Matikan membersihkan pesan dan menyimpan mati', kios().kamera.status === 'mati' && kios().kamera.pesan === null && simpanan()?.nyala === false, `status ${kios().kamera.status}, pesan ${kios().kamera.pesan}, simpanan ${JSON.stringify(simpanan())}`);
    }

    async function wasm404() {
        tombol().click();
        const galat = await tungguSampai(() => kios().kamera.status === 'galat', 20000);
        cek('(4a) .wasm tidak termuat: status galat dengan pesan pembaca gagal', galat && String(kios().kamera.pesan).startsWith('Pembaca QR gagal dimuat dari server'), `status ${kios().kamera.status}, pesan "${kios().kamera.pesan}"`);
        cek('(4b) kamera tidak pernah diminta dan tetap mati', panggilanKamera === 0 && videoEl().srcObject === null && window.__pindai.length === 0, `getUserMedia dipanggil ${panggilanKamera}x, srcObject ${videoEl().srcObject}`);
    }

    async function jalankan() {
        await tungguSampai(() => document.querySelector('.kios') && Alpine.$data(document.querySelector('.kios'))?.kamera, 10000);
        await tunggu(300);
        await ({ normal, izin, wasm404 })[skenario]();
        await lapor(hasil.join('\n') + '\nSELESAI');
    }

    document.addEventListener('alpine:initialized', () => {
        jalankan().catch(async (galat) => {
            await lapor(hasil.join('\n') + `\nGAGAL pengecualian [${galat}]\nSELESAI`);
        });
    });
</script>
'@
$skenarioJs = $skenarioJs.Replace('__KODE__', $kodeQr)

$html = @"
<!DOCTYPE html>
<html lang="id">
<head><meta charset="utf-8"><title>Uji kamera kios</title></head>
<body>
<div class="kios" x-data="kiosPresensi({ wasm: `$el.dataset.kiosWasm })" data-kios-wasm="/vendor/kios-qr/zxing-wasm-3.1.8.reader.wasm" x-init="mulai()">
    <strong x-text="jam"></strong>
    <button type="button" class="kios-tombol-kamera" x-on:click="tombolKamera()" x-text="kamera.status === 'mati' ? 'Nyalakan kamera' : 'Matikan kamera'">Nyalakan kamera</button>
    <select data-kios-tetap-fokus class="kios-pilih-kamera" x-show="kamera.perangkat.length > 1" x-cloak x-on:change="gantiKamera(`$event.target.value)"></select>
    <input x-ref="kode" x-model="kode" x-on:keydown.enter.prevent="kirim()" x-on:blur="setTimeout(() => fokus(), 50)" type="text" autofocus>
    <div class="kios-kamera" x-show="kamera.status !== 'mati'" x-cloak>
        <video x-ref="video" x-show="kamera.status === 'menyala'" muted playsinline></video>
        <div x-show="kamera.status === 'memuat'">Menyiapkan kamera...</div>
        <div x-show="kamera.pesan" x-text="kamera.pesan"></div>
    </div>
</div>
$skripKamera
$skripKios
<script>
    window.__pindai = [];
    document.addEventListener('alpine:init', () => {
        window.Alpine.magic('wire', () => ({
            waktuServerMs: 0,
            zonaWaktu: '',
            pindai: async (kode) => { window.__pindai.push(kode); return 'diterima'; },
            tetapHidup: async () => ({ ms: 0, zona: '' }),
        }));
    });
</script>
$skenarioJs
<script src="/livewire.js" data-csrf="uji" data-update-uri="/uji"></script>
</body>
</html>
"@

$tipe = @{ '.js' = 'application/javascript'; '.wasm' = 'application/wasm'; '.html' = 'text/html; charset=utf-8' }
$port = 8700 + (Get-Random -Maximum 200)
$pendengar = New-Object System.Net.HttpListener
$pendengar.Prefixes.Add("http://127.0.0.1:$port/")
$pendengar.Start()

$ringkasan = @()
$gagal = $false

$daftar = @(
    @{ nama = 'normal'; bendera = @('--use-fake-ui-for-media-stream') },
    @{ nama = 'izin'; bendera = @('--deny-permission-prompts') },
    @{ nama = 'wasm404'; bendera = @('--use-fake-ui-for-media-stream') }
)

try {
    foreach ($skenario in $daftar) {
        $profil = Join-Path $folder ('profil-' + $skenario.nama)
        if (Test-Path -LiteralPath $profil) {
            Remove-Item -LiteralPath $profil -Recurse -Force
        }

        $argumen = @(
            '--headless=new',
            '--disable-gpu',
            '--no-first-run',
            '--use-fake-device-for-media-stream',
            "--use-file-for-fake-video-capture=$video",
            "--user-data-dir=$profil"
        ) + $skenario.bendera + @("http://127.0.0.1:$port/halaman.html?skenario=$($skenario.nama)")

        $proses = Start-Process -FilePath $Edge -ArgumentList $argumen -PassThru -WindowStyle Hidden
        $hasilSkenario = $null
        $batas = [DateTime]::UtcNow.AddSeconds(90)
        $tugas = $null

        while ($null -eq $hasilSkenario -and [DateTime]::UtcNow -lt $batas) {
            if ($null -eq $tugas) {
                $tugas = $pendengar.GetContextAsync()
            }

            if (-not $tugas.Wait(500)) {
                continue
            }

            $konteks = $tugas.Result
            $tugas = $null
            $jalur = $konteks.Request.Url.AbsolutePath
            $badan = $null
            $tipeIsi = 'text/plain'
            $status = 200

            if ($jalur -eq '/hasil') {
                $pembaca = New-Object System.IO.StreamReader($konteks.Request.InputStream, [System.Text.Encoding]::UTF8)
                $hasilSkenario = $pembaca.ReadToEnd()
                $badan = [byte[]]@()
            } elseif ($jalur -eq '/halaman.html') {
                $badan = [System.Text.Encoding]::UTF8.GetBytes($html)
                $tipeIsi = $tipe['.html']
            } elseif ($jalur -eq '/livewire.js') {
                $badan = [System.IO.File]::ReadAllBytes($livewireJs)
                $tipeIsi = $tipe['.js']
            } elseif ($jalur.StartsWith('/vendor/kios-qr/') -and -not $jalur.Contains('..')) {
                $berkas = Join-Path $folderPustaka ($jalur.Substring('/vendor/kios-qr/'.Length))
                if ($skenario.nama -eq 'wasm404' -and $jalur.EndsWith('.wasm')) {
                    $status = 404
                    $badan = [byte[]]@()
                } elseif (Test-Path -LiteralPath $berkas) {
                    $badan = [System.IO.File]::ReadAllBytes($berkas)
                    $tipeIsi = $tipe[[System.IO.Path]::GetExtension($berkas)]
                } else {
                    $status = 404
                    $badan = [byte[]]@()
                }
            } else {
                $status = 404
                $badan = [byte[]]@()
            }

            $konteks.Response.StatusCode = $status
            $konteks.Response.ContentType = $tipeIsi
            $konteks.Response.ContentLength64 = $badan.Length
            $konteks.Response.OutputStream.Write($badan, 0, $badan.Length)
            $konteks.Response.OutputStream.Close()
        }

        & (Join-Path $env:SystemRoot 'System32\taskkill.exe') /PID $proses.Id /T /F | Out-Null

        $ringkasan += "== skenario $($skenario.nama) =="
        if ($null -eq $hasilSkenario) {
            $ringkasan += 'GAGAL hasil tidak diterima dari halaman.'
            $gagal = $true
        } else {
            $ringkasan += $hasilSkenario.Trim()
            if ($hasilSkenario -notmatch 'SELESAI' -or $hasilSkenario -cmatch '(?m)^GAGAL') {
                $gagal = $true
            }
        }
    }
} finally {
    $pendengar.Stop()
    $pendengar.Close()
}

Write-Output ("Sumber: $Sumber")
$ringkasan | ForEach-Object { Write-Output $_ }

if ($gagal) {
    exit 1
}

exit 0
