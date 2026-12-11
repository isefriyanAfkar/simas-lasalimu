<#
.SYNOPSIS
    Menguji hitung mundur penolakan masuk (window.hitungMundurMasuk) di Edge headless.

.DESCRIPTION
    Hanya untuk pemeriksaan di laptop pengembang; tidak dipakai aplikasi.
    Skrip ini merakit halaman uji statis di folder sementara, berisi:
    - isi resources/views/filament/pages/auth/login/skrip.blade.php apa adanya
      (hanya komentar Blade di awal yang dibuang),
    - Alpine dari vendor/livewire/livewire/dist/livewire.js,
    - tiruan markup login Filament (form#form, kolom #form.username, galat
      #form.username-error, tombol submit), dan
    - skenario yang meniru jawaban server dengan mengganti elemen komponen,
      seperti morph Livewire saat wire:key berganti.
    Halaman dijalankan dengan msedge --headless=new --dump-dom, lalu baris
    hasil (LULUS/GAGAL) dibaca dari DOM. Skenarionya memakai sisa detik 3,
    jadi satu lari memakan sekitar 10 detik waktu nyata.

    Yang dibuktikan: (1) angka hitung mundur turun, (2) tombol Masuk mati
    selama hitung mundur, (3) tombol aktif lagi dan pesan hilang saat nama
    pengguna diubah, lalu mati lagi saat dikembalikan, (4) pesan hilang dan
    tombol aktif saat waktunya habis, ditambah: jawaban server tanpa
    penolakan mengaktifkan tombol dan membiarkan galat lain, dan komponen
    lama berhenti setelah diganti.

    Keluar dengan kode 0 kalau semua LULUS, 1 kalau ada yang GAGAL atau
    hasil tidak terbaca.

.PARAMETER Edge
    Path msedge.exe (bawaan lokasi pemasangan Edge di Windows).

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\uji-hitung-mundur-masuk.ps1
#>
param(
    [string]$Edge = 'C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe'
)

$ErrorActionPreference = 'Stop'

$akar = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$skripBlade = Join-Path $akar 'resources\views\filament\pages\auth\login\skrip.blade.php'
$livewireJs = Join-Path $akar 'vendor\livewire\livewire\dist\livewire.js'

$folder = Join-Path ([System.IO.Path]::GetTempPath()) 'uji-hitung-mundur-masuk'
New-Item -ItemType Directory -Force -Path $folder | Out-Null
$halaman = Join-Path $folder 'halaman.html'
$profil = Join-Path $folder 'profil-edge'

$skrip = [System.IO.File]::ReadAllText($skripBlade, [System.Text.Encoding]::UTF8)
$skrip = [regex]::Replace($skrip, '(?s)\{\{--.*?--\}\}', '')
$urlLivewire = ([System.Uri]$livewireJs).AbsoluteUri

$skenario = @'
<script>
    const hasil = [];
    const tunggu = (ms) => new Promise((selesai) => setTimeout(selesai, ms));
    const kolom = () => document.getElementById('form.username');
    const tombol = () => document.querySelector('#form button[type="submit"]');
    const pesan = () => document.getElementById('form.username-error');
    const pesanTampil = () => !pesan().hidden;

    function cek(nama, kondisi, info) {
        hasil.push(`${kondisi ? 'LULUS' : 'GAGAL'} ${nama} [${info}]`);
    }

    function keadaan() {
        return `tombol ${tombol().disabled ? 'mati' : 'aktif'}, pesan ${pesanTampil() ? 'tampil' : 'tersembunyi'}: "${pesan().textContent.trim()}"`;
    }

    function jawabanServer(sisaDetik, namaPengguna, teksGalat) {
        pesan().hidden = false;
        pesan().textContent = teksGalat;
        tombol().disabled = false;
        document.getElementById('wadah').innerHTML =
            `<div x-data="hitungMundurMasuk($el.dataset)" data-sisa-detik="${sisaDetik}" data-nama-pengguna="${namaPengguna}" hidden></div>`;
    }

    function ketik(nilai) {
        kolom().value = nilai;
        kolom().dispatchEvent(new Event('input', { bubbles: true }));
    }

    async function jalankan() {
        kolom().value = ' BUDI ';
        jawabanServer('3', 'budi', 'Terlalu banyak percobaan masuk. Coba lagi dalam 3 detik.');
        await tunggu(100);
        cek('awal: tombol mati dan pesan 3 detik', tombol().disabled && pesanTampil() && pesan().textContent.includes('dalam 3 detik.'), keadaan());

        await tunggu(1100);
        cek('(1) angka turun ke 2 detik', pesan().textContent === 'Terlalu banyak percobaan masuk. Coba lagi dalam 2 detik.', keadaan());
        cek('(2) tombol mati selama hitung mundur', tombol().disabled, keadaan());

        ketik('guru.b');
        await tunggu(50);
        cek('(3) nama diubah: tombol aktif dan pesan hilang', !tombol().disabled && !pesanTampil(), keadaan());

        ketik('Budi');
        await tunggu(50);
        cek('(3b) nama dikembalikan: tombol mati dan pesan tampil lagi', tombol().disabled && pesanTampil() && /dalam [12] detik\.$/.test(pesan().textContent), keadaan());

        await tunggu(2300);
        cek('(4) waktu habis: pesan hilang dan tombol aktif', !tombol().disabled && !pesanTampil(), keadaan());

        jawabanServer('', '', 'Kredensial yang diberikan tidak dapat ditemukan.');
        tombol().disabled = true;
        await tunggu(100);
        cek('jawaban tanpa penolakan: tombol aktif, galat lain dibiarkan', !tombol().disabled && pesanTampil() && pesan().textContent === 'Kredensial yang diberikan tidak dapat ditemukan.', keadaan());

        ketik('budi');
        jawabanServer('5', 'budi', 'Terlalu banyak percobaan masuk. Coba lagi dalam 5 detik.');
        await tunggu(100);
        jawabanServer('', '', 'Kredensial yang diberikan tidak dapat ditemukan.');
        await tunggu(1300);
        cek('komponen lama berhenti setelah diganti', !tombol().disabled && pesan().textContent === 'Kredensial yang diberikan tidak dapat ditemukan.', keadaan());

        document.getElementById('hasil').textContent = hasil.join('\n') + '\nSELESAI';
    }

    document.addEventListener('alpine:initialized', () => {
        jalankan().catch((galat) => {
            document.getElementById('hasil').textContent = hasil.join('\n') + `\nGAGAL pengecualian [${galat}]\nSELESAI`;
        });
    });
</script>
'@

$html = @"
<!DOCTYPE html>
<html lang="id">
<head><meta charset="utf-8"><title>Uji hitung mundur masuk</title></head>
<body>
<form id="form" onsubmit="return false">
    <input id="form.username" type="text" autocomplete="username">
    <p id="form.username-error" data-validation-error>Terlalu banyak percobaan masuk. Coba lagi dalam 3 detik.</p>
    <input id="form.password" type="password">
    <button type="submit">Masuk</button>
</form>
<div id="wadah"></div>
<pre id="hasil">BELUM</pre>
$skrip
$skenario
<script src="$urlLivewire" data-csrf="uji" data-update-uri="/uji"></script>
</body>
</html>
"@

[System.IO.File]::WriteAllText($halaman, $html, (New-Object System.Text.UTF8Encoding $false))

$argumen = @(
    '--headless=new',
    '--disable-gpu',
    '--no-first-run',
    '--allow-file-access-from-files',
    "--user-data-dir=$profil",
    '--virtual-time-budget=15000',
    '--dump-dom',
    ([System.Uri]$halaman).AbsoluteUri
)

$dom = & $Edge @argumen 2>$null | Out-String

$cocok = [regex]::Match($dom, '(?s)<pre id="hasil">(.*?)</pre>')
if (-not $cocok.Success) {
    Write-Output 'GAGAL hasil tidak terbaca dari DOM.'
    exit 1
}

$hasil = [System.Net.WebUtility]::HtmlDecode($cocok.Groups[1].Value).Trim()
Write-Output $hasil

if ($hasil -notmatch 'SELESAI' -or $hasil -match 'GAGAL') {
    exit 1
}

exit 0
