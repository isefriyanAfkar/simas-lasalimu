<?php

namespace App\Domains\Persuratan\Models;

use App\Domains\Foundation\Models\DokumenResmi;
use App\Domains\Foundation\Models\User;
use App\Domains\Persuratan\Enums\SifatSurat;
use Carbon\CarbonInterface;
use Database\Factories\SuratKeluarFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Baris register surat keluar, sekaligus sumber_id dokumen resmi
 * 'surat-keluar-umum'. Hanya ditulis lewat SuratKeluarService dan
 * JenisDokumenSuratKeluar::beriNomor. Log aktivitas ditulis eksplisit oleh
 * keduanya, jadi model ini tidak memakai LogsActivity.
 *
 * @property int $kode_surat_id
 * @property string $hal
 * @property string $alamat_penerima
 * @property SifatSurat $sifat
 * @property int|null $dokumen_resmi_id
 * @property int|null $disalin_dari_id
 * @property int|null $tahun
 * @property int|null $urut
 * @property string|null $nomor
 * @property CarbonInterface|null $tanggal_nomor
 * @property int $dibuat_oleh
 */
#[Table('surat_keluar')]
#[Fillable(['kode_surat_id', 'hal', 'alamat_penerima', 'sifat', 'dokumen_resmi_id', 'disalin_dari_id', 'tahun', 'urut', 'nomor', 'tanggal_nomor', 'dibuat_oleh'])]
#[UseFactory(SuratKeluarFactory::class)]
class SuratKeluar extends Model
{
    /** @use HasFactory<SuratKeluarFactory> */
    use HasFactory;

    /**
     * @return BelongsTo<KodeSurat, $this>
     */
    public function kodeSurat(): BelongsTo
    {
        return $this->belongsTo(KodeSurat::class);
    }

    /**
     * @return BelongsTo<DokumenResmi, $this>
     */
    public function dokumen(): BelongsTo
    {
        return $this->belongsTo(DokumenResmi::class, 'dokumen_resmi_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function pembuat(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dibuat_oleh');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sifat' => SifatSurat::class,
            'tahun' => 'integer',
            'urut' => 'integer',
            'tanggal_nomor' => 'date',
        ];
    }
}
