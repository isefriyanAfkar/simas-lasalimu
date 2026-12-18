<?php

namespace App\Domains\Foundation\Models;

use App\Domains\Foundation\Enums\StatusPersetujuan;
use Carbon\CarbonInterface;
use Database\Factories\PersetujuanDokumenFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Satu persetujuan kepala sekolah atas sebuah dokumen: salinan JSON kanonik
 * (pohon teks dan angka, tanpa logo), sidik sha256-nya, penanda tangan yang
 * disalin saat itu, dan kode verifikasi acak untuk QR. Persetujuan yang
 * salah tidak diubah, tetapi digugurkan (isian diubah) atau dicabut.
 * Hanya ditulis lewat DokumenResmiService.
 *
 * @property int $dokumen_resmi_id
 * @property string $kode_verifikasi
 * @property string $salinan
 * @property string $sidik
 * @property int $penanda_tangan_ptk_id
 * @property string $penanda_tangan_nama
 * @property string|null $penanda_tangan_nip
 * @property string $penanda_tangan_jabatan
 * @property int $disetujui_oleh
 * @property CarbonInterface $disetujui_pada
 * @property StatusPersetujuan $status
 * @property int|null $dicabut_oleh
 * @property CarbonInterface|null $dicabut_pada
 * @property string|null $alasan_cabut
 * @property CarbonInterface|null $gugur_pada
 */
#[Table('persetujuan_dokumen')]
#[Fillable(['dokumen_resmi_id', 'kode_verifikasi', 'salinan', 'sidik', 'penanda_tangan_ptk_id', 'penanda_tangan_nama', 'penanda_tangan_nip', 'penanda_tangan_jabatan', 'disetujui_oleh', 'disetujui_pada', 'status', 'dicabut_oleh', 'dicabut_pada', 'alasan_cabut', 'gugur_pada'])]
#[UseFactory(PersetujuanDokumenFactory::class)]
class PersetujuanDokumen extends Model
{
    /** @use HasFactory<PersetujuanDokumenFactory> */
    use HasFactory;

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
    public function penyetuju(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disetujui_oleh');
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => StatusPersetujuan::class,
            'disetujui_pada' => 'datetime',
            'dicabut_pada' => 'datetime',
            'gugur_pada' => 'datetime',
        ];
    }
}
