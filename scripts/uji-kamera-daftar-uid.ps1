<#
.SYNOPSIS
    Menguji logika kamera dan fokus layar Daftar UID di Edge headless dengan KAMERA PALSU yang menampilkan QR.

.DESCRIPTION
    Hanya untuk pemeriksaan di laptop pengembang; tidak dipakai aplikasi.
    Skrip ini:
    - membangkitkan video palsu berisi satu kode QR (scripts/buat-video-qr.php,
      berkas .y4m I420) di folder sementara,
    - merakit halaman uji dari skrip yang SAMA PERSIS dengan yang dimuat
      halaman Daftar UID (komentar Blade dibuang, asset() diganti alamat
      lokal): kamera QR bersama (resources/views/filament/kamera-qr/skrip.blade.php)
      dan skrip Daftar UID (resources/views/filament/pages/daftar-uid/skrip.blade.php),
      ditambah ponyfill dan .wasm dari public/vendor/kios-qr, Alpine dari
      vendor/livewire/livewire/dist/livewire.js, dan tiruan markup kamera
      layar itu (salinan blok kamera di daftar-uid.blade.php, plus kolom
      bacaan). Magic $wire Livewire ditiru: mencatat panggilan pindaiKamera,
      menjalankan pencegat request (interceptRequest), mengamati mode dan
      rombelId ($watch), dan bisa gagal mengirim,
    - melayani halaman itu lewat server HTTP lokal 127.0.0.1 (jadi
      isSecureContext benar dan .wasm dilayani sebagai application/wasm), dan
    - menjalankan Edge lima kali (satu profil baru tiap skenario) dengan flag
      --use-fake-ui-for-media-stream --use-fake-device-for-media-stream
      --use-file-for-fake-video-capture; hasil dikirim halaman ke server lokal.

    Skenario dan yang dibuktikan:
    - normal: (1) kamera menyala, QR terbaca dan pindaiKamera dipanggil tepat
      sekali dengan kode itu selama QR tetap terlihat; (2) sesudah tombol
      kamera dan sesudah event fokus-bacaan, document.activeElement adalah
      #kolom-bacaan; (3) Matikan: tidak ada track hidup dan tidak ada
      panggilan baru; (8) ganti tab dari Siswa mematikan kamera.
    - izin: (4) izin ditolak -> pesan galat izin, kamera mati, kolom bacaan
      tetap bisa difokus dan diketik.
    - tanpaKamera: (5) getUserMedia menolak NotFoundError -> pesan galat,
      halaman tetap dipakai.
    - wasm404: (6) berkas .wasm dijawab 404 -> pesan pembaca gagal dimuat,
      getUserMedia tidak dipanggil.
    - kirimGagal: (7) kiriman $wire gagal -> pesan di bagian kamera, kamera
      tetap menyala; Matikan menghapus pesan.

    Keluar dengan kode 0 kalau semua LULUS, 1 kalau ada yang GAGAL atau hasil
    tidak terbaca.

.PARAMETER Edge
    Path msedge.exe (bawaan lokasi pemasangan Edge di Windows).

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\uji-kamera-daftar-uid.ps1
#>
param(
    [string]$Edge = 'C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe'
)

$ErrorActionPreference = 'Stop'

$akar = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$livewireJs = Join-Path $akar 'vendor\livewire\livewire\dist\livewire.js'
$folderPustaka = Join-Path $akar 'public\vendor\kios-qr'
$kodeQr = 'SIMAS-UJI-KAMERA-12345'

$folder = Join-Path ([System.IO.Path]::GetTempPath()) 'uji-kamera-daftar-uid'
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
    $teks = [regex]::Replace($teks, '\s*@if \(\$sekaliNavigasi\) data-navigate-once @endif', '')
    $teks = [regex]::Replace($teks, "\{\{ asset\('([^']+)'\) \}\}", '/$1')

    if ($teks -match '\{\{|@if|@php|@include|@endif') {
        throw "Sisa sintaks Blade di $nama."
    }

    return $teks
}

$skripKamera = Bersihkan-Blade (Ambil-Berkas 'resources\views\filament\kamera-qr\skrip.blade.php') 'kamera bersama'
$skripUid = Bersihkan-Blade (Ambil-Berkas 'resources\views\filament\pages\daftar-uid\skrip.blade.php') 'skrip Daftar UID'

$skenarioJs = @'
<script>
    const KODE = '__KODE__';
    const skenario = new URLSearchParams(location.search).get('skenario');
    const hasil = [];
    const tunggu = (ms) => new Promise((selesai) => setTimeout(selesai, ms));
    const halaman = () => Alpine.$data(document.querySelector('.daftar-uid'));
    const tombol = () => document.querySelector('.tombol-kamera');
    const videoEl = () => document.querySelector('.daftar-uid video');
    const kolom = () => document.getElementById('kolom-bacaan');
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

    function trackHidup() {
        return (videoEl().srcObject?.getTracks() ?? []).filter((track) => track.readyState === 'live').length;
    }

    function fokusDiKolom() {
        return document.activeElement === kolom();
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
        cek('awal: kamera mati, tombol Nyalakan', halaman().kamera.status === 'mati' && teksTombol() === 'Nyalakan kamera', `status ${halaman().kamera.status}, tombol "${teksTombol()}"`);

        lain().focus();
        tombol().click();
        await tunggu(50);
        cek('(2a) sesudah tombol kamera, fokus di kolom bacaan', fokusDiKolom(), `activeElement ${document.activeElement?.id}`);

        const menyala = await tungguSampai(() => halaman().kamera.status === 'menyala', 20000);
        cek('(1a) kamera menyala dan tombol menjadi Matikan kamera', menyala && teksTombol() === 'Matikan kamera', `status ${halaman().kamera.status}, pesan ${halaman().kamera.pesan}, tombol "${teksTombol()}"`);

        const terbaca = await tungguSampai(() => window.__pindai.includes(KODE), 20000);
        cek('(1b) QR terbaca dan pindaiKamera dipanggil dengan kode yang benar', terbaca && window.__pindai[0] === KODE, `panggilan ${JSON.stringify(window.__pindai)}`);

        const track = videoEl().srcObject?.getTracks() ?? [];
        cek('(1c) ada track kamera hidup', trackHidup() >= 1, `${trackHidup()} hidup dari ${track.length}`);

        await tunggu(4000);
        cek('(1d) kode yang tetap terlihat dikirim tepat sekali', window.__pindai.filter((kode) => kode === KODE).length === 1, `panggilan ${JSON.stringify(window.__pindai)}`);

        lain().focus();
        window.dispatchEvent(new CustomEvent('fokus-bacaan'));
        const fokusEvent = await tungguSampai(fokusDiKolom, 1000);
        cek('(2b) sesudah event fokus-bacaan, fokus di kolom bacaan', fokusEvent, `activeElement ${document.activeElement?.id}`);

        lain().focus();
        tombol().click();
        await tunggu(300);
        const sesudahMati = window.__pindai.length;
        cek('(3a) Matikan: status mati, tombol Nyalakan, video kosong', halaman().kamera.status === 'mati' && teksTombol() === 'Nyalakan kamera' && videoEl().srcObject === null, `status ${halaman().kamera.status}, tombol "${teksTombol()}", srcObject ${videoEl().srcObject}`);
        cek('(3b) tidak ada track hidup (semua ended)', track.length >= 1 && track.every((satu) => satu.readyState === 'ended'), `${track.filter((satu) => satu.readyState === 'ended').length} ended dari ${track.length}`);
        cek('(2c) sesudah tombol Matikan, fokus di kolom bacaan', fokusDiKolom(), `activeElement ${document.activeElement?.id}`);

        await tunggu(1500);
        cek('(3c) sesudah mati tidak ada panggilan baru', window.__pindai.length === sesudahMati, `panggilan ${window.__pindai.length}, sebelumnya ${sesudahMati}`);

        tombol().click();
        const menyalaLagi = await tungguSampai(() => halaman().kamera.status === 'menyala', 20000);
        const trackKedua = videoEl().srcObject?.getTracks() ?? [];
        window.__wire.ubah('mode', 'ptk');
        await tunggu(300);
        cek('(8) ganti tab dari Siswa mematikan kamera dan semua track', menyalaLagi && halaman().kamera.status === 'mati' && videoEl().srcObject === null && trackKedua.length >= 1 && trackKedua.every((satu) => satu.readyState === 'ended'), `menyala lagi ${menyalaLagi}, status ${halaman().kamera.status}, ${trackKedua.filter((satu) => satu.readyState === 'ended').length} ended dari ${trackKedua.length}`);
    }

    async function izin() {
        lain().focus();
        tombol().click();
        const galat = await tungguSampai(() => halaman().kamera.status === 'galat', 20000);
        const pesan = String(halaman().kamera.pesan);
        cek('(4a) izin ditolak: status galat dengan pesan izin', galat && pesan.startsWith('Izin kamera ditolak.'), `status ${halaman().kamera.status}, pesan "${pesan}"`);
        cek('(4b) pesan menyebut kolom bacaan dan pencarian tetap bisa dipakai', pesan.endsWith('Kolom bacaan dan pencarian tetap bisa dipakai.'), `pesan "${pesan}"`);
        cek('(4c) kamera tetap mati: video kosong, tidak ada track hidup, tidak ada panggilan', videoEl().srcObject === null && window.__pindai.length === 0, `srcObject ${videoEl().srcObject}, panggilan ${window.__pindai.length}`);
        cek('(4d) kolom bacaan tetap bisa difokus dan diketik', bisaDiketik(), `activeElement ${document.activeElement?.id}, isi "${kolom().value}"`);

        lain().focus();
        tombol().click();
        await tunggu(300);
        cek('(4e) Matikan membersihkan pesan dan fokus kembali ke kolom bacaan', halaman().kamera.status === 'mati' && halaman().kamera.pesan === null && fokusDiKolom(), `status ${halaman().kamera.status}, pesan ${halaman().kamera.pesan}, activeElement ${document.activeElement?.id}`);
    }

    async function tanpaKamera() {
        navigator.mediaDevices.getUserMedia = () => {
            panggilanKamera++;

            return Promise.reject(new DOMException('Requested device not found', 'NotFoundError'));
        };

        lain().focus();
        tombol().click();
        const galat = await tungguSampai(() => halaman().kamera.status === 'galat', 20000);
        const pesan = String(halaman().kamera.pesan);
        cek('(5a) tanpa kamera: status galat dengan pesan kamera tidak ditemukan', galat && pesan.startsWith('Kamera tidak ditemukan.'), `status ${halaman().kamera.status}, pesan "${pesan}"`);
        cek('(5b) pesan menyebut kolom bacaan dan pencarian tetap bisa dipakai', pesan.endsWith('Kolom bacaan dan pencarian tetap bisa dipakai.'), `pesan "${pesan}"`);
        cek('(5c) kamera tetap mati dan tidak ada panggilan', videoEl().srcObject === null && window.__pindai.length === 0, `srcObject ${videoEl().srcObject}, panggilan ${window.__pindai.length}`);
        cek('(5d) halaman tetap dipakai: kolom bacaan bisa difokus dan diketik', bisaDiketik(), `activeElement ${document.activeElement?.id}, isi "${kolom().value}"`);
    }

    async function wasm404() {
        lain().focus();
        tombol().click();
        const galat = await tungguSampai(() => halaman().kamera.status === 'galat', 20000);
        cek('(6a) .wasm tidak termuat: status galat dengan pesan pembaca gagal', galat && String(halaman().kamera.pesan).startsWith('Pembaca QR gagal dimuat dari server'), `status ${halaman().kamera.status}, pesan "${halaman().kamera.pesan}"`);
        cek('(6b) kamera tidak pernah diminta dan tetap mati', panggilanKamera === 0 && videoEl().srcObject === null && window.__pindai.length === 0, `getUserMedia dipanggil ${panggilanKamera}x, srcObject ${videoEl().srcObject}`);
        cek('(6c) kolom bacaan tetap bisa difokus dan diketik', bisaDiketik(), `activeElement ${document.activeElement?.id}`);
    }

    async function kirimGagal() {
        window.__wire.gagalKirim = true;
        tombol().click();
        const menyala = await tungguSampai(() => halaman().kamera.status === 'menyala', 20000);
        const terkirim = await tungguSampai(() => window.__pindai.includes(KODE), 20000);
        const pesan = await tungguSampai(() => halaman().pesanKirim !== null, 5000);
        cek('(7a) kiriman gagal: kode sempat dikirim dan pesan tampil di bagian kamera', menyala && terkirim && pesan && String(halaman().pesanKirim).startsWith('Kode QR belum terkirim.'), `status ${halaman().kamera.status}, pesanKirim "${halaman().pesanKirim}", panggilan ${JSON.stringify(window.__pindai)}`);
        cek('(7b) kamera tetap menyala dan pesan tampil di halaman', halaman().kamera.status === 'menyala' && document.querySelector('.pesan-kirim').offsetParent !== null, `status ${halaman().kamera.status}`);

        tombol().click();
        await tunggu(300);
        cek('(7c) Matikan menghapus pesan kiriman', halaman().kamera.status === 'mati' && halaman().pesanKirim === null, `status ${halaman().kamera.status}, pesanKirim ${halaman().pesanKirim}`);
    }

    async function jalankan() {
        await tungguSampai(() => document.querySelector('.daftar-uid') && Alpine.$data(document.querySelector('.daftar-uid'))?.kamera, 10000);
        await tunggu(300);
        await ({ normal, izin, tanpaKamera, wasm404, kirimGagal })[skenario]();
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
    window.__pindai = [];
    window.__wire = {
        mode: 'siswa',
        rombelId: '5',
        gagalKirim: false,
        pencegat: [],
        pengawas: {},

        interceptRequest(nama, panggil) {
            const butir = { nama, panggil };
            this.pencegat.push(butir);

            return () => { this.pencegat = this.pencegat.filter((satu) => satu !== butir); };
        },

        $watch(properti, panggil) {
            (this.pengawas[properti] ??= []).push(panggil);

            return () => { this.pengawas[properti] = this.pengawas[properti].filter((satu) => satu !== panggil); };
        },

        ubah(properti, nilai) {
            this[properti] = nilai;
            (this.pengawas[properti] ?? []).forEach((panggil) => panggil(nilai));
        },

        async pindaiKamera(kode) {
            window.__pindai.push(kode);
            const saatKirim = [];
            const saatGagal = [];

            this.pencegat
                .filter((butir) => butir.nama === 'pindaiKamera')
                .forEach((butir) => butir.panggil({ onSend: (f) => saatKirim.push(f), onFailure: (f) => saatGagal.push(f) }));
            saatKirim.forEach((f) => f());

            if (this.gagalKirim) {
                saatGagal.forEach((f) => f());

                throw new Error('sambungan putus');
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
<head><meta charset="utf-8"><title>Uji kamera Daftar UID</title></head>
<body>
<div class="daftar-uid" data-wasm="/vendor/kios-qr/zxing-wasm-3.1.8.reader.wasm" x-data="daftarUid($el.dataset)">
    <div class="kamera-uid">
        <div class="baris-isian">
            <button type="button" class="tombol-kamera tombol-biasa" x-on:click="tombolKamera()" x-text="kamera.status === 'mati' ? 'Nyalakan kamera' : 'Matikan kamera'">Nyalakan kamera</button>
            <select aria-label="Pilih kamera" x-show="kamera.perangkat.length > 1" x-cloak x-on:change="gantiKamera($event.target.value)">
                <template x-for="perangkat in kamera.perangkat" :key="perangkat.id">
                    <option :value="perangkat.id" :selected="perangkat.id === kamera.dipilih" x-text="perangkat.label"></option>
                </template>
            </select>
        </div>
        <p class="galat" x-show="kamera.pesan" x-text="kamera.pesan" x-cloak></p>
        <p class="galat pesan-kirim" x-show="pesanKirim" x-text="pesanKirim" x-cloak></p>
        <div>
            <video x-ref="video" x-show="kamera.status === 'menyala' || kamera.status === 'memuat'" playsinline muted x-cloak></video>
        </div>
    </div>
    <button type="button" id="fokus-lain">Tempat fokus lain</button>
    <input id="kolom-bacaan" class="kolom-bacaan" type="text" autocomplete="off">
</div>
__SKRIP_KAMERA__
__SKRIP_UID__
__WIRE__
__SKENARIO__
<script src="/livewire.js" data-csrf="uji" data-update-uri="/uji"></script>
</body>
</html>
'@
$html = $html.Replace('__SKRIP_KAMERA__', $skripKamera).Replace('__SKRIP_UID__', $skripUid).Replace('__WIRE__', $wireTiruan).Replace('__SKENARIO__', $skenarioJs)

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
    @{ nama = 'tanpaKamera'; bendera = @('--use-fake-ui-for-media-stream') },
    @{ nama = 'wasm404'; bendera = @('--use-fake-ui-for-media-stream') },
    @{ nama = 'kirimGagal'; bendera = @('--use-fake-ui-for-media-stream') }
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
