<?php

namespace App\Filament\Support;

use App\Domains\Foundation\Enums\StatusDokumen;
use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\AlamatVerifikasi;
use App\Domains\Foundation\Services\DaftarJenisDokumen;
use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Services\GambarQr;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\Kesiswaan\Services\JenisDokumenSuratTindakLanjut;
use App\Domains\Kesiswaan\Services\SuratTindakLanjut;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Aksi surat tindak lanjut pada baris halaman Tindak Lanjut (/guru), untuk
 * BK. Surat adalah dokumen resmi (jenis 'surat-tindak-lanjut'); aksi dan
 * kolom statusnya mengikuti dokumen terbaru baris itu (DokumenResmiService):
 * - Belum ada dokumen aktif, atau masih Draf (juga sesudah Ditolak atau
 *   Dicabut): "Susun surat", formulir isian dengan nomor surat terisi dari
 *   kolom nomor_surat baris bila sudah ada; memanggil susun (atau ubahIsian
 *   untuk Draf) lalu ajukan. Baris gugur tidak bisa disusun.
 * - Menunggu persetujuan: "Pratinjau" (PDF DRAF dengan kepala sekolah yang
 *   menjabat, tanpa QR) dan "Ubah isian".
 * - Disetujui: "Cetak surat" dari salinan beku dengan QR verifikasi, dan
 *   "Ubah isian", yang menggugurkan persetujuan sehingga surat harus
 *   disetujui ulang; dialognya menjelaskan hal itu.
 * Surat final tidak pernah dibuat tanpa persetujuan. Penolakan isian oleh
 * Service tampil di field form, penolakan lain (hak, kepala sekolah belum
 * diatur) sebagai notifikasi, dan galat saat membuat PDF dicatat ke log
 * galat dan menjadi notifikasi PESAN_GAGAL. Aksi hanya memanggil Service;
 * hak menyusun dijaga JenisDokumenSuratTindakLanjut di Service.
 */
final class AksiSuratTindakLanjut
{
    /**
     * Pesan untuk galat lain saat membuat PDF; galatnya sendiri dicatat ke
     * log galat.
     */
    public const string PESAN_GAGAL = 'Surat belum bisa dicetak karena PDF gagal dibuat. Coba lagi; kalau tetap gagal, hubungi admin.';

    /**
     * Kolom isian formulir; galat Service pada kolom ini tampil di field.
     *
     * @var list<string>
     */
    private const array FIELD_ISIAN = ['nomor_surat', 'tanggal', 'pukul', 'tempat'];

    /**
     * @return list<Action>
     */
    public static function aksi(): array
    {
        return [self::susun(), self::pratinjau(), self::ubahIsian(), self::cetak()];
    }

    /**
     * Status dokumen surat untuk kolom tabel.
     */
    public static function statusSurat(TindakLanjutPoin $record): string
    {
        return match (self::terakhir($record)?->status) {
            null => 'Belum disusun',
            StatusDokumen::Draf => 'Draf',
            StatusDokumen::Menunggu => 'Menunggu persetujuan',
            StatusDokumen::Disetujui => 'Disetujui',
            StatusDokumen::Ditolak => 'Ditolak kepala sekolah',
            StatusDokumen::Dicabut => 'Dicabut kepala sekolah',
        };
    }

    /**
     * Catatan kepala sekolah bila dokumen terbaru ditolak.
     */
    public static function keteranganStatus(TindakLanjutPoin $record): ?string
    {
        $dokumen = self::terakhir($record);

        return $dokumen?->status === StatusDokumen::Ditolak && $dokumen->catatan_tolak !== null ? "Catatan: {$dokumen->catatan_tolak}" : null;
    }

    private static function susun(): Action
    {
        return Action::make('susunSurat')
            ->label('Susun surat')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->color('gray')
            ->visible(function (TindakLanjutPoin $record): bool {
                $aktif = self::aktif($record);

                return $record->status !== StatusTindakLanjut::Gugur && ($aktif === null || $aktif->status === StatusDokumen::Draf);
            })
            ->modalHeading(fn (TindakLanjutPoin $record): string => "Susun surat {$record->tahap->label()}")
            ->modalDescription('Surat diajukan ke kepala sekolah dan baru bisa dicetak setelah disetujui. Nomor surat dan isian pertemuan ikut tersimpan di surat ini.')
            ->modalSubmitActionLabel('Ajukan')
            ->fillForm(function (TindakLanjutPoin $record): array {
                $draf = self::aktif($record);

                return $draf !== null ? self::isianFormulir($draf) : app(SuratTindakLanjut::class)->isianAwal(self::pelaku(), (int) $record->getKey());
            })
            ->schema(self::schema())
            ->action(function (TindakLanjutPoin $record, array $data, Action $action): void {
                self::tulis($record, $data, $action, 'Surat diajukan ke kepala sekolah untuk disetujui.');
            });
    }

    private static function ubahIsian(): Action
    {
        return Action::make('ubahIsianSurat')
            ->label('Ubah isian')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->visible(fn (TindakLanjutPoin $record): bool => in_array(self::aktif($record)?->status, [StatusDokumen::Menunggu, StatusDokumen::Disetujui], true))
            ->modalHeading(fn (TindakLanjutPoin $record): string => "Ubah isian surat {$record->tahap->label()}")
            ->modalDescription(fn (TindakLanjutPoin $record): string => self::aktif($record)?->status === StatusDokumen::Disetujui
                ? 'Surat ini sudah disetujui. Persetujuan kepala sekolah akan gugur bila isiannya diubah, dan surat harus disetujui ulang sebelum bisa dicetak.'
                : 'Surat tetap menunggu persetujuan kepala sekolah.')
            ->modalSubmitActionLabel(fn (TindakLanjutPoin $record): string => self::aktif($record)?->status === StatusDokumen::Disetujui ? 'Ubah dan gugurkan persetujuan' : 'Simpan')
            ->fillForm(fn (TindakLanjutPoin $record): array => self::isianFormulir(self::aktif($record)))
            ->schema(self::schema())
            ->action(function (TindakLanjutPoin $record, array $data, Action $action): void {
                self::tulis($record, $data, $action, 'Isian surat diubah.');
            });
    }

    private static function pratinjau(): Action
    {
        return Action::make('pratinjauSurat')
            ->label('Pratinjau')
            ->icon(Heroicon::OutlinedEye)
            ->color('gray')
            ->visible(fn (TindakLanjutPoin $record): bool => self::aktif($record)?->status === StatusDokumen::Menunggu)
            ->action(function (TindakLanjutPoin $record): ?StreamedResponse {
                $dokumen = self::aktif($record);

                if ($dokumen === null) {
                    return null;
                }

                try {
                    $pratinjau = app(DokumenResmiService::class)->pratinjau($dokumen);
                    $jenis = app(DaftarJenisDokumen::class)->ambil(JenisDokumenSuratTindakLanjut::KUNCI);

                    return self::unduh($jenis->pdf($pratinjau->salinan, null, true), $jenis->namaFile($pratinjau->salinan, true));
                } catch (ValidationException $exception) {
                    Notification::make()->danger()->title(self::pesanPertama($exception))->send();
                } catch (Throwable $exception) {
                    report($exception);
                    Notification::make()->danger()->title(self::PESAN_GAGAL)->send();
                }

                return null;
            });
    }

    private static function cetak(): Action
    {
        return Action::make('cetakSurat')
            ->label('Cetak surat')
            ->icon(Heroicon::OutlinedPrinter)
            ->color('gray')
            ->visible(fn (TindakLanjutPoin $record): bool => self::aktif($record)?->status === StatusDokumen::Disetujui)
            ->action(function (TindakLanjutPoin $record): ?StreamedResponse {
                $service = app(DokumenResmiService::class);
                $dokumen = self::aktif($record);
                $persetujuan = $dokumen === null ? null : $service->persetujuanSah($dokumen);

                if ($persetujuan === null) {
                    Notification::make()->danger()->title('Persetujuan surat ini tidak ditemukan. Muat ulang halaman.')->send();

                    return null;
                }

                try {
                    $salinan = $service->salinanTerverifikasi($persetujuan);
                    $qr = app(GambarQr::class)->png(app(AlamatVerifikasi::class)->urlUntuk($persetujuan->kode_verifikasi));
                    $jenis = app(DaftarJenisDokumen::class)->ambil(JenisDokumenSuratTindakLanjut::KUNCI);

                    return self::unduh($jenis->pdf($salinan, $qr, false), $jenis->namaFile($salinan, false));
                } catch (Throwable $exception) {
                    report($exception);
                    Notification::make()->danger()->title(self::PESAN_GAGAL)->send();
                }

                return null;
            });
    }

    /**
     * Formulir isian; kolom pertemuan hanya untuk tahap panggilan.
     *
     * @return list<TextInput|DatePicker>
     */
    private static function schema(): array
    {
        $panggilan = fn (TindakLanjutPoin $record): bool => in_array($record->tahap->value, SuratTindakLanjut::TAHAP_PANGGILAN, true);

        return [
            TextInput::make('nomor_surat')
                ->label('Nomor surat')
                ->required()
                ->maxLength(SuratTindakLanjut::BATAS_NOMOR_SURAT),
            DatePicker::make('tanggal')
                ->label('Tanggal pertemuan')
                ->helperText('Hari dihitung otomatis dari tanggal.')
                ->visible($panggilan)
                ->required(),
            TextInput::make('pukul')
                ->label('Pukul')
                ->placeholder('08.00 WITA')
                ->visible($panggilan)
                ->required()
                ->maxLength(SuratTindakLanjut::BATAS_PUKUL),
            TextInput::make('tempat')
                ->label('Tempat')
                ->visible($panggilan)
                ->required()
                ->maxLength(SuratTindakLanjut::BATAS_TEMPAT),
        ];
    }

    /**
     * Menyusun dokumen (atau memperbarui isian dokumen yang sudah ada),
     * lalu mengajukannya bila masih Draf; penolakan isian menjadi galat
     * field, penolakan lain notifikasi.
     *
     * @param  array<string, mixed>  $data
     */
    private static function tulis(TindakLanjutPoin $record, array $data, Action $action, string $pesanBerhasil): void
    {
        $pelaku = self::pelaku();
        $service = app(DokumenResmiService::class);
        $isian = app(SuratTindakLanjut::class)->isianDari($pelaku, $data);

        try {
            $dokumen = self::aktif($record);

            if ($dokumen === null) {
                $dokumen = $service->susun($pelaku, JenisDokumenSuratTindakLanjut::KUNCI, (int) $record->getKey(), $isian);
            } else {
                $dokumen = $service->ubahIsian($pelaku, $dokumen, $isian);
            }

            if ($dokumen->status === StatusDokumen::Draf) {
                $service->ajukan($pelaku, $dokumen);
            }
        } catch (AuthorizationException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        } catch (ValidationException $exception) {
            $galatIsian = array_intersect_key($exception->errors(), array_flip(self::FIELD_ISIAN));

            if ($galatIsian !== []) {
                throw GalatValidasi::prefix(ValidationException::withMessages($galatIsian), 'mountedActions.'.($action->getNestingIndex() ?? 0).'.data');
            }

            Notification::make()->danger()->title(self::pesanPertama($exception))->send();

            return;
        }

        Notification::make()->success()->title($pesanBerhasil)->send();
    }

    /**
     * Isian dokumen untuk mengisi formulir (tanpa PTK penyusun).
     *
     * @return array<string, mixed>
     */
    private static function isianFormulir(?DokumenResmi $dokumen): array
    {
        return $dokumen === null ? [] : array_intersect_key($dokumen->isian ?? [], array_flip(self::FIELD_ISIAN));
    }

    private static function terakhir(TindakLanjutPoin $record): ?DokumenResmi
    {
        return app(DokumenResmiService::class)->terakhirUntuk(JenisDokumenSuratTindakLanjut::KUNCI, (int) $record->getKey());
    }

    /**
     * Dokumen yang masih berjalan (draf, menunggu, atau disetujui), atau
     * null bila yang terakhir sudah ditolak atau dicabut.
     */
    private static function aktif(TindakLanjutPoin $record): ?DokumenResmi
    {
        return app(DokumenResmiService::class)->aktifUntuk(JenisDokumenSuratTindakLanjut::KUNCI, (int) $record->getKey());
    }

    private static function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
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
}
