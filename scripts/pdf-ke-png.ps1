<#
.SYNOPSIS
    Merender setiap halaman sebuah PDF menjadi PNG, untuk memeriksa tata letak cetak.

.DESCRIPTION
    Memakai Windows.Data.Pdf (bawaan Windows 10/11), jadi tidak butuh pdftoppm.
    Hanya untuk pemeriksaan di laptop pengembang; tidak dipakai aplikasi.
    Setiap halaman ditulis sebagai <nama-pdf>-<nomor>.png di folder keluaran.

.PARAMETER Pdf
    Path file PDF yang dirender.

.PARAMETER FolderKeluaran
    Folder tempat PNG ditulis. Dibuat kalau belum ada.

.PARAMETER Lebar
    Lebar gambar dalam piksel (bawaan 1400).

.EXAMPLE
    powershell -File scripts\pdf-ke-png.ps1 -Pdf C:\temp\kartu.pdf -FolderKeluaran C:\temp\png
#>
param(
    [Parameter(Mandatory = $true)][string]$Pdf,
    [Parameter(Mandatory = $true)][string]$FolderKeluaran,
    [int]$Lebar = 1400
)

$Pdf = (Resolve-Path -LiteralPath $Pdf).Path
New-Item -ItemType Directory -Force -Path $FolderKeluaran | Out-Null
$FolderKeluaran = (Resolve-Path -LiteralPath $FolderKeluaran).Path
$nama = [System.IO.Path]::GetFileNameWithoutExtension($Pdf)

Add-Type -AssemblyName System.Runtime.WindowsRuntime
$null = [Windows.Storage.StorageFile, Windows.Storage, ContentType = WindowsRuntime]
$null = [Windows.Data.Pdf.PdfDocument, Windows.Data.Pdf, ContentType = WindowsRuntime]
$null = [Windows.Storage.Streams.InMemoryRandomAccessStream, Windows.Storage.Streams, ContentType = WindowsRuntime]

$asTaskGeneric = ([System.WindowsRuntimeSystemExtensions].GetMethods() | Where-Object { $_.Name -eq 'AsTask' -and $_.GetParameters().Count -eq 1 -and $_.GetParameters()[0].ParameterType.Name -eq 'IAsyncOperation`1' })[0]

function Tunggu($op, [Type]$tipe) {
    $task = $asTaskGeneric.MakeGenericMethod($tipe).Invoke($null, @($op))
    $task.Wait() | Out-Null
    $task.Result
}

function TungguAksi($op) {
    $m = [System.WindowsRuntimeSystemExtensions].GetMethods() | Where-Object { $_.Name -eq 'AsTask' -and $_.GetParameters().Count -eq 1 -and $_.GetParameters()[0].ParameterType.Name -eq 'IAsyncAction' }
    $task = $m[0].Invoke($null, @($op))
    $task.Wait() | Out-Null
}

$file = Tunggu ([Windows.Storage.StorageFile]::GetFileFromPathAsync($Pdf)) ([Windows.Storage.StorageFile])
$doc = Tunggu ([Windows.Data.Pdf.PdfDocument]::LoadFromFileAsync($file)) ([Windows.Data.Pdf.PdfDocument])
"halaman: $($doc.PageCount)"

for ($i = 0; $i -lt $doc.PageCount; $i++) {
    $page = $doc.GetPage($i)
    $opsi = New-Object Windows.Data.Pdf.PdfPageRenderOptions
    $opsi.DestinationWidth = $Lebar
    $stream = New-Object Windows.Storage.Streams.InMemoryRandomAccessStream
    TungguAksi ($page.RenderToStreamAsync($stream, $opsi))
    $net = [System.IO.WindowsRuntimeStreamExtensions]::AsStreamForRead($stream.GetInputStreamAt(0))
    $tujuan = Join-Path $FolderKeluaran ("{0}-{1}.png" -f $nama, ($i + 1))
    $out = [System.IO.File]::Create($tujuan)
    $net.CopyTo($out)
    $out.Close()
    $tujuan
}

[Environment]::Exit(0)
