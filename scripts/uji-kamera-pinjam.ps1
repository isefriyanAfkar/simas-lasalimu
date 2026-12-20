<#
.SYNOPSIS
    Menguji logika kamera dialog Pinjam (Pinjam perorangan) di Edge headless dengan KAMERA PALSU yang menampilkan QR.

.DESCRIPTION
    Hanya untuk pemeriksaan di laptop pengembang; tidak dipakai aplikasi.
    Skrip ini:
    - membangkitkan video palsu berisi satu kode QR (scripts/buat-video-qr.php,
      berkas .y4m I420) di folder sementara,
    - merakit halaman uji dari skrip yang SAMA PERSIS dengan yang dimuat
      halaman Pinjam: kamera QR bersama (resources/views/filament/kamera-qr/skrip.blade.php)
      dan skrip Pinjam (resources/views/filament/guru/pages/perpustakaan/pinjam-skrip.blade.php;
      komentar Blade dibuang, asset() diganti alamat lokal), ditambah
      ponyfill dan .wasm dari public/vendor/kios-qr, Alpine dari
      vendor/livewire/livewire/dist/livewire.js, dan tiruan markup dialog
      (salinan pinjam-kamera.blade.php dengan jalur kartu terisi, plus kolom
      Kartu ber-wire:model). Magic $wire Livewire ditiru: $set mencatat
      jalur, nilai, dan flag live, lalu mengisi kolom Kartu,
    - melayani halaman itu lewat server HTTP lokal 127.0.0.1 (jadi
      isSecureContext benar dan .wasm dilayani sebagai application/wasm), dan
    - menjalankan Edge lima kali (satu profil baru tiap skenario) dengan flag
      --use-fake-ui-for-media-stream --use-fake-device-for-media-stream
      --use-file-for-fake-video-capture; hasil dikirim halaman ke server lokal.

    Skenario dan yang dibuktikan:
    - normal: (1) kamera menyala dan QR terbaca; $set dipanggil pada jalur
      mountedActions.0.data.kartu dengan kode itu, tanpa kirim (live false),
      kolom Kartu terisi, dan kode yang tetap terlihat hanya diisikan sekali;
      (2) fokus di kolom Kartu; (3) Matikan: tidak ada track hidup dan tidak
      ada pengisian baru; kolom Kartu tetap bisa diketik.
    - ditutup: dialog ditutup (elemen kamera dibuang dari halaman) saat
      kamera menyala: semua track berhenti dan tidak ada pengisian baru.
    - izin: izin ditolak -> pesan galat izin, kamera mati, kolom Kartu tetap
      bisa difokus dan diketik.
    - tanpaKamera: getUserMedia menolak NotFoundError -> pesan galat,
      halaman tetap dipakai.
    - wasm404: berkas .wasm dijawab 404 -> pesan pembaca gagal dimuat,
      getUserMedia tidak dipanggil.

    Keluar dengan kode 0 kalau semua LULUS, 1 kalau ada yang GAGAL atau hasil
    tidak terbaca. Yang TIDAK dibuktikan di sini: integrasi Livewire asli
    (wire:model pada kolom Kartu menerima $set); itu diuji dengan tangan di
    docs/uji-manual-perpustakaan.md.

.PARAMETER Edge
    Path msedge.exe (bawaan lokasi pemasangan Edge di Windows).

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\uji-kamera-pinjam.ps1
#>
param(
    [string]$Edge = 'C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe'
)

$ErrorActionPreference = 'Stop'

$akar = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$livewireJs = Join-Path $akar 'vendor\livewire\livewire\dist\livewire.js'
$folderPustaka = Join-Path $akar 'public\vendor\kios-qr'
$kodeQr = 'SIMAS-UJI-KAMERA-12345'

$folder = Join-Path ([System.IO.Path]::GetTempPath()) 'uji-kamera-pinjam'
New-Item -ItemType Directory -Force -Path $folder | Out-Null
$video = Join-Path $folder 'qr.y4m'

& php (Join-Path $akar 'scripts\buat-video-qr.php') $video $kodeQr
if ($LASTEXITCODE -ne 0) {
    Write-Output 'GAGAL video QR palsu tidak bisa dibuat.'
    exit 1
}

function Ambil-Berkas([string]$jalur) {
    $penuh = Join-Path $akar $jalur
    if (-not (Test-Path -LiteralPath $penuh)) {
        throw "Berkas tidak ada: $jalur"
    }

    return [System.IO.File]::ReadAllText($penuh, [System.Text.Encoding]::UTF8)
}

function Bersihkan-Blade([string]$teks, [string]$nama) {
    $teks = [regex]::Replace($teks, '(?s)\{\{--.*?--\}\}', '')
    $teks = [regex]::Replace($teks, '@php\(\$sekaliNavigasi \?\?= false\)\r?\n', '')
    $teks = [regex]::Replace($teks, '@include\(''filament\.kamera-qr\.skrip'', \[''sekaliNavigasi'' => true\]\)\r?\n', '')
    $teks = [regex]::Replace($teks, '\s*@if \(\$sekaliNavigasi\) data-navigate-once @endif', '')
    $teks = [regex]::Replace($teks, "\{\{ asset\('([^']+)'\) \}\}", '/$1')

    if ($teks -match '\{\{|@if|@php|@include|@endif') {
        throw "Sisa sintaks Blade di $nama."
    }

    return $teks
}

$skripKamera = Bersihkan-Blade (Ambil-Berkas 'resources\views\filament\kamera-qr\skrip.blade.php') 'kamera bersama'
$skripPinjam = Bersihkan-Blade (Ambil-Berkas 'resources\views\filament\guru\pages\perpustakaan\pinjam-skrip.blade.php') 'skrip Pinjam'

$markup = Ambil-Berkas 'resources\views\filament\guru\pages\perpustakaan\pinjam-kamera.blade.php'
$markup = [regex]::Replace($markup, '(?s)\{\{--.*?--\}\}', '')
$markup = [regex]::Replace($markup, "\{\{ asset\('([^']+)'\) \}\}", '/$1')
$markup = $markup.Replace('{{ $jalurKartu }}', 'mountedActions.0.data.kartu')
if ($markup -match '\{\{|@if|@php|@include|@endif') {
    throw 'Sisa sintaks Blade di markup Pinjam.'
}

$skenarioJs = @'
<script>
    const KODE = '__KODE__';
    const JALUR = 'mountedActions.0.data.kartu';
    const skenario = new URLSearchParams(location.search).get('skenario');
    const hasil = [];
    const tunggu = (ms) => new Promise((selesai) => setTimeout(selesai, ms));
    const akar = () => document.querySelector('.pinjam-kamera');
    const komponen = () => Alpine.$data(akar());
    const tombol = () => document.querySelector('.tombol-kamera');
    const videoEl = () => document.querySelector('.pinjam-kamera video');
    const kolom = () => document.getElementById('kolom-kartu');
    const lain = () => document.getElementById('fokus-lain');
    const teksTombol = () => tombol().textContent.trim();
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

    function bisaDiketik() {
        kolom().focus();
        kolom().value = '0123456789';

        return document.activeElement === kolom() && kolom().value === '0123456789' && ! kolom().disabled && ! kolom().readOnly;
    }

    async function lapor(teks) {
        await fetch('/hasil', { method: 'POST', body: teks });
    }

    async function normal() {
        cek('awal: kamera mati, tombol Nyalakan', komponen().kamera.status === 'mati' && teksTombol() === 'Nyalakan kamera', `status ${komponen().kamera.status}, tombol "${teksTombol()}"`);

        lain().focus();
        tombol().click();
        const menyala = await tungguSampai(() => komponen().kamera.status === 'menyala', 20000);
        cek('(1a) kamera menyala dan tombol menjadi Matikan kamera', menyala && teksTombol() === 'Matikan kamera', `status ${komponen().kamera.status}, pesan ${komponen().kamera.pesan}`);

        const terbaca = await tungguSampai(() => window.__isi.length > 0, 20000);
        cek('(1b) QR terbaca: $set pada jalur kartu dengan kode yang benar dan tanpa kirim (live false)', terbaca && window.__isi[0].jalur === JALUR && window.__isi[0].nilai === KODE && window.__isi[0].live === false, `panggilan ${JSON.stringify(window.__isi)}`);
        cek('(1c) kolom Kartu terisi kode itu', kolom().value === KODE, `isi "${kolom().value}"`);
        cek('(2) sesudah pengisian fokus di kolom Kartu', document.activeElement === kolom(), `activeElement ${document.activeElement?.id}`);

        await tunggu(4000);
        cek('(1d) kode yang tetap terlihat diisikan tepat sekali', window.__isi.filter((satu) => satu.nilai === KODE).length === 1, `panggilan ${window.__isi.length}`);

        const track = videoEl().srcObject?.getTracks() ?? [];
        lain().focus();
        tombol().click();
        await tunggu(300);
        const sesudahMati = window.__isi.length;
        cek('(3a) Matikan: status mati, tombol Nyalakan, video kosong, semua track ended', komponen().kamera.status === 'mati' && teksTombol() === 'Nyalakan kamera' && videoEl().srcObject === null && track.length >= 1 && track.every((satu) => satu.readyState === 'ended'), `status ${komponen().kamera.status}, ${track.filter((satu) => satu.readyState === 'ended').length} ended dari ${track.length}`);
        cek('(3b) sesudah Matikan fokus kembali ke kolom Kartu dan bisa diketik', bisaDiketik(), `activeElement ${document.activeElement?.id}`);

        await tunggu(1500);
        cek('(3c) sesudah mati tidak ada pengisian baru', window.__isi.length === sesudahMati, `panggilan ${window.__isi.length}, sebelumnya ${sesudahMati}`);
    }

    async function ditutup() {
        tombol().click();
        const menyala = await tungguSampai(() => komponen().kamera.status === 'menyala', 20000);
        const track = videoEl().srcObject?.getTracks() ?? [];
        const sebelum = window.__isi.length;

        akar().remove();
        await tunggu(500);
        cek('(4a) dialog ditutup: semua track berhenti', menyala && track.length >= 1 && track.every((satu) => satu.readyState === 'ended'), `menyala ${menyala}, ${track.filter((satu) => satu.readyState === 'ended').length} ended dari ${track.length}`);

        await tunggu(1500);
        cek('(4b) sesudah ditutup tidak ada pengisian baru', window.__isi.length === sebelum, `panggilan ${window.__isi.length}, saat ditutup ${sebelum}`);
    }

    async function izin() {
        lain().focus();
        tombol().click();
        const galat = await tungguSampai(() => komponen().kamera.status === 'galat', 20000);
        const pesan = String(komponen().kamera.pesan);
        cek('(5a) izin ditolak: status galat dengan pesan izin', galat && pesan.startsWith('Izin kamera ditolak.'), `status ${komponen().kamera.status}, pesan "${pesan}"`);
        cek('(5b) kamera tetap mati dan tidak ada pengisian', videoEl().srcObject === null && window.__isi.length === 0, `srcObject ${videoEl().srcObject}, panggilan ${window.__isi.length}`);
        cek('(5c) kolom Kartu tetap bisa difokus dan diketik', bisaDiketik(), `activeElement ${document.activeElement?.id}`);
    }

    async function tanpaKamera() {
        navigator.mediaDevices.getUserMedia = () => {
            panggilanKamera++;

            return Promise.reject(new DOMException('Requested device not found', 'NotFoundError'));
        };

        lain().focus();
        tombol().click();
        const galat = await tungguSampai(() => komponen().kamera.status === 'galat', 20000);
        const pesan = String(komponen().kamera.pesan);
        cek('(6a) tanpa kamera: status galat dengan pesan kamera tidak ditemukan', galat && pesan.startsWith('Kamera tidak ditemukan.'), `status ${komponen().kamera.status}, pesan "${pesan}"`);
        cek('(6b) halaman tetap dipakai: kolom Kartu bisa diketik', window.__isi.length === 0 && bisaDiketik(), `panggilan ${window.__isi.length}`);
    }

    async function wasm404() {
        lain().focus();
        tombol().click();
        const galat = await tungguSampai(() => komponen().kamera.status === 'galat', 20000);
        cek('(7a) .wasm tidak termuat: status galat dengan pesan pembaca gagal', galat && String(komponen().kamera.pesan).startsWith('Pembaca QR gagal dimuat dari server'), `status ${komponen().kamera.status}, pesan "${komponen().kamera.pesan}"`);
        cek('(7b) kamera tidak pernah diminta dan kolom Kartu tetap bisa diketik', panggilanKamera === 0 && videoEl().srcObject === null && bisaDiketik(), `getUserMedia dipanggil ${panggilanKamera}x`);
    }

    async function jalankan() {
        await tungguSampai(() => akar() && Alpine.$data(akar())?.kamera, 10000);
        await tunggu(300);
        await ({ normal, ditutup, izin, tanpaKamera, wasm404 })[skenario]();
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

$wireTiruan = @'
<script>
    window.__isi = [];
    window.__wire = {
        $set(jalur, nilai, live = true) {
            window.__isi.push({ jalur, nilai, live });
            const kolom = document.querySelector(`[wire\\:model="${jalur}"]`);

            if (kolom) {
                kolom.value = nilai;
            }
        },
    };

    document.addEventListener('alpine:init', () => {
        window.Alpine.magic('wire', () => window.__wire);
    });
</script>
'@

$html = @'
<!DOCTYPE html>
<html lang="id">
<head><meta charset="utf-8"><title>Uji kamera Pinjam</title></head>
<body>
__MARKUP__
<button type="button" id="fokus-lain">Tempat fokus lain</button>
<input id="kolom-kartu" type="text" autocomplete="off" wire:model="mountedActions.0.data.kartu">
__SKRIP_KAMERA__
__SKRIP_PINJAM__
__WIRE__
__SKENARIO__
<script src="/livewire.js" data-csrf="uji" data-update-uri="/uji"></script>
</body>
</html>
'@
$html = $html.Replace('__MARKUP__', $markup).Replace('__SKRIP_KAMERA__', $skripKamera).Replace('__SKRIP_PINJAM__', $skripPinjam).Replace('__WIRE__', $wireTiruan).Replace('__SKENARIO__', $skenarioJs)

$tipe = @{ '.js' = 'application/javascript'; '.wasm' = 'application/wasm'; '.html' = 'text/html; charset=utf-8' }
$port = 8700 + (Get-Random -Maximum 200)
$pendengar = New-Object System.Net.HttpListener
$pendengar.Prefixes.Add("http://127.0.0.1:$port/")
$pendengar.Start()

$ringkasan = @()
$gagal = $false

$daftar = @(
    @{ nama = 'normal'; bendera = @('--use-fake-ui-for-media-stream') },
    @{ nama = 'ditutup'; bendera = @('--use-fake-ui-for-media-stream') },
    @{ nama = 'izin'; bendera = @('--deny-permission-prompts') },
    @{ nama = 'tanpaKamera'; bendera = @('--use-fake-ui-for-media-stream') },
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

$ringkasan | ForEach-Object { Write-Output $_ }

if ($gagal) {
    exit 1
}

exit 0
