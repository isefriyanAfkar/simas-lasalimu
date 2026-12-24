<#
.SYNOPSIS
    Menguji fokus kolom kartu di halaman Kunjungan ASLI (Livewire + dialog Filament sungguhan) di Edge headless.

.DESCRIPTION
    Hanya untuk pemeriksaan di laptop pengembang; tidak dipakai aplikasi.
    Skrip ini:
    - menyiapkan data di DATABASE TEST (scripts/siapkan-data-uji-fokus.php;
      menolak bila database bukan simas_lasalimu_test),
    - menjalankan server PHP bawaan 127.0.0.1:<port acak> dengan environment
      DB_DATABASE=simas_lasalimu_test (bukan dev), lalu menghentikannya di akhir,
    - menjalankan Edge headless dengan port debugging dan menggerakkannya lewat
      Chrome DevTools Protocol: masuk lewat formulir login, membuka
      /guru/kunjungan, lalu KLIK TETIKUS dan KETIKAN papan ketik sungguhan
      (Input.dispatchMouseEvent dan Input.dispatchKeyEvent, bukan peristiwa tiruan).

    Kasus (tiap kasus memuat ulang halaman; jeda sesudah dialog tertutup meniru
    petugas manusia, lalu tanpa mengklik apa pun kartu diketik 10 angka + Enter):
    1. batal lalu langsung tap        2. tidak jadi batal lalu tap
    3. Esc lalu tap                    4. klik di luar dialog lalu tap
    5. fokus di body, 10 angka + Enter masuk utuh (karakter pertama tidak hilang)
    6. mengetik angka NIS di kolom cari tidak direbut
    7. klik tujuan (tetikus sungguhan) lalu langsung tap, tujuan benar

    Tiap kasus yang gagal mencetak catatan fokus (urutan focusin/focusout dan
    peristiwa modal-closed beserta document.activeElement-nya) untuk diagnosis.
    Keluar dengan kode 0 kalau semua LULUS, 1 kalau ada yang GAGAL.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts\uji-fokus-halaman-asli.ps1
#>
param(
    [string]$Edge = 'C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe'
)

$ErrorActionPreference = 'Stop'

$akar = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '..')).Path
$folder = Join-Path ([System.IO.Path]::GetTempPath()) 'uji-fokus-halaman-asli'
New-Item -ItemType Directory -Force -Path $folder | Out-Null
$berkasData = Join-Path $folder 'data.json'
if (Test-Path -LiteralPath $berkasData) { Remove-Item -LiteralPath $berkasData -Force }

& php (Join-Path $akar 'scripts\siapkan-data-uji-fokus.php') $berkasData
if ($LASTEXITCODE -ne 0 -or -not (Test-Path -LiteralPath $berkasData)) {
    Write-Output 'GAGAL data uji tidak bisa disiapkan di database test.'
    exit 1
}

$data = Get-Content -LiteralPath $berkasData -Raw | ConvertFrom-Json
$siswa = @($data.siswa)

$portApp = 8900 + (Get-Random -Maximum 200)
$portCdp = 9300 + (Get-Random -Maximum 200)
$basis = "http://127.0.0.1:$portApp"

$env:APP_ENV = 'local'
$env:APP_URL = $basis
$env:DB_DATABASE = 'simas_lasalimu_test'
$env:DB_URL = ''

$keluaranServer = Join-Path $folder 'server.log'
$galatServer = Join-Path $folder 'server-galat.log'
$server = $null
$prosesEdge = $null
$ws = $null
$idPerintah = 0

function Kirim-Cdp([string]$metode, $parameter = @{}) {
    $script:idPerintah++
    $nomor = $script:idPerintah
    $pesan = @{ id = $nomor; method = $metode; params = $parameter } | ConvertTo-Json -Depth 12 -Compress
    $byte = [System.Text.Encoding]::UTF8.GetBytes($pesan)
    $segmen = New-Object System.ArraySegment[byte] -ArgumentList @(, $byte)
    $script:ws.SendAsync($segmen, [System.Net.WebSockets.WebSocketMessageType]::Text, $true, [System.Threading.CancellationToken]::None).Wait()

    while ($true) {
        $penyangga = New-Object byte[] 262144
        $teks = New-Object System.Text.StringBuilder
        do {
            $segmenTerima = New-Object System.ArraySegment[byte] -ArgumentList @(, $penyangga)
            $tugas = $script:ws.ReceiveAsync($segmenTerima, [System.Threading.CancellationToken]::None)
            if (-not $tugas.Wait(90000)) { throw "CDP tidak menjawab $metode" }
            [void]$teks.Append([System.Text.Encoding]::UTF8.GetString($penyangga, 0, $tugas.Result.Count))
        } while (-not $tugas.Result.EndOfMessage)

        $objek = $teks.ToString() | ConvertFrom-Json
        if ($null -ne $objek.id -and $objek.id -eq $nomor) {
            if ($null -ne $objek.error) { throw "CDP galat $metode : $($objek.error.message)" }
            return $objek.result
        }
    }
}

function JS([string]$ekspresi) {
    $hasil = Kirim-Cdp 'Runtime.evaluate' @{ expression = $ekspresi; awaitPromise = $true; returnByValue = $true }
    if ($null -ne $hasil.exceptionDetails) {
        throw "JS galat: $($hasil.exceptionDetails.text) $($hasil.exceptionDetails.exception.description)"
    }

    return $hasil.result.value
}

function Tunggu([string]$kondisi, [int]$ms = 15000) {
    $js = '(async () => { const t = Date.now(); while (Date.now() - t < ' + $ms + ') { try { if (' + $kondisi + ') return true; } catch (e) {} await new Promise(r => setTimeout(r, 50)); } return false; })()'

    $batas = [DateTime]::UtcNow.AddMilliseconds($ms + 5000)
    while ($true) {
        try {
            return [bool](JS $js)
        } catch {
            # Halaman berpindah di tengah pemeriksaan (mis. sesudah masuk): ulangi.
            if ($_.Exception.Message -notmatch 'navigated|Cannot find context|Execution context' -or [DateTime]::UtcNow -gt $batas) { throw }
            Start-Sleep -Milliseconds 300
        }
    }
}

function Jeda([int]$ms) {
    [void](JS ('new Promise(r => setTimeout(() => r(true), ' + $ms + '))'))
}

function Titik([string]$elemenJs) {
    $js = '(() => { const e = ' + $elemenJs + '; if (!e) return null; e.scrollIntoView({block:"center"}); const r = e.getBoundingClientRect(); return { x: r.x + r.width / 2, y: r.y + r.height / 2 }; })()'
    $t = JS $js
    if ($null -eq $t) { throw "Elemen tidak ada: $elemenJs" }

    return $t
}

function Klik-Titik([double]$x, [double]$y) {
    [void](Kirim-Cdp 'Input.dispatchMouseEvent' @{ type = 'mouseMoved'; x = $x; y = $y })
    [void](Kirim-Cdp 'Input.dispatchMouseEvent' @{ type = 'mousePressed'; x = $x; y = $y; button = 'left'; clickCount = 1 })
    [void](Kirim-Cdp 'Input.dispatchMouseEvent' @{ type = 'mouseReleased'; x = $x; y = $y; button = 'left'; clickCount = 1 })
}

function Klik([string]$elemenJs) {
    $t = Titik $elemenJs
    Klik-Titik $t.x $t.y
}

function Tekan-Tombol([string]$kunci, [string]$kode, [int]$vk, [string]$teks = '') {
    $baris = @{ type = 'keyDown'; key = $kunci; code = $kode; windowsVirtualKeyCode = $vk }
    if ($teks -ne '') { $baris.text = $teks; $baris.unmodifiedText = $teks } else { $baris.type = 'rawKeyDown' }
    [void](Kirim-Cdp 'Input.dispatchKeyEvent' $baris)
    [void](Kirim-Cdp 'Input.dispatchKeyEvent' @{ type = 'keyUp'; key = $kunci; code = $kode; windowsVirtualKeyCode = $vk })
}

function Ketik([string]$teks) {
    foreach ($huruf in $teks.ToCharArray()) {
        $kodeTombol = if ($huruf -match '[0-9]') { "Digit$huruf" } else { "Key$([char]::ToUpper($huruf))" }
        Tekan-Tombol ([string]$huruf) $kodeTombol ([int][char]::ToUpper($huruf)) ([string]$huruf)
    }
}

function Tekan-Enter { Tekan-Tombol 'Enter' 'Enter' 13 "`r" }

function Tekan-Esc { Tekan-Tombol 'Escape' 'Escape' 27 }

function Aktif { return [string](JS '(() => { const e = document.activeElement; if (!e) return "null"; return e.tagName.toLowerCase() + (e.type ? "[" + e.type + "]" : "") + (e.classList && e.classList.length ? "." + e.classList[0] : "") + (e === document.querySelector(".kunjungan-panel .kartu input") ? "=KARTU" : ""); })()') }

function Buka-Halaman {
    [void](Kirim-Cdp 'Page.navigate' @{ url = "$basis/guru/kunjungan" })
    if (-not (Tunggu '!!document.querySelector(".kunjungan-panel .kartu input") && document.readyState === "complete"' 30000)) {
        throw 'Halaman Kunjungan tidak termuat.'
    }
    Jeda 800
}

$ringkasan = New-Object System.Collections.Generic.List[string]
$gagal = $false

function Catat([string]$nama, [bool]$lulus, [string]$info) {
    if (-not $lulus) { $script:gagal = $true }
    $script:ringkasan.Add(("{0} {1} [{2}]" -f $(if ($lulus) { 'LULUS' } else { 'GAGAL' }), $nama, $info))
}

function Catatan-Fokus {
    return ((JS 'window.__log.slice(-14).join(" | ")'))
}

function Tap-Dan-Tunggu([string]$kode, [string]$nama, [int]$ms = 6000) {
    Ketik $kode
    Tekan-Enter
    return (Tunggu ('(document.querySelector(".kunjungan-panel .hasil .nama")?.textContent ?? "").includes("' + $nama + '")') $ms)
}

function Tombol-Dialog([string]$teks) {
    return 'Array.from(document.querySelectorAll(".fi-modal-open .fi-modal-footer button")).find(b => b.textContent.trim() === "' + $teks + '")'
}

function Buka-Dialog-Batal([string]$nama) {
    $tombolBatal = 'Array.from(Array.from(document.querySelectorAll(".fi-ta-row")).find(r => r.textContent.includes("' + $nama + '"))?.querySelectorAll("button, a") ?? []).find(b => b.textContent.trim() === "Batalkan")'
    Klik $tombolBatal
    return (Tunggu '!!document.querySelector(".fi-modal-open .fi-modal-footer button")' 8000)
}

try {
    $server = Start-Process -FilePath 'php' -ArgumentList @('-S', "127.0.0.1:$portApp", (Join-Path $akar 'vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php')) -WorkingDirectory (Join-Path $akar 'public') -PassThru -WindowStyle Hidden -RedirectStandardOutput $keluaranServer -RedirectStandardError $galatServer

    $siap = $false
    $batasServer = [DateTime]::UtcNow.AddSeconds(60)
    while (-not $siap -and [DateTime]::UtcNow -lt $batasServer) {
        try {
            $jawab = Invoke-WebRequest -Uri "$basis/guru/login" -UseBasicParsing -TimeoutSec 10
            $siap = $jawab.StatusCode -eq 200
        } catch {
            $siap = $false
        }
    }
    if (-not $siap) { throw 'Server PHP lokal tidak siap.' }

    $profil = Join-Path $folder 'profil'
    if (Test-Path -LiteralPath $profil) { Remove-Item -LiteralPath $profil -Recurse -Force }

    $prosesEdge = Start-Process -FilePath $Edge -ArgumentList @('--headless=new', '--disable-gpu', '--no-first-run', '--window-size=1280,900', "--remote-debugging-port=$portCdp", "--user-data-dir=$profil", 'about:blank') -PassThru -WindowStyle Hidden

    $target = $null
    $batasEdge = [DateTime]::UtcNow.AddSeconds(30)
    while ($null -eq $target -and [DateTime]::UtcNow -lt $batasEdge) {
        try {
            $daftar = Invoke-RestMethod -Uri "http://127.0.0.1:$portCdp/json" -TimeoutSec 5
            $target = @($daftar | Where-Object { $_.type -eq 'page' })[0]
        } catch {
            $target = $null
        }
    }
    if ($null -eq $target) { throw 'Edge tidak membuka port debugging.' }

    $ws = New-Object System.Net.WebSockets.ClientWebSocket
    $ws.ConnectAsync([Uri]$target.webSocketDebuggerUrl, [System.Threading.CancellationToken]::None).Wait()

    [void](Kirim-Cdp 'Page.enable')
    [void](Kirim-Cdp 'Runtime.enable')
    [void](Kirim-Cdp 'Emulation.setFocusEmulationEnabled' @{ enabled = $true })

    $sisipan = @'
window.__log = [];
const __t0 = performance.now();
const __d = (e) => !e ? 'null' : (e.tagName ? e.tagName.toLowerCase() : String(e)) + (e.type ? '[' + e.type + ']' : '') + (e.classList && e.classList.length ? '.' + e.classList[0] : '') + (e.tagName === 'BUTTON' || e.tagName === 'A' ? '"' + (e.textContent || '').trim().slice(0, 12) + '"' : '') + (e.closest && e.closest('.fi-modal') ? '{modal' + (e.closest('.fi-modal-open') ? ':terbuka' : ':tutup') + '}' : '');
const __cat = (s) => window.__log.push(Math.round(performance.now() - __t0) + ' ' + s);
document.addEventListener('focusin', (e) => __cat('focusin ' + __d(e.target)), true);
document.addEventListener('focusout', (e) => __cat('focusout ' + __d(e.target)), true);
window.__pel = {};
const __tambah = EventTarget.prototype.addEventListener;
const __lepas = EventTarget.prototype.removeEventListener;
const __namaTarget = (t) => t === document ? 'document' : (t === window ? 'window' : null);
EventTarget.prototype.addEventListener = function (tipe, fn, opsi) {
    const n = __namaTarget(this);
    if (n) { (window.__pel[n + ':' + tipe] ??= new Set()).add(fn); }
    return __tambah.call(this, tipe, fn, opsi);
};
EventTarget.prototype.removeEventListener = function (tipe, fn, opsi) {
    const n = __namaTarget(this);
    if (n) { window.__pel[n + ':' + tipe]?.delete(fn); }
    return __lepas.call(this, tipe, fn, opsi);
};
window.__hookCommit = 0;
let __livewire;
Object.defineProperty(window, 'Livewire', {
    configurable: true,
    get() { return __livewire; },
    set(v) {
        if (v && typeof v.hook === 'function' && !v.__dibungkus) {
            const asli = v.hook.bind(v);
            v.hook = (nama, panggil) => {
                const lepas = asli(nama, panggil);
                if (nama !== 'commit') { return lepas; }
                window.__hookCommit++;
                return () => { window.__hookCommit--; return lepas(); };
            };
            v.__dibungkus = true;
        }
        __livewire = v;
    },
});
const __fetchAsli = window.fetch.bind(window);
window.fetch = (...a) => { __cat('fetch ' + (typeof a[0] === 'string' ? a[0] : a[0].url)); return __fetchAsli(...a).then((r) => { __cat('fetch ' + r.status); return r; }); };
window.addEventListener('submit', (e) => __cat('submit ' + e.target.tagName + (e.defaultPrevented ? ' dicegah' : ' TIDAK dicegah')), false);
window.addEventListener('modal-closed', () => { __cat('modal-closed aktif=' + __d(document.activeElement)); setTimeout(() => __cat('modal-closed+150ms aktif=' + __d(document.activeElement)), 150); });
'@
    [void](Kirim-Cdp 'Page.addScriptToEvaluateOnNewDocument' @{ source = $sisipan })

    [void](Kirim-Cdp 'Page.navigate' @{ url = "$basis/guru/login" })
    if (-not (Tunggu '!!document.querySelector("input[type=password]") && document.readyState === "complete" && typeof window.Livewire === "object" && !!document.querySelector("[wire\\:id]")' 30000)) { throw 'Halaman login tidak termuat.' }
    Jeda 2000
    Klik 'document.querySelector("input[type=text], input:not([type])")'
    Ketik ($data.username.ToLower())
    Klik 'document.querySelector("input[type=password]")'
    Ketik 'password'
    Tekan-Enter
    Jeda 1500
    if (JS 'location.pathname.includes("login")') { Klik 'document.querySelector("button[type=submit]")' }
    if (-not (Tunggu 'location.pathname.startsWith("/guru") && !location.pathname.includes("login")' 30000)) { throw ('Masuk gagal (tidak keluar dari halaman login): ' + (JS 'location.href + " :: " + document.body.innerText.replace(/\s+/g, " ").slice(0, 400) + " :: log=" + window.__log.slice(-8).join(" | ") + " :: Livewire=" + typeof window.Livewire + " Alpine=" + typeof window.Alpine + " scripts=" + Array.from(document.scripts).map(s => s.src.replace(location.origin, "")).join(";") + " :: kolom " + Array.from(document.querySelectorAll("input")).map(i => i.type + "=" + (i.type === "password" ? i.value.length : i.value)).join(",")')) }

    # --- Kasus 1: batal lalu langsung tap -----------------------------------
    Buka-Halaman
    $awal = Aktif
    [void](Tap-Dan-Tunggu $siswa[0].kode $siswa[0].nama)
    $bukaDialog = Buka-Dialog-Batal $siswa[0].nama
    Klik (Tombol-Dialog 'Konfirmasi')
    [void](Tunggu ('!document.querySelector(".fi-modal-open") && !Array.from(document.querySelectorAll(".fi-ta-row")).some(r => r.textContent.includes("' + $siswa[0].nama + '"))') 10000)
    Jeda 800
    $aktif = Aktif
    $ok = Tap-Dan-Tunggu $siswa[1].kode $siswa[1].nama
    Catat '(1) batal lalu langsung tap, tanpa klik; fokus di kolom kartu sesudah dialog' ($ok -and $aktif -like '*=KARTU') "awal $awal, dialog terbuka $bukaDialog, aktif sesudah dialog $aktif, catatan: $(Catatan-Fokus)"

    # --- Kasus 2: tidak jadi batal lalu tap ---------------------------------
    Buka-Halaman
    [void](Tap-Dan-Tunggu $siswa[2].kode $siswa[2].nama)
    $bukaDialog = Buka-Dialog-Batal $siswa[2].nama
    Klik (Tombol-Dialog 'Batal')
    [void](Tunggu '!document.querySelector(".fi-modal-open")' 10000)
    Jeda 800
    $aktif = Aktif
    $ok = Tap-Dan-Tunggu $siswa[3].kode $siswa[3].nama
    Catat '(2) tidak jadi batal lalu tap, tanpa klik; fokus di kolom kartu sesudah dialog' ($ok -and $aktif -like '*=KARTU') "dialog terbuka $bukaDialog, aktif sesudah dialog $aktif, catatan: $(Catatan-Fokus)"

    # --- Kasus 3: Esc lalu tap ----------------------------------------------
    Buka-Halaman
    [void](Tap-Dan-Tunggu $siswa[4].kode $siswa[4].nama)
    $bukaDialog = Buka-Dialog-Batal $siswa[4].nama
    Tekan-Esc
    [void](Tunggu '!document.querySelector(".fi-modal-open")' 10000)
    Jeda 800
    $aktif = Aktif
    $ok = Tap-Dan-Tunggu $siswa[5].kode $siswa[5].nama
    Catat '(3) Esc lalu tap, tanpa klik; fokus di kolom kartu sesudah dialog' ($ok -and $aktif -like '*=KARTU') "dialog terbuka $bukaDialog, aktif sesudah dialog $aktif, catatan: $(Catatan-Fokus)"

    # --- Kasus 4: klik di luar dialog lalu tap ------------------------------
    Buka-Halaman
    [void](Tap-Dan-Tunggu $siswa[6].kode $siswa[6].nama)
    $bukaDialog = Buka-Dialog-Batal $siswa[6].nama
    Klik-Titik 6 6
    [void](Tunggu '!document.querySelector(".fi-modal-open")' 10000)
    Jeda 800
    $aktif = Aktif
    $ok = Tap-Dan-Tunggu $siswa[7].kode $siswa[7].nama
    Catat '(4) klik di luar dialog lalu tap, tanpa klik; fokus di kolom kartu sesudah dialog' ($ok -and $aktif -like '*=KARTU') "dialog terbuka $bukaDialog, aktif sesudah dialog $aktif, catatan: $(Catatan-Fokus)"

    # --- Kasus 5: fokus di body, 10 angka + Enter masuk utuh ----------------
    Buka-Halaman
    [void](JS 'document.activeElement.blur(); true')
    $aktifAwal = Aktif
    $ok = Tap-Dan-Tunggu $siswa[8].kode $siswa[8].nama
    Catat '(5) fokus di body: 10 angka + Enter masuk utuh' $ok "aktif awal $aktifAwal, catatan: $(Catatan-Fokus)"

    # --- Kasus 6: angka NIS di kolom cari tidak direbut ---------------------
    Buka-Halaman
    Klik 'document.querySelector(".kunjungan-panel .cari input")'
    Ketik '12345'
    Jeda 900
    $nilai = [string](JS 'document.querySelector(".kunjungan-panel .cari input").value')
    $aktif = Aktif
    Catat '(6) mengetik angka NIS di kolom cari tidak direbut' ($nilai -eq '12345' -and $aktif -like 'input*') "nilai kolom cari ""$nilai"", aktif $aktif, catatan: $(Catatan-Fokus)"

    # --- Kasus 7: klik tujuan (tetikus sungguhan) lalu langsung tap ---------
    Buka-Halaman
    Klik 'document.querySelector(".kunjungan-panel .tujuan input[value=belajar]").closest("label")'
    Jeda 300
    $aktif = Aktif
    $ok = Tap-Dan-Tunggu $siswa[9].kode $siswa[9].nama
    $tujuanTabel = [bool](JS ('Array.from(document.querySelectorAll(".fi-ta-row")).some(r => r.textContent.includes("' + $siswa[9].nama + '") && r.textContent.includes("Belajar"))'))
    Catat '(7) klik tujuan lalu langsung tap: tujuan Belajar' ($ok -and $tujuanTabel) "aktif sesudah klik tujuan $aktif, hasil tampil $ok, tujuan di tabel $tujuanTabel, catatan: $(Catatan-Fokus)"

    # --- Kasus 8: pendengar dan hook tidak ganda sesudah render ulang dan navigasi SPA
    Buka-Halaman
    $pelacak = 'JSON.stringify({ dok: ["keydown","focusin","focusout"].map(t => t + "=" + (window.__pel["document:" + t]?.size ?? 0)), win: ["modal-closed","fokus-kartu","click","x-modal-opened"].map(t => t + "=" + (window.__pel["window:" + t]?.size ?? 0)), hook: window.__hookCommit })'
    $sebelum = [string](JS $pelacak)
    [void](Tap-Dan-Tunggu $siswa[10].kode $siswa[10].nama)
    Klik 'document.querySelector(".kunjungan-panel .cari input")'
    Ketik 'ab'
    Jeda 900
    $sesudahRender = [string](JS $pelacak)
    Klik 'Array.from(document.querySelectorAll("a")).find(a => a.getAttribute("href") === location.origin + "/guru")'
    [void](Tunggu '!!document.querySelector("body") && location.pathname === "/guru" && !document.querySelector(".kunjungan-panel")' 20000)
    Jeda 500
    Klik 'Array.from(document.querySelectorAll("a")).find(a => (a.getAttribute("href") ?? "").endsWith("/guru/kunjungan"))'
    $kembali = Tunggu '!!document.querySelector(".kunjungan-panel .kartu input") && location.pathname.endsWith("/guru/kunjungan")' 20000
    Jeda 800
    $sesudahNavigasi = [string](JS $pelacak)
    $fokusSesudahNavigasi = Aktif
    Catat '(8) pendengar dan hook tidak ganda sesudah render ulang dan navigasi SPA bolak-balik' ($kembali -and $sebelum -eq $sesudahRender -and $sebelum -eq $sesudahNavigasi) "sebelum $sebelum; sesudah render ulang $sesudahRender; sesudah navigasi $sesudahNavigasi; kembali ke halaman $kembali; fokus $fokusSesudahNavigasi"
} catch {
    $gagal = $true
    $ringkasan.Add("GAGAL pengecualian [$($_.Exception.Message)]")
} finally {
    if ($null -ne $ws) { try { $ws.Dispose() } catch {} }
    $taskkill = Join-Path $env:SystemRoot 'System32\taskkill.exe'
    if ($null -ne $prosesEdge) { & $taskkill /PID $prosesEdge.Id /T /F | Out-Null }
    if ($null -ne $server) { & $taskkill /PID $server.Id /T /F | Out-Null }
}

$ringkasan | ForEach-Object { Write-Output $_ }

if ($gagal) { exit 1 }

exit 0
