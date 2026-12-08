<?php

namespace App\Console\Commands;

use App\Console\Contoh\ContohRosterKertas;
use App\Domains\Academic\Enums\KertasCetak;
use App\Domains\Academic\Services\PdfRoster;
use App\Domains\Academic\Services\PelanggaranAturanAkademik;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * PDF tiruan roster kertas sekolah (ContohRosterKertas) digambar lewat
 * templat dan PdfRoster yang sungguhan, untuk memeriksa hasil cetak tanpa
 * data di database. Ditulis ke folder contoh di disk local
 * (storage/app/private/contoh/roster-contoh-{kertas}.pdf); tidak menyentuh
 * database; ditolak di production.
 */
#[Signature('simas:contoh-cetak-roster {--kertas=f4-tegak : Kertas: f4-tegak, a4-tegak, f4-mendatar, atau a4-mendatar}')]
#[Description('Cetak PDF tiruan roster kertas sekolah tanpa menyentuh database (bukan untuk production)')]
class ContohCetakRoster extends Command
{
    public function handle(ContohRosterKertas $contoh, PdfRoster $pdfRoster): int
    {
        if (app()->isProduction()) {
            $this->components->error('Perintah ini tidak boleh dijalankan di production.');

            return self::FAILURE;
        }

        $pilihan = (string) $this->option('kertas');
        $kertas = KertasCetak::tryFrom($pilihan);

        if ($kertas === null) {
            $sah = implode(', ', array_map(fn (KertasCetak $satu): string => $satu->value, KertasCetak::cases()));
            $this->components->error("Kertas \"{$pilihan}\" tidak dikenal. Pilih salah satu: {$sah}.");

            return self::FAILURE;
        }

        try {
            $hasil = $pdfRoster->buat($contoh->isi(), $kertas);
        } catch (PelanggaranAturanAkademik $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $path = "contoh/roster-contoh-{$kertas->value}.pdf";
        Storage::disk('local')->put($path, $hasil->isi);

        $this->components->info(sprintf(
            'PDF contoh dibuat (%s, huruf %s pt, %d halaman%s): %s',
            $kertas->label(),
            str_replace('.', ',', (string) $hasil->ukuranHuruf),
            $hasil->jumlahHalaman,
            $hasil->dipecah ? ', dipecah per hari' : '',
            Storage::disk('local')->path($path),
        ));

        return self::SUCCESS;
    }
}
