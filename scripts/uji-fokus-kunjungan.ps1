<#
.SYNOPSIS
    Menguji fokus kolom kartu halaman Kunjungan perpustakaan di Edge headless.

.DESCRIPTION
    Hanya untuk pemeriksaan di laptop pengembang; tidak dipakai aplikasi.
    Skrip ini:
    - merender panel yang SAMA dengan halaman /guru/kunjungan
      (resources/views/filament/guru/pages/perpustakaan/kunjungan-panel.blade.php)
      lewat scripts/render-panel-kunjungan.php (aplikasi dijalankan dengan
      database test, bukan dev; view ini tidak membaca database),
    - merakit halaman uji dengan Alpine dari vendor/livewire/livewire/dist/livewire.js
      dan magic $wire tiruan (catat dan pilihNama hanya mencatat argumen lalu,
      seperti Livewire, memancarkan peristiwa fokus-kartu), dilayani lewat
      server HTTP lokal 127.0.0.1, dan
    - menjalankan Edge headless dengan profil baru; hasil dikirim halaman ke
      server lokal.

    Yang dibuktikan di browser sungguhan (document.activeElement):
    (1) saat dimuat, fokus di kolom kartu;
    (2) klik label tujuan: tujuan berubah dan fokus kembali ke kolom kartu
        (walau browser lebih dulu memfokuskan radio lewat label);
    (3) kode yang dikirim membawa tujuan yang dipilih dan kolom kartu kosong;
    (4) kartu yang ditempel SEGERA sesudah klik tujuan (tanpa menunggu)
        terkirim dengan tujuan BARU dan tidak ada karakter hilang;
    (5) fokus tidak direbut saat petugas mengetik di kolom cari (peristiwa
        fokus-kartu dan modal-closed sama-sama diabaikan);
    (6) fokus tidak direbut saat dialog terbuka (.fi-modal-open), dan kembali
        ke kolom kartu sesudah dialog ditutup (modal-closed);
    (7) sesudah tap, fokus kembali ke kolom kartu walau sempat pindah;
    (8) pengguna papan ketik (klik tanpa mouse, detail 0) tidak dipindahkan
        fokusnya oleh pilihan tujuan.

    Batasan jujur: Livewire tidak dijalankan di halaman uji ($wire ditiru),
    jadi putaran server dan render ulang Livewire tidak diuji di sini.
    Penyebab render ulang tidak menimpa ketikan ditutup lewat wire:ignore
    pada form kartu dan diuji lewat test Livewire.

    Keluar dengan kode 0 kalau semua LULUS, 1 kalau ada yang GAGAL atau hasil
    tidak terbaca.

.PARAMETER Edge
    Path msedge.exe (bawaan lokasi pemasangan Edge di Windows).

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\uji-fokus-kunjungan.ps1
#>
param(
    [string]$Edge = 'C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe'
)

$ErrorActionPreference = 'Stop'

$akar = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$livewireJs = Join-Path $akar 'vendor\livewire\livewire\dist\livewire.js'

$folder = Join-Path ([System.IO.Path]::GetTempPath()) 'uji-fokus-kunjungan'
New-Item -ItemType Directory -Force -Path $folder | Out-Null
$panel = Join-Path $folder 'panel.html'

& php (Join-Path $akar 'scripts\render-panel-kunjungan.php') $panel
if ($LASTEXITCODE -ne 0) {
    Write-Output 'GAGAL panel tidak bisa dirender.'
    exit 1
}

$htmlPanel = [System.IO.File]::ReadAllText($panel, [System.Text.Encoding]::UTF8)

$skenarioJs = @'
<script>
    const hasil = [];
    const tunggu = (ms) => new Promise((selesai) => setTimeout(selesai, ms));
    const kolomKartu = () => document.querySelector('.kunjungan-panel .kartu input');
    const kolomCari = () => document.querySelector('.kunjungan-panel .cari input');
    const panelData = () => Alpine.$data(document.querySelector('.kunjungan-panel'));
    const labelTujuan = (nilai) => document.querySelector(`.kunjungan-panel .tujuan input[value="${nilai}"]`).closest('label');
    const namaAktif = () => {
        const aktif = document.activeElement;

        return aktif === null ? 'null' : `${aktif.tagName.toLowerCase()}${aktif.type ? '[' + aktif.type + ']' : ''}${aktif.value !== undefined && aktif.type === 'radio' ? '=' + aktif.value : ''}`;
    };

    function cek(nama, kondisi, info) {
        hasil.push(`${kondisi ? 'LULUS' : 'GAGAL'} ${nama} [${info}]`);
    }

    function klikMouse(elemen) {
        elemen.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 }));
    }

    function klikPapanKetik(elemen) {
        elemen.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, detail: 0 }));
    }

    function isiDanKirim(teks) {
        const kolom = kolomKartu();
        kolom.value = teks;
        kolom.dispatchEvent(new Event('input', { bubbles: true }));
        kolom.closest('form').requestSubmit();
    }

    async function lapor(teks) {
        await fetch('/hasil', { method: 'POST', body: teks });
    }

    async function jalankan() {
        await tunggu(500);

        cek('(1) saat dimuat, fokus di kolom kartu', document.activeElement === kolomKartu(), `aktif ${namaAktif()}`);

        klikMouse(labelTujuan('belajar'));
        await tunggu(300);
        cek('(2a) klik label tujuan: tujuan berubah', panelData().tujuan === 'belajar', `tujuan ${panelData().tujuan}`);
        cek('(2b) klik label tujuan: fokus kembali ke kolom kartu', document.activeElement === kolomKartu(), `aktif ${namaAktif()}`);

        isiDanKirim('KARTU-0001');
        await tunggu(300);
        cek('(3a) kode terkirim dengan tujuan terpilih', window.__catat.length === 1 && window.__catat[0].kode === 'KARTU-0001' && window.__catat[0].tujuan === 'belajar', JSON.stringify(window.__catat));
        cek('(3b) kolom kartu kosong dan terfokus sesudah tap', kolomKartu().value === '' && document.activeElement === kolomKartu(), `nilai "${kolomKartu().value}", aktif ${namaAktif()}`);

        window.__catat.length = 0;
        klikMouse(labelTujuan('pinjam_kembali'));
        isiDanKirim('1234567890');
        await tunggu(300);
        cek('(4) kartu ditempel segera sesudah klik tujuan: tujuan BARU, kode utuh', window.__catat.length === 1 && window.__catat[0].kode === '1234567890' && window.__catat[0].tujuan === 'pinjam_kembali', JSON.stringify(window.__catat));

        kolomCari().focus();
        window.dispatchEvent(new CustomEvent('fokus-kartu'));
        window.dispatchEvent(new CustomEvent('modal-closed', { detail: { id: 'x' } }));
        await tunggu(400);
        cek('(5) mengetik di kolom cari: fokus tidak direbut', document.activeElement === kolomCari(), `aktif ${namaAktif()}`);

        const dialog = document.createElement('div');
        dialog.className = 'fi-modal fi-modal-open';
        document.body.appendChild(dialog);
        document.activeElement.blur();
        window.dispatchEvent(new CustomEvent('fokus-kartu'));
        await tunggu(300);
        cek('(6a) dialog terbuka: fokus tidak direbut', document.activeElement !== kolomKartu(), `aktif ${namaAktif()}`);

        dialog.classList.remove('fi-modal-open');
        window.dispatchEvent(new CustomEvent('modal-closed', { detail: { id: 'x' } }));
        await tunggu(400);
        cek('(6b) dialog ditutup: fokus kembali ke kolom kartu', document.activeElement === kolomKartu(), `aktif ${namaAktif()}`);
        dialog.remove();

        window.__catat.length = 0;
        document.activeElement.blur();
        isiDanKirim('KARTU-0002');
        await tunggu(400);
        cek('(7) fokus sempat hilang, sesudah tap kembali ke kolom kartu', document.activeElement === kolomKartu() && window.__catat.length === 1, `aktif ${namaAktif()}, panggilan ${window.__catat.length}`);

        const radioMembaca = document.querySelector('.kunjungan-panel .tujuan input[value="membaca_buku"]');
        radioMembaca.focus();
        klikPapanKetik(labelTujuan('lainnya'));
        await tunggu(300);
        cek('(8) klik tanpa mouse (detail 0): fokus tidak dipindahkan ke kolom kartu', document.activeElement !== kolomKartu(), `aktif ${namaAktif()}`);
    }

    async function mulaiUji() {
        await tunggu(300);
        await jalankan();
        await lapor(hasil.join('\n') + '\nSELESAI');
    }

    document.addEventListener('alpine:initialized', () => {
        mulaiUji().catch(async (galat) => {
            await lapor(hasil.join('\n') + `\nGAGAL pengecualian [${galat}]\nSELESAI`);
        });
    });
</script>
'@

$html = @"
<!DOCTYPE html>
<html lang="id">
<head><meta charset="utf-8"><title>Uji fokus kunjungan</title></head>
<body>
$htmlPanel
<script>
    window.__catat = [];
    document.addEventListener('alpine:init', () => {
        window.Alpine.magic('wire', () => ({
            catat: async (kode, tujuan) => {
                window.__catat.push({ kode, tujuan });
                setTimeout(() => window.dispatchEvent(new CustomEvent('fokus-kartu')), 30);
            },
            pilihNama: async (kunci, tujuan) => {
                window.__catat.push({ kunci, tujuan });
                setTimeout(() => window.dispatchEvent(new CustomEvent('fokus-kartu')), 30);
            },
        }));
    });
</script>
$skenarioJs
<script src="/livewire.js" data-csrf="uji" data-update-uri="/uji"></script>
</body>
</html>
"@

$port = 8700 + (Get-Random -Maximum 200)
$pendengar = New-Object System.Net.HttpListener
$pendengar.Prefixes.Add("http://127.0.0.1:$port/")
$pendengar.Start()

$profil = Join-Path $folder 'profil'
if (Test-Path -LiteralPath $profil) {
    Remove-Item -LiteralPath $profil -Recurse -Force
}

$hasilUji = $null
$proses = $null

try {
    $argumen = @(
        '--headless=new',
        '--disable-gpu',
        '--no-first-run',
        "--user-data-dir=$profil",
        "http://127.0.0.1:$port/halaman.html"
    )

    $proses = Start-Process -FilePath $Edge -ArgumentList $argumen -PassThru -WindowStyle Hidden
    $batas = [DateTime]::UtcNow.AddSeconds(60)
    $tugas = $null

    while ($null -eq $hasilUji -and [DateTime]::UtcNow -lt $batas) {
        if ($null -eq $tugas) {
            $tugas = $pendengar.GetContextAsync()
        }

        if (-not $tugas.Wait(500)) {
            continue
        }

        $konteks = $tugas.Result
        $tugas = $null
        $jalur = $konteks.Request.Url.AbsolutePath
        $badan = [byte[]]@()
        $tipeIsi = 'text/plain'
        $status = 200

        if ($jalur -eq '/hasil') {
            $pembaca = New-Object System.IO.StreamReader($konteks.Request.InputStream, [System.Text.Encoding]::UTF8)
            $hasilUji = $pembaca.ReadToEnd()
        } elseif ($jalur -eq '/halaman.html') {
            $badan = [System.Text.Encoding]::UTF8.GetBytes($html)
            $tipeIsi = 'text/html; charset=utf-8'
        } elseif ($jalur -eq '/livewire.js') {
            $badan = [System.IO.File]::ReadAllBytes($livewireJs)
            $tipeIsi = 'application/javascript'
        } else {
            $status = 404
        }

        $konteks.Response.StatusCode = $status
        $konteks.Response.ContentType = $tipeIsi
        $konteks.Response.ContentLength64 = $badan.Length
        $konteks.Response.OutputStream.Write($badan, 0, $badan.Length)
        $konteks.Response.OutputStream.Close()
    }
} finally {
    if ($null -ne $proses) {
        & (Join-Path $env:SystemRoot 'System32\taskkill.exe') /PID $proses.Id /T /F | Out-Null
    }

    $pendengar.Stop()
    $pendengar.Close()
}

if ($null -eq $hasilUji) {
    Write-Output 'GAGAL hasil tidak diterima dari halaman.'
    exit 1
}

Write-Output $hasilUji.Trim()

if ($hasilUji -notmatch 'SELESAI' -or $hasilUji -cmatch '(?m)^GAGAL') {
    exit 1
}

exit 0
