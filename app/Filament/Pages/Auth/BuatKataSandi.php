<?php

namespace App\Filament\Pages\Auth;

use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\PelanggaranAturanPengguna;
use App\Domains\Foundation\Services\UserService;
use App\Filament\Support\GalatValidasi;
use App\Filament\Support\TerbukaBagiPetugasPerpustakaan;
use App\Filament\Support\TerbukaBagiPetugasPersuratan;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Halaman wajib sesudah masuk dengan kata sandi sementara dari kartu akun,
 * di panel admin dan panel guru: pemilik akun membuat kata sandinya
 * sendiri (UserService::gantiKataSandiSendiri). Selama itu semua halaman
 * lain dialihkan ke sini oleh WajibGantiKataSandi. Akun yang tidak wajib
 * ganti dibawa ke halaman awal panelnya. Sesudah disimpan, sesi ini tetap
 * masuk (hash kata sandi di sesi diperbarui), sedangkan sesi di perangkat
 * lain keluar. Hanya akun yang boleh membuka panel yang bisa membuka
 * halaman ini; akun perangkat presensi tetap hanya membuka kios.
 *
 * @property-read Schema $form
 */
class BuatKataSandi extends Page implements TerbukaBagiPetugasPerpustakaan, TerbukaBagiPetugasPersuratan
{
    protected static ?string $slug = 'buat-kata-sandi';

    protected static bool $shouldRegisterNavigation = false;

    protected static string $layout = 'filament-panels::components.layout.simple';

    protected string $view = 'filament-panels::pages.simple';

    protected static ?string $title = 'Buat kata sandi';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        $pengguna = Filament::auth()->user();

        return $pengguna instanceof User && $pengguna->bisaMembukaPanel();
    }

    public function mount(): void
    {
        if (! $this->pengguna()->harus_ganti_kata_sandi) {
            $this->redirect(Filament::getUrl());

            return;
        }

        $this->form->fill();
    }

    public function getSubheading(): string
    {
        return 'Kata sandi dari kartu akun hanya untuk masuk pertama. Buat kata sandi Anda sendiri untuk melanjutkan.';
    }

    public function getMaxContentWidth(): Width
    {
        return Width::Large;
    }

    public function hasLogo(): bool
    {
        return true;
    }

    public function hasTopbar(): bool
    {
        return false;
    }

    /**
     * @return array<string, mixed>
     */
    protected function getLayoutData(): array
    {
        return [
            'hasTopbar' => false,
            'maxContentWidth' => $this->getMaxContentWidth(),
            'maxWidth' => $this->getMaxContentWidth(),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('password')
                    ->label('Kata sandi baru')
                    ->password()
                    ->revealable()
                    ->required()
                    ->autocomplete('new-password')
                    ->helperText('Minimal 8 karakter. Mudah diingat, sulit ditebak, misalnya dua kata dan angka: melati-pagi-27.'),
                TextInput::make('password_confirmation')
                    ->label('Ulangi kata sandi baru')
                    ->password()
                    ->revealable()
                    ->required()
                    ->autocomplete('new-password'),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('form')
                    ->livewireSubmitHandler('simpan')
                    ->footer([
                        Actions::make([
                            Action::make('simpan')->label('Simpan kata sandi')->submit('simpan'),
                        ])->fullWidth(),
                    ]),
                Text::make('Lupa atau tidak bisa membuat kata sandi? Minta operator sekolah membuat kartu akun baru.'),
            ]);
    }

    public function simpan(): void
    {
        $pengguna = $this->pengguna();

        try {
            app(UserService::class)->gantiKataSandiSendiri($pengguna, $this->form->getState());
        } catch (ValidationException $exception) {
            throw GalatValidasi::prefix($exception, 'data');
        } catch (PelanggaranAturanPengguna $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        }

        $this->perbaruiHashSesi($pengguna);

        Notification::make()->success()->title('Kata sandi tersimpan')->send();
        $this->redirect(Filament::getUrl());
    }

    /**
     * Sesi ini tetap masuk sesudah kata sandi berganti: hash kata sandi yang
     * diperiksa AuthenticateSession diperbarui dengan format yang sama
     * (hashPasswordForCookie), sedangkan sesi di perangkat lain keluar.
     */
    private function perbaruiHashSesi(User $pengguna): void
    {
        $penjaga = Auth::guard(Filament::getAuthGuard());
        $hash = (string) $pengguna->fresh()?->getAuthPassword();

        session()->put('password_hash_'.Filament::getAuthGuard(), $penjaga instanceof SessionGuard ? $penjaga->hashPasswordForCookie($hash) : $hash);
    }

    private function pengguna(): User
    {
        $pengguna = Filament::auth()->user();
        abort_unless($pengguna instanceof User, 403);

        return $pengguna;
    }
}
