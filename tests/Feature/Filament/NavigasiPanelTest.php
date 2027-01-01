<?php

namespace Tests\Feature\Filament;

use Filament\Facades\Filament;
use Filament\Pages\Dashboard;
use Filament\Pages\Page;
use Filament\Resources\Resource;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * Menu panel admin dikelompokkan menurut urutan kerja. Dasbor paling atas
 * tanpa grup; setiap layar lain yang tampil di menu masuk salah satu grup,
 * dengan urutan grup dan urutan layar di dalamnya yang tetap.
 */
class NavigasiPanelTest extends TestCase
{
    /**
     * @var list<string>
     */
    private const array GRUP = ['Kurikulum', 'Jadwal', 'Data Induk', 'Presensi', 'Kesiswaan', 'Persuratan', 'Perpustakaan', 'Buku Tamu', 'Pengaturan'];

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
    }

    public function test_the_groups_follow_the_order_of_work(): void
    {
        $this->assertSame(self::GRUP, array_values(array_map(fn (mixed $grup): string => (string) $grup, Filament::getCurrentPanel()->getNavigationGroups())));
    }

    public function test_every_screen_in_the_menu_has_a_group_except_the_dashboard(): void
    {
        foreach ($this->layarMenu() as $layar) {
            if (is_a($layar, Dashboard::class, true)) {
                $this->assertNull($layar::getNavigationGroup(), $layar);

                continue;
            }

            $this->assertContains($layar::getNavigationGroup(), self::GRUP, $layar);
        }
    }

    public function test_the_dashboard_comes_first(): void
    {
        $urutan = $this->layarMenu()->sortBy(fn (string $layar): int => $layar::getNavigationSort() ?? PHP_INT_MAX)->values();

        $this->assertTrue(is_a($urutan->first(), Dashboard::class, true), (string) $urutan->first());
    }

    public function test_the_screens_are_ordered_by_work_within_their_group(): void
    {
        $menu = $this->layarMenu()
            ->reject(fn (string $layar): bool => is_a($layar, Dashboard::class, true))
            ->sortBy(fn (string $layar): int => $layar::getNavigationSort() ?? PHP_INT_MAX)
            ->groupBy(fn (string $layar): string => (string) $layar::getNavigationGroup())
            ->map(fn (Collection $daftar): array => $daftar->map(fn (string $layar): string => (string) $layar::getNavigationLabel())->values()->all())
            ->all();

        $this->assertSame([
            'Kurikulum' => ['Mata Pelajaran', 'Rombel', 'Penugasan Mengajar', 'Kelompok Mapel Pilihan', 'Rekap Beban Mengajar'],
            'Jadwal' => ['Pola Jam', 'Jadwal Jam Pelajaran', 'Periode Khusus', 'Roster Pelajaran', 'Susun Roster', 'Lihat Jadwal'],
            'Data Induk' => ['Guru dan Staf', 'Status Kepegawaian', 'Siswa', 'Wali Murid', 'Tahun Ajaran'],
            'Presensi' => ['Kios Presensi', 'Presensi Harian', 'Permohonan Izin', 'Guru Pengganti', 'Jurnal Mengajar', 'Laporan Harian', 'Rekap Presensi', 'Kartu Presensi', 'Daftar UID', 'Periksa Kartu', 'Hari Libur', 'Pengecualian Jam', 'Hari Wajib PTK', 'Pengaturan Presensi'],
            'Kesiswaan' => ['Aturan Poin', 'Catatan Prestasi'],
            'Persuratan' => ['Daftar Kode Surat', 'Register Surat Keluar', 'Register Surat Masuk'],
            'Perpustakaan' => ['Pengaturan Perpustakaan'],
            'Buku Tamu' => [],
            'Pengaturan' => ['Pengaturan Sekolah', 'Kelola Pengguna', 'Peran', 'Log Aktivitas', 'Kesehatan Server'],
        ], array_merge(array_fill_keys(self::GRUP, []), $menu));
    }

    /**
     * Panel guru: menu pendek tanpa grup, Hari ini paling depan.
     */
    public function test_menu_panel_guru(): void
    {
        Filament::setCurrentPanel('guru');

        $this->assertSame([], Filament::getCurrentPanel()->getNavigationGroups());
        $this->assertSame(['Hari ini'], $this->layarMenu()
            ->sortBy(fn (string $layar): int => $layar::getNavigationSort() ?? PHP_INT_MAX)
            ->map(fn (string $layar): string => (string) $layar::getNavigationLabel())
            ->values()
            ->all());
    }

    /**
     * Halaman dan resource panel yang sedang dipakai yang tampil di menu.
     *
     * @return Collection<int, class-string<Page>|class-string<resource>>
     */
    private function layarMenu(): Collection
    {
        $panel = Filament::getCurrentPanel();

        return collect([...$panel->getPages(), ...$panel->getResources()])
            ->filter(fn (string $layar): bool => $layar::shouldRegisterNavigation())
            ->values();
    }
}
