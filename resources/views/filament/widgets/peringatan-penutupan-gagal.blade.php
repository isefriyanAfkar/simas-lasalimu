{{-- Dasbor admin untuk super_admin: penutupan presensi gerbang atau jurnal gagal dan belum berhasil lagi (PeringatanPenutupanGagal). Pesan galat sengaja tidak ditampilkan. --}}
<x-filament-widgets::widget>
    <x-filament::callout
        color="danger"
        icon="heroicon-o-exclamation-triangle"
        heading="Penutupan gagal"
        :description="$label.' gagal pada '.$waktu.'.'"
    >
        <x-slot name="footer">
            <x-filament::link :href="$url">Lihat Kesehatan Server.</x-filament::link>
        </x-slot>
    </x-filament::callout>
</x-filament-widgets::widget>
