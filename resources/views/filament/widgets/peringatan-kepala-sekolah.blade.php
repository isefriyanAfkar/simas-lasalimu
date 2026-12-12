{{-- Dasbor admin untuk operator dan super_admin, kalau kepala sekolah bukan guru aktif (PeringatanKepalaSekolah). --}}
<x-filament-widgets::widget>
    <x-filament::callout
        color="warning"
        icon="heroicon-o-exclamation-triangle"
        heading="Kepala sekolah bukan guru aktif"
        description="Kepala sekolah di Pengaturan Sekolah bukan guru aktif, sehingga tidak bisa membuka panel guru untuk melihat E-POIN. Pilih ulang kepala sekolah di Pengaturan Sekolah."
    />
</x-filament-widgets::widget>
