<?php

namespace App\Domains\Persuratan\Models;

use App\Domains\Persuratan\Policies\KodeSuratPolicy;
use Database\Factories\KodeSuratFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Hanya ditulis lewat KodeSuratService. Kode klasifikasi surat (misalnya
 * 421.3) yang ikut membentuk nomor surat keluar. Log aktivitas ditulis
 * eksplisit oleh Service, jadi model ini tidak memakai LogsActivity.
 *
 * @property string $kode
 * @property string $nama
 * @property bool $aktif
 */
#[Table('kode_surat')]
#[Fillable(['kode', 'nama', 'aktif'])]
#[UseFactory(KodeSuratFactory::class)]
#[UsePolicy(KodeSuratPolicy::class)]
class KodeSurat extends Model
{
    /** @use HasFactory<KodeSuratFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'aktif' => 'boolean',
        ];
    }
}
