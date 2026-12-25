<?php

namespace App\Filament\Pages;

use App\Domains\BukuTamu\Services\BukuTamuService;
use App\Domains\BukuTamu\Services\CetakBukuTamu;
use App\Domains\BukuTamu\Services\PengaturanBukuTamuService;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\AlamatVerifikasi;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Pengaturan Buku Tamu di panel admin (/admin/pengaturan-buku-tamu): buka
 * atau tutup formulir publik dan cetak poster QR. Untuk pemegang
 * Update:PengaturanBukuTamu (operator; super admin lewat Gate::before).
 */
class KelolaBukuTamu extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQrCode;

    protected static string|UnitEnum|null $navigationGroup = 'Buku Tamu';

    protected static ?int $navigationSort = 95;

    protected static ?string $navigationLabel = 'Pengaturan Buku Tamu';

    protected static ?string $title = 'Pengaturan Buku Tamu';

    protected static ?string $slug = 'pengaturan-buku-tamu';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->status_aktif && $user->can('Update:PengaturanBukuTamu');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function getSubheading(): string
    {
        return app(BukuTamuService::class)->formulirDibuka()
            ? 'Formulir tamu DIBUKA.'
            : 'Formulir tamu DITUTUP sementara.';
    }

    public function content(Schema $schema): Schema
    {
        $alamat = app(CetakBukuTamu::class)->alamatFormulir();
        $komponen = [Text::make("Alamat formulir: {$alamat}. Poster QR ditempel di depan sekolah.")];

        if (app(AlamatVerifikasi::class)->masalah() !== null) {
            $komponen[] = Text::make('Peringatan: APP_URL belum berupa alamat https yang bisa dibuka dari HP tamu, jadi QR di poster belum bisa dipakai.')->color('danger');
        }

        return $schema->components($komponen);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('cetakPoster')
                ->label('Poster QR (PDF)')
                ->icon(Heroicon::OutlinedPrinter)
                ->url(fn (): string => route('buku-tamu.poster'), shouldOpenInNewTab: true),
            Action::make('tutupFormulir')
                ->label('Tutup formulir')
                ->color('danger')
                ->visible(fn (): bool => app(BukuTamuService::class)->formulirDibuka())
                ->requiresConfirmation()
                ->modalDescription('Tamu yang memindai QR akan melihat pesan bahwa buku tamu sedang ditutup.')
                ->action(fn () => $this->atur(false)),
            Action::make('bukaFormulir')
                ->label('Buka formulir')
                ->visible(fn (): bool => ! app(BukuTamuService::class)->formulirDibuka())
                ->action(fn () => $this->atur(true)),
        ];
    }

    private function atur(bool $dibuka): void
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        app(PengaturanBukuTamuService::class)->aturFormulir($pelaku, $dibuka);
        Notification::make()->success()->title($dibuka ? 'Formulir dibuka' : 'Formulir ditutup')->send();
    }
}
