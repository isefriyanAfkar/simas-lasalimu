{{-- Dasbor admin untuk operator dan super_admin, kalau belum ada Petugas Persuratan yang aktif (PeringatanPetugasPersuratan). --}}
<x-filament-widgets::widget>
    <x-filament::callout
        color="warning"
        icon="heroicon-o-exclamation-triangle"
        heading="Petugas Persuratan belum ada"
        description="Belum ada Petugas Persuratan yang aktif, sehingga surat keluar belum bisa disusun dan surat masuk belum bisa dicatat. Pilih petugas di Pengaturan Sekolah."
    />
</x-filament-widgets::widget>
