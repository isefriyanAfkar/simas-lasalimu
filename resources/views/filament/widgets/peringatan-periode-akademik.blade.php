{{-- Dasbor admin untuk operator dan super_admin: semester aktif segera berakhir tanpa semester berikutnya, atau hari ini hari kerja tanpa semester (PeringatanPeriodeAkademik). --}}
<x-filament-widgets::widget>
    @php($semesterBerakhir = \App\Filament\Widgets\PeringatanPeriodeAkademik::semesterSegeraBerakhir())

    @if ($semesterBerakhir !== null)
        <x-filament::callout
            color="warning"
            icon="heroicon-o-exclamation-triangle"
            heading="Semester aktif segera berakhir"
            :description="'Semester aktif berakhir pada '.$semesterBerakhir->tanggal_selesai->format('d-m-Y').' dan belum ada semester berikutnya. Tambahkan tahun ajaran atau semester berikutnya di menu Tahun Ajaran sebelum tanggal itu; tanpa semester, presensi gerbang ditolak.'"
        />
    @endif

    @if (\App\Filament\Widgets\PeringatanPeriodeAkademik::hariIniHariKerjaTanpaSemester())
        <x-filament::callout
            color="danger"
            icon="heroicon-o-exclamation-triangle"
            heading="Hari ini tanpa semester"
            description="Hari ini hari kerja, tetapi tidak masuk semester mana pun, sehingga presensi gerbang ditolak. Tambahkan tahun ajaran atau semester yang mencakup hari ini di menu Tahun Ajaran, atau catat hari libur di menu Hari Libur kalau memang libur."
        />
    @endif
</x-filament-widgets::widget>
