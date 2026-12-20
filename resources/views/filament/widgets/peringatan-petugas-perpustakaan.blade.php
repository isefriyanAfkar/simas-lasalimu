{{-- Dasbor admin untuk operator dan super_admin, kalau belum ada Petugas Perpustakaan yang aktif (PeringatanPetugasPerpustakaan). --}}
<x-filament-widgets::widget>
    <x-filament::callout
        color="warning"
        icon="heroicon-o-exclamation-triangle"
        heading="Petugas Perpustakaan belum ada"
        description="Belum ada Petugas Perpustakaan yang aktif, sehingga buku belum bisa dikelola dan belum ada yang bisa meminjamkan. Pilih petugas di Pengaturan Perpustakaan."
    />
</x-filament-widgets::widget>
