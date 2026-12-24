<?php

namespace App\Filament\Guru\Pages\Perpustakaan;

use App\Domains\Foundation\Models\User;
use App\Domains\Perpustakaan\Enums\TujuanKunjungan;
use App\Domains\Perpustakaan\Models\Kunjungan as KunjunganModel;
use App\Domains\Perpustakaan\Services\HasilKunjungan;
use App\Domains\Perpustakaan\Services\KunjunganService;
use App\Domains\Perpustakaan\Services\PetugasPerpustakaan;
use App\Filament\Support\TerbukaBagiPetugasPerpustakaan;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Kunjungan di panel guru (/guru/kunjungan), dibuka Petugas Perpustakaan
 * (PetugasPerpustakaan::akunAdalahPetugas; bukan izin Shield) dan bertanda
 * TerbukaBagiPetugasPerpustakaan karena menjaga aksesnya sendiri.
 *
 * Alur di meja petugas: pilih tujuan (tetap terpilih sampai diganti), lalu
 * tempel kartu; kolom kartu dikosongkan dan difokuskan kembali sesudah tiap
 * tap (peristiwa fokus-kartu). Tanpa kartu, petugas mencari nama atau NIS.
 * Hasil tampil besar: nama dan pesan, termasuk "Sudah tercatat pukul HH.MM"
 * untuk tap ulang dalam 30 menit dan pesan penolakan sederhana untuk kartu
 * yang tidak dikenal atau pemegang yang tidak aktif. Semua aturan ada di
 * KunjunganService; layar ini hanya memanggilnya.
 *
 * Tabel Kunjungan hari ini SELALU dirender (halaman ber-HasTable harus
 * merender EmbeddedTable agar dialog aksi Batalkan terpasang).
 */
class Kunjungan extends Page implements HasTable, TerbukaBagiPetugasPerpustakaan
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?int $navigationSort = 91;

    protected static ?string $navigationLabel = 'Kunjungan';

    protected static ?string $title = 'Kunjungan';

    protected static ?string $slug = 'kunjungan';

    public string $tujuan = 'membaca_buku';

    public string $cari = '';

    /**
     * Hasil tap terakhir: status (dicatat, sudah, atau tolak), nama,
     * keterangan, dan pesan.
     *
     * @var array{kunjungan_id?: int, status: string, nama: string, keterangan: string, pesan: string}|null
     */
    public ?array $hasil = null;

    public static function canAccess(): bool
    {
        $pengguna = self::pengguna();

        return $pengguna !== null && app(PetugasPerpustakaan::class)->akunAdalahPetugas($pengguna);
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            View::make('filament.guru.pages.perpustakaan.kunjungan-panel')
                ->viewData(fn (): array => [
                    'pilihanTujuan' => TujuanKunjungan::pilihan(),
                    'tujuan' => $this->tujuan,
                    'hasil' => $this->hasil,
                    'cari' => $this->cari,
                    'hasilCari' => $this->hasilCari(),
                ]),
            EmbeddedTable::make(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => app(KunjunganService::class)->queryHariIni(self::pelaku()))
            ->heading('Kunjungan hari ini')
            ->columns([
                TextColumn::make('waktu')->label('Pukul')->dateTime('H.i'),
                TextColumn::make('nama')
                    ->label('Nama')
                    ->state(fn (KunjunganModel $record): string => $this->namaKunjungan($record))
                    ->wrap(),
                TextColumn::make('keterangan')
                    ->label('Keterangan')
                    ->state(fn (KunjunganModel $record): string => $record->rombel !== null ? 'Siswa '.$record->rombel->nama : 'Guru/staf'),
                TextColumn::make('tujuan')
                    ->label('Tujuan')
                    ->state(fn (KunjunganModel $record): string => $record->tujuan->label()),
            ])
            ->recordActions([
                Action::make('batal')
                    ->label('Batalkan')
                    ->icon(Heroicon::OutlinedXMark)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(fn (KunjunganModel $record): string => 'Batalkan kunjungan '.$this->namaKunjungan($record).'?')
                    ->modalDescription(fn (KunjunganModel $record): string => 'Kunjungan pukul '.$record->waktu->format('H.i T').'. Catatan tidak dihapus; hanya ditandai batal dan tidak dihitung di rekap.')
                    ->action(fn (KunjunganModel $record) => $this->batal($record)),
            ])
            ->paginated([25, 50, 100])
            ->emptyStateHeading('Belum ada kunjungan hari ini');
    }

    /**
     * Mencatat dari kolom kartu (dikirim Enter oleh pembaca kartu). Tujuan
     * ikut dikirim bersama kode, sehingga kartu yang ditempel tepat sesudah
     * memilih tujuan memakai tujuan yang baru dipilih.
     */
    public function catat(string $kode, string $tujuan): void
    {
        $dibaca = trim($kode);

        if ($dibaca === '') {
            $this->dispatch('fokus-kartu');

            return;
        }

        $tujuanSah = TujuanKunjungan::tryFrom($tujuan);

        if ($tujuanSah === null) {
            $this->tolakTujuan();

            return;
        }

        $this->tujuan = $tujuanSah->value;

        $this->jalankan(fn (): HasilKunjungan => app(KunjunganService::class)->catatDariKartu(self::pelaku(), $dibaca, $tujuanSah));
    }

    /**
     * Mencatat dari nama yang dipilih di hasil pencarian, dengan tujuan yang
     * dikirim layar atau, bila tidak dikirim, tujuan yang sedang terpilih.
     * Tujuan kosong atau tidak dikenal ditolak dan pencarian dibiarkan.
     */
    public function pilihNama(string $kunci, ?string $tujuan = null): void
    {
        $tujuanSah = TujuanKunjungan::tryFrom($tujuan ?? $this->tujuan);

        if ($tujuanSah === null) {
            $this->tolakTujuan();

            return;
        }

        $this->tujuan = $tujuanSah->value;
        $this->cari = '';

        $this->jalankan(fn (): HasilKunjungan => app(KunjunganService::class)->catatDariPilihan(self::pelaku(), $kunci, $tujuanSah));
    }

    /**
     * Tujuan yang datang dari browser tidak dikenal: tidak ada yang dicatat
     * dan tujuan yang tersimpan di layar dikembalikan ke yang sah.
     */
    private function tolakTujuan(): void
    {
        if (TujuanKunjungan::tryFrom($this->tujuan) === null) {
            $this->tujuan = TujuanKunjungan::bawaan()->value;
        }

        $this->hasil = [
            'status' => 'tolak',
            'nama' => '',
            'keterangan' => '',
            'pesan' => 'Tujuan kunjungan tidak dikenal. Pilih salah satu tujuan.',
        ];

        $this->dispatch('fokus-kartu');
    }

    private function batal(KunjunganModel $kunjungan): void
    {
        try {
            app(KunjunganService::class)->batal(self::pelaku(), $kunjungan);
        } catch (AuthorizationException $exception) {
            Notification::make()->danger()->title($exception->getMessage())->send();

            return;
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title((string) collect($exception->errors())->flatten()->first())->send();

            return;
        }

        if (($this->hasil['kunjungan_id'] ?? null) === $kunjungan->getKey()) {
            $this->hasil = null;
        }

        Notification::make()->success()->title('Kunjungan dibatalkan')->send();
    }

    private function namaKunjungan(KunjunganModel $kunjungan): string
    {
        return $kunjungan->siswa !== null ? $kunjungan->siswa->user->name : (string) $kunjungan->ptk?->nama_lengkap;
    }

    /**
     * @param  callable(): HasilKunjungan  $catat
     */
    private function jalankan(callable $catat): void
    {
        try {
            $hasil = $catat();

            $this->hasil = [
                'kunjungan_id' => $hasil->kunjungan->getKey(),
                'status' => $hasil->dicatat ? 'dicatat' : 'sudah',
                'nama' => $hasil->nama,
                'keterangan' => $hasil->keterangan,
                'pesan' => $hasil->dicatat ? "Tercatat pukul {$hasil->pukul}" : $hasil->pesan,
            ];
        } catch (AuthorizationException $exception) {
            $this->hasil = ['status' => 'tolak', 'nama' => '', 'keterangan' => '', 'pesan' => $exception->getMessage()];
        } catch (ValidationException $exception) {
            $this->hasil = ['status' => 'tolak', 'nama' => '', 'keterangan' => '', 'pesan' => (string) collect($exception->errors())->flatten()->first()];
        }

        $this->resetTable();
        $this->dispatch('fokus-kartu');
    }

    /**
     * @return array<string, string>
     */
    private function hasilCari(): array
    {
        if (mb_strlen(trim($this->cari)) < 2) {
            return [];
        }

        try {
            return app(KunjunganService::class)->cariPengunjung(self::pelaku(), $this->cari);
        } catch (AuthorizationException) {
            return [];
        }
    }

    private static function pengguna(): ?User
    {
        $pengguna = Filament::auth()->user();

        return $pengguna instanceof User ? $pengguna : null;
    }

    private static function pelaku(): User
    {
        /** @var User $pelaku */
        $pelaku = Filament::auth()->user();

        return $pelaku;
    }
}
