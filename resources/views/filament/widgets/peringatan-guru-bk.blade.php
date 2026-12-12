{{-- Dasbor admin untuk operator dan super_admin, kalau semester aktif belum punya guru BK (PeringatanGuruBk). --}}
<x-filament-widgets::widget>
    <x-filament::callout
        color="warning"
        icon="heroicon-o-exclamation-triangle"
        heading="Guru BK belum ada"
        description="Semester aktif belum punya guru BK. Tugaskan mata pelajaran berlayanan BK di Penugasan Mengajar supaya pelanggaran dan tindak lanjut poin bisa dicatat."
    />
</x-filament-widgets::widget>
