<?php

namespace App\Filament\Support;

use App\Domains\Academic\Enums\KertasCetak;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Academic\Services\DokumenRoster;
use App\Domains\Academic\Services\IsiCetakRoster;
use App\Domains\Academic\Services\JenisDokumenRoster;
use App\Domains\Academic\Services\PdfRoster;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use App\Domains\Foundation\Enums\StatusDokumen;
use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\AlamatVerifikasi;
use App\Domains\Foundation\Services\DaftarJenisDokumen;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Services\GambarQr;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Aksi roster pada sebuah versi roster, dipakai di daftar versi Roster
 * Pelajaran (versi baris itu) dan di Lihat Jadwal (versi yang sedang
 * dilihat). Namanya tetap "cetakPdf"; label dan perilakunya mengikuti
 * keadaan versi dan dokumen resminya (DokumenResmiService):
 * - Versi Draf: "Cetak PDF", pratinjau bertanda "DRAF — belum disetujui"
 *   tanpa QR (bukan dokumen resmi), dengan pilihan kertas.
 * - Versi Terbit tanpa dokumen aktif, atau dokumennya masih Draf (juga
 *   sesudah Ditolak atau Dicabut): "Ajukan persetujuan", dengan pilihan
 *   kertas, memanggil DokumenResmiService::susun lalu ajukan.
 * - Dokumen Menunggu: "Pratinjau", PDF DRAF dari isi saat ini, tanpa QR.
 * - Dokumen Disetujui: "Cetak PDF" dari salinan beku
 *   (salinanTerverifikasi) dengan QR yang mengarah ke halaman verifikasi.
 * Pilihan kertas: kertas yang tidak muat menurut PdfRoster::alasanTidakMuat
 * tampil nonaktif dengan alasannya, bawaannya kertas pertama yang muat
 * (urutan KertasCetak), dan kalau tidak ada yang muat tampil
 * PESAN_TIDAK_ADA_KERTAS. Isi cetak versi Draf disusun DokumenRoster
 * sekali per permintaan (dipakai formulir dan aksi). Cetak yang ditolak
 * (guru tanpa kode, pengaturan tanda tangan belum lengkap, atau waktu dan
 * memori membuat PDF habis, atau pengajuan yang ditolak aturan dokumen)
 * menjadi notifikasi. Galat lain saat membuat PDF dicatat ke log galat dan
 * menjadi notifikasi PESAN_GAGAL, tanpa unduhan. Aksi hanya memanggil
 * Service; hak melihat mengikuti VersiRosterPolicy (view), hak mengajukan
 * dijaga JenisDokumenRoster (izin Update:VersiRoster) di Service.
 */
final class AksiCetakRoster
{
    /**
     * Pesan untuk galat lain saat membuat PDF; galatnya sendiri dicatat ke
     * log galat.
     */
    public const string PESAN_GAGAL = 'Roster belum bisa dicetak karena PDF gagal dibuat. Coba lagi; kalau tetap gagal, hubungi admin.';

    /**
     * Keterangan di bawah pilihan kertas kalau semua kertas tidak muat.
     */
    public const string PESAN_TIDAK_ADA_KERTAS = 'Tidak ada kertas yang muat untuk roster ini. Lihat alasannya di setiap pilihan kertas.';

    private const string DRAF_VERSI = 'draf-versi';

    private const string AJUKAN = 'ajukan';

    private const string PRATINJAU = 'pratinjau';

    private const string CETAK = 'cetak';

    /**
     * @param  (Closure(): ?VersiRoster)|null  $versiHalaman  versi untuk aksi halaman; null untuk aksi baris tabel
     */
    public static function make(?Closure $versiHalaman = null): Action
    {
        $versi = fn (?VersiRoster $record): ?VersiRoster => $versiHalaman === null ? $record : $versiHalaman();
        $keadaan = function (?VersiRoster $dicetak): array {
            if ($dicetak === null || $dicetak->draf()) {
                return [self::DRAF_VERSI, null];
            }

            $dokumen = app(DokumenResmiService::class)->aktifUntuk(JenisDokumenRoster::KUNCI, (int) $dicetak->getKey());

            return match ($dokumen?->status) {
                StatusDokumen::Menunggu => [self::PRATINJAU, $dokumen],
                StatusDokumen::Disetujui => [self::CETAK, $dokumen],
                default => [self::AJUKAN, $dokumen],
            };
        };
        /** @var array<int, IsiCetakRoster|PelanggaranAturanAkademik> $isiPerVersi */
        $isiPerVersi = [];
        $isiCetak = function (VersiRoster $dicetak) use (&$isiPerVersi): IsiCetakRoster|PelanggaranAturanAkademik {
            $kunci = (int) $dicetak->getKey();

            if (! array_key_exists($kunci, $isiPerVersi)) {
                try {
                    $isiPerVersi[$kunci] = app(DokumenRoster::class)->untuk($dicetak);
                } catch (PelanggaranAturanAkademik $exception) {
                    $isiPerVersi[$kunci] = $exception;
                }
            }

            return $isiPerVersi[$kunci];
        };
        /** @var array<int, array<string, string>> $alasanPerVersi */
        $alasanPerVersi = [];
        $adaPilihanKertas = fn (?VersiRoster $dicetak): bool => in_array($keadaan($dicetak)[0], [self::DRAF_VERSI, self::AJUKAN], true);

        return Action::make('cetakPdf')
            ->label(fn (?VersiRoster $record): string => match ($keadaan($versi($record))[0]) {
                self::AJUKAN => 'Ajukan persetujuan',
                self::PRATINJAU => 'Pratinjau',
                default => 'Cetak PDF',
            })
            ->icon(fn (?VersiRoster $record) => $keadaan($versi($record))[0] === self::AJUKAN ? Heroicon::OutlinedPaperAirplane : Heroicon::OutlinedPrinter)
            ->color('gray')
            ->authorize(function (?VersiRoster $record) use ($versi): bool {
                $user = Filament::auth()->user();
                $dicetak = $versi($record);

                return $user instanceof User && $dicetak !== null && $user->can('view', $dicetak);
            })
            ->modalHidden(fn (?VersiRoster $record): bool => ! $adaPilihanKertas($versi($record)))
            ->modalHeading(fn (?VersiRoster $record): string => $keadaan($versi($record))[0] === self::AJUKAN ? 'Ajukan persetujuan roster' : 'Cetak roster')
            ->modalSubmitActionLabel(fn (?VersiRoster $record): string => $keadaan($versi($record))[0] === self::AJUKAN ? 'Ajukan' : 'Unduh PDF')
            ->schema(function (?VersiRoster $record) use ($versi, $isiCetak, $adaPilihanKertas, &$alasanPerVersi): array {
                $dicetak = $versi($record);

                if (! $adaPilihanKertas($dicetak)) {
                    return [];
                }

                $kunci = (int) ($dicetak?->getKey() ?? 0);
                $alasan = $alasanPerVersi[$kunci] ??= self::alasanTidakMuat($dicetak === null ? null : $isiCetak($dicetak));
                $pilihan = [];

                foreach (KertasCetak::cases() as $kertas) {
                    $pilihan[$kertas->value] = $alasan[$kertas->value] ?? $kertas->label();
                }

                $bawaan = array_key_first(array_diff_key($pilihan, $alasan)) ?? KertasCetak::F4Tegak->value;

                return [
                    Select::make('kertas')
                        ->label('Kertas')
                        ->options($pilihan)
                        ->disableOptionWhen(fn (string $value): bool => isset($alasan[$value]))
                        ->default($bawaan)
                        ->helperText(count($alasan) === count($pilihan) ? self::PESAN_TIDAK_ADA_KERTAS : null)
                        ->selectablePlaceholder(false)
                        ->required(),
                ];
            })
            ->action(function (?VersiRoster $record, array $data) use ($versi, $keadaan, $isiCetak): ?StreamedResponse {
                $dicetak = $versi($record);

                if ($dicetak === null) {
                    return null;
                }

                [$mode, $dokumen] = $keadaan($dicetak);

                if ($mode === self::AJUKAN) {
                    self::ajukan($dicetak, $dokumen, (string) ($data['kertas'] ?? ''));

                    return null;
                }

                return match ($mode) {
                    self::PRATINJAU => self::pratinjau($dokumen),
                    self::CETAK => self::cetakFinal($dokumen),
                    default => self::cetakDrafVersi($dicetak, (string) ($data['kertas'] ?? ''), $isiCetak),
                };
            });
    }

    /**
     * Pratinjau DRAF versi roster yang belum terbit, langsung dari
     * DokumenRoster dan PdfRoster (bukan dokumen resmi).
     *
     * @param  Closure(VersiRoster): (IsiCetakRoster|PelanggaranAturanAkademik)  $isiCetak
     */
    private static function cetakDrafVersi(VersiRoster $dicetak, string $kertas, Closure $isiCetak): ?StreamedResponse
    {
        $isi = $isiCetak($dicetak);

        if ($isi instanceof PelanggaranAturanAkademik) {
            Notification::make()->danger()->title($isi->getMessage())->send();

            return null;
        }

        try {
            $hasil = app(PdfRoster::class)->buat($isi, KertasCetak::from($kertas));
        } catch (PelanggaranAturanAkademik $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return null;
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->danger()->title(self::PESAN_GAGAL)->send();

            return null;
        }

        return self::unduh($hasil->isi, app(DokumenRoster::class)->namaFile($dicetak));
    }

    /**
     * Menyusun dokumen (atau memperbarui kertas pada dokumen yang masih
     * Draf) lalu mengajukannya; penolakan aturan menjadi notifikasi.
     */
    private static function ajukan(VersiRoster $dicetak, ?DokumenResmi $dokumen, string $kertas): void
    {
        $pelaku = Filament::auth()->user();

        if (! $pelaku instanceof User) {
            return;
        }

        $service = app(DokumenResmiService::class);

        try {
            $dokumen = $dokumen === null
                ? $service->susun($pelaku, JenisDokumenRoster::KUNCI, (int) $dicetak->getKey(), ['kertas' => $kertas])
                : $service->ubahIsian($pelaku, $dokumen, ['kertas' => $kertas]);
            $service->ajukan($pelaku, $dokumen);
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title(self::pesanPertama($exception))->send();

            return;
        } catch (AuthorizationException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        }

        Notification::make()->success()->title('Roster diajukan ke kepala sekolah untuk disetujui.')->send();
    }

    /**
     * Pratinjau DRAF dokumen yang menunggu persetujuan: isi saat ini dan
     * kepala sekolah yang menjabat, tanpa QR.
     */
    private static function pratinjau(?DokumenResmi $dokumen): ?StreamedResponse
    {
        if ($dokumen === null) {
            return null;
        }

        try {
            $pratinjau = app(DokumenResmiService::class)->pratinjau($dokumen);
            $jenis = app(DaftarJenisDokumen::class)->ambil(JenisDokumenRoster::KUNCI);

            return self::unduh($jenis->pdf($pratinjau->salinan, null, true), $jenis->namaFile($pratinjau->salinan, true));
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title(self::pesanPertama($exception))->send();
        } catch (PelanggaranAturanAkademik $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->danger()->title(self::PESAN_GAGAL)->send();
        }

        return null;
    }

    /**
     * Cetak dokumen yang sudah disetujui, dari salinan beku dengan QR
     * verifikasi.
     */
    private static function cetakFinal(?DokumenResmi $dokumen): ?StreamedResponse
    {
        $service = app(DokumenResmiService::class);
        $persetujuan = $dokumen === null ? null : $service->persetujuanSah($dokumen);

        if ($persetujuan === null) {
            Notification::make()->danger()->title('Persetujuan roster ini tidak ditemukan. Muat ulang halaman.')->send();

            return null;
        }

        try {
            $salinan = $service->salinanTerverifikasi($persetujuan);
            $qr = app(GambarQr::class)->png(app(AlamatVerifikasi::class)->urlUntuk($persetujuan->kode_verifikasi));
            $jenis = app(DaftarJenisDokumen::class)->ambil(JenisDokumenRoster::KUNCI);

            return self::unduh($jenis->pdf($salinan, $qr, false), $jenis->namaFile($salinan, false));
        } catch (PelanggaranAturanAkademik $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->danger()->title(self::PESAN_GAGAL)->send();
        }

        return null;
    }

    private static function pesanPertama(ValidationException $exception): string
    {
        return (string) collect($exception->errors())->flatten()->first();
    }

    private static function unduh(string $isi, string $namaFile): StreamedResponse
    {
        return response()->streamDownload(function () use ($isi): void {
            echo $isi;
        }, $namaFile, ['Content-Type' => 'application/pdf']);
    }

    /**
     * Kertas yang tidak muat untuk isi cetak ini menurut PdfRoster (dihitung
     * dengan metrik, tanpa menggambar). Kalau isi cetaknya belum bisa
     * disusun, tidak ada kertas yang dinonaktifkan; penolakannya muncul
     * saat mengunduh atau mengajukan. Galat lain saat menghitung dicatat ke
     * log galat, dan semua kertas tetap aktif.
     *
     * @return array<string, string> nilai kertas => alasan
     */
    private static function alasanTidakMuat(IsiCetakRoster|PelanggaranAturanAkademik|null $isi): array
    {
        if (! $isi instanceof IsiCetakRoster) {
            return [];
        }

        try {
            return app(PdfRoster::class)->alasanTidakMuat($isi);
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }
    }
}
