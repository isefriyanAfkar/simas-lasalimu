<?php

namespace App\Providers;

use App\Domains\Academic\Services\HariLiburPelajaran;
use App\Domains\Academic\Services\JenisDokumenRoster;
use App\Domains\Attendance\Events\KehadiranKelasBerubah;
use App\Domains\Attendance\Events\PresensiDihapus;
use App\Domains\Attendance\Events\PresensiTercatat;
use App\Domains\Attendance\Listeners\BetulkanKehadiranSesudahIzin;
use App\Domains\Attendance\Policies\RekapPresensiKelasPolicy;
use App\Domains\Attendance\Services\HariLiburUntukPelajaran;
use App\Domains\Attendance\Services\KecocokanHariPelajaranGerbang;
use App\Domains\Attendance\Services\PelepasanKartuPresensi;
use App\Domains\Attendance\Services\PengenalPeminjamDariKartu;
use App\Domains\Attendance\Services\PoinOtomatisAktif;
use App\Domains\Attendance\Services\SkorsingPresensi;
use App\Domains\BukuTamu\Models\Tamu;
use App\Domains\BukuTamu\Policies\TamuPolicy;
use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Policies\ActivityPolicy;
use App\Domains\Foundation\Policies\DokumenResmiPolicy;
use App\Domains\Foundation\Services\AksesPanelGuru;
use App\Domains\Foundation\Services\AksesPanelGuruGabungan;
use App\Domains\Foundation\Services\CalonKepalaSekolah;
use App\Domains\Foundation\Services\CalonPembinaKesiswaan;
use App\Domains\Foundation\Services\CalonPetugasPersuratan;
use App\Domains\Foundation\Services\DaftarJenisDokumen;
use App\Domains\Foundation\Services\KecocokanHariSekolah;
use App\Domains\Foundation\Services\KesehatanServer;
use App\Domains\Foundation\Services\PembatasPercobaanMasuk;
use App\Domains\Foundation\Services\PengaturanSekolahService;
use App\Domains\Foundation\Services\UserService;
use App\Domains\Kesiswaan\Events\SkorsingBerubah;
use App\Domains\Kesiswaan\Listeners\HitungUlangPoinOtomatis;
use App\Domains\Kesiswaan\Services\JenisDokumenSuratTindakLanjut;
use App\Domains\Kesiswaan\Services\PoinOtomatisAktifDariPoin;
use App\Domains\Kesiswaan\Services\SkorsingPresensiDariKesiswaan;
use App\Domains\People\Services\KepalaSekolahDariPtk;
use App\Domains\People\Services\PelepasanKartu;
use App\Domains\People\Services\PembinaKesiswaanDariPtk;
use App\Domains\People\Services\PetugasPersuratanDariPtk;
use App\Domains\People\Services\TanggunganSebelumKeluar;
use App\Domains\Perpustakaan\Services\AksesPanelGuruPetugasPerpustakaan;
use App\Domains\Perpustakaan\Services\PengenalPeminjam;
use App\Domains\Perpustakaan\Services\TanggunganPerpustakaan;
use App\Domains\Persuratan\Services\AksesPanelGuruPetugasPersuratan;
use App\Domains\Persuratan\Services\JenisDokumenSuratKeluar;
use App\Filament\Support\GalatKonkurensi;
use App\Filament\Support\GalatTanpaField;
use App\Filament\Support\PesanPilihan;
use App\Filament\Support\ResponsLogin;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\ParallelTesting;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Spatie\Activitylog\Models\Activity;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(LoginResponse::class, ResponsLogin::class);
        $this->app->bind(HariLiburPelajaran::class, HariLiburUntukPelajaran::class);
        $this->app->bind(CalonKepalaSekolah::class, KepalaSekolahDariPtk::class);
        $this->app->singleton(DaftarJenisDokumen::class, function (): DaftarJenisDokumen {
            $daftar = new DaftarJenisDokumen;
            $daftar->daftarkan(new JenisDokumenRoster);
            $daftar->daftarkan(new JenisDokumenSuratTindakLanjut);
            $daftar->daftarkan(new JenisDokumenSuratKeluar);

            return $daftar;
        });
        $this->app->bind(CalonPembinaKesiswaan::class, PembinaKesiswaanDariPtk::class);
        $this->app->bind(CalonPetugasPersuratan::class, PetugasPersuratanDariPtk::class);
        $this->app->tag([AksesPanelGuruPetugasPersuratan::class, AksesPanelGuruPetugasPerpustakaan::class], 'akses-panel-guru');
        $this->app->bind(AksesPanelGuru::class, fn (Application $app): AksesPanelGuruGabungan => new AksesPanelGuruGabungan($app->tagged('akses-panel-guru')));
        $this->app->bind(KecocokanHariSekolah::class, KecocokanHariPelajaranGerbang::class);
        $this->app->bind(PelepasanKartu::class, PelepasanKartuPresensi::class);
        $this->app->bind(PengenalPeminjam::class, PengenalPeminjamDariKartu::class);
        $this->app->bind(PoinOtomatisAktif::class, PoinOtomatisAktifDariPoin::class);
        $this->app->bind(SkorsingPresensi::class, SkorsingPresensiDariKesiswaan::class);
        $this->app->bind(TanggunganSebelumKeluar::class, TanggunganPerpustakaan::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(Activity::class, ActivityPolicy::class);
        Gate::policy(DokumenResmi::class, DokumenResmiPolicy::class);
        Gate::policy(Tamu::class, TamuPolicy::class);
        $this->daftarkanGateRekapPresensiKelas();
        GalatKonkurensi::daftarkan();
        GalatTanpaField::daftarkan();
        PesanPilihan::daftarkan();
        $this->folderSementaraPerProsesTest();
        $this->app->booted(fn () => app(PengaturanSekolahService::class)->terapkanZonaWaktu());
        $this->catatPenjadwalBerjalan();
        $this->catatSaatMasuk();
        $this->daftarkanPoinOtomatis();
        $this->daftarkanPembetulanKehadiranIzin();
        $this->daftarkanPembatasVerifikasi();
    }

    /**
     * Kehadiran kelas yang menunggu sesudah izin dibatalkan dibetulkan saat
     * presensi gerbang siswanya tercatat. Didaftarkan eksplisit karena
     * penemuan event hanya memindai app/Listeners, bukan folder domain.
     */
    private function daftarkanPembetulanKehadiranIzin(): void
    {
        Event::listen(PresensiTercatat::class, [BetulkanKehadiranSesudahIzin::class, 'saatPresensiTercatat']);
    }

    /**
     * Pembatas halaman verifikasi publik dokumen resmi (throttle:verifikasi):
     * 30 permintaan per menit per IP, IP dinormalisasi seperti pembatas
     * percobaan masuk (IPv6 per blok /64, IPv4-mapped sama dengan IPv4).
     */
    private function daftarkanPembatasVerifikasi(): void
    {
        RateLimiter::for('verifikasi', fn (Request $request): Limit => Limit::perMinute(30)
            ->by('verifikasi:'.app(PembatasPercobaanMasuk::class)->normalisasiIp((string) $request->ip())));
    }

    /**
     * Pendengar sinkron poin otomatis (Kesiswaan) untuk event presensi di
     * Attendance. Didaftarkan eksplisit karena penemuan event hanya
     * memindai app/Listeners, bukan folder domain.
     */
    private function daftarkanPoinOtomatis(): void
    {
        Event::listen(PresensiTercatat::class, [HitungUlangPoinOtomatis::class, 'saatPresensiTercatat']);
        Event::listen(KehadiranKelasBerubah::class, [HitungUlangPoinOtomatis::class, 'saatKehadiranKelasBerubah']);
        Event::listen(PresensiDihapus::class, [HitungUlangPoinOtomatis::class, 'saatPresensiDihapus']);
        Event::listen(SkorsingBerubah::class, [HitungUlangPoinOtomatis::class, 'saatSkorsingBerubah']);
    }

    /**
     * Setiap kali akun berhasil masuk (form masuk atau "ingat saya"), waktunya
     * dicatat di terakhir_masuk_pada lewat UserService::catatMasuk, kecuali
     * masuk dengan kata sandi sementara dari kartu akun: itu baru dihitung
     * masuk saat pemiliknya membuat kata sandi sendiri
     * (UserService::gantiKataSandiSendiri).
     */
    private function catatSaatMasuk(): void
    {
        Event::listen(Login::class, function (Login $event): void {
            if ($event->user instanceof User && ! $event->user->harus_ganti_kata_sandi) {
                app(UserService::class)->catatMasuk($event->user);
            }
        });
    }

    /**
     * Hak lihat rekap presensi kelas tidak terikat satu model, jadi
     * didaftarkan sebagai gate yang memanggil RekapPresensiKelasPolicy.
     */
    private function daftarkanGateRekapPresensiKelas(): void
    {
        foreach ([
            'lihatRekapPresensiKelas' => 'lihat',
            'lihatRekapRombel' => 'lihatRombel',
            'lihatRekapLengkap' => 'lihatLengkap',
            'lihatRekapSemuaRombel' => 'lihatSemuaRombel',
            'lihatJamTidakTerisiPerGuru' => 'lihatJamTidakTerisi',
            'lihatGerbangSemester' => 'lihatGerbangSemester',
        ] as $gate => $metode) {
            Gate::define($gate, [RekapPresensiKelasPolicy::class, $metode]);
        }
    }

    /**
     * Setiap kali schedule:run dimulai (cron setiap menit), waktunya dicatat
     * untuk halaman Kesehatan Server (KesehatanServer::catatJadwalBerjalan).
     */
    private function catatPenjadwalBerjalan(): void
    {
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if ($event->command === 'schedule:run') {
                app(KesehatanServer::class)->catatJadwalBerjalan();
            }
        });
    }

    /**
     * php artisan test --parallel: every process gets its own temporary
     * folder (simas.folder_sementara with _test_<token>), so a test that
     * looks at the files in it never sees those of another process. Set for
     * every test, because every test boots a fresh application; the folder
     * is made by ImportSiswaService::fileSementaraBaru() when first needed
     * and stays after the run (storage/app/private is not in git).
     *
     * Only setUpTestCase, which runs inside the test process: setUpProcess
     * and tearDownProcess run in the parent process, and not at all when
     * laravel/pao replaces Laravel's parallel runner (in an agent session).
     */
    private function folderSementaraPerProsesTest(): void
    {
        ParallelTesting::setUpTestCase(function (int $token): void {
            config(['simas.folder_sementara' => rtrim((string) config('simas.folder_sementara'), '\\/').'_test_'.$token]);
        });
    }
}
