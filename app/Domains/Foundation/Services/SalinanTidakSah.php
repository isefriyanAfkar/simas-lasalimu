<?php

namespace App\Domains\Foundation\Services;

use RuntimeException;

/**
 * Dilempar DokumenResmiService dan PdfDokumenResmi bila salinan beku sebuah
 * persetujuan tidak cocok dengan sidiknya, atau dokumen berstatus Disetujui
 * tetapi persetujuan yang sah tidak ditemukan. Pesan pengecualiannya untuk
 * log dan admin; layar dan rute PDF menampilkan PESAN_LAYAR.
 */
class SalinanTidakSah extends RuntimeException
{
    public const string PESAN_LAYAR = 'Salinan dokumen ini tidak dapat diverifikasi. Hubungi admin.';
}
