<?php

namespace App\Domains\Attendance\Models;

use App\Domains\Foundation\Enums\Hari;
use App\Domains\People\Models\Ptk;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The chosen attendance days of one staff member; without a row the staff
 * member must attend every day. Written only through HariWajibPtkService.
 *
 * @property int $ptk_id
 * @property bool $senin
 * @property bool $selasa
 * @property bool $rabu
 * @property bool $kamis
 * @property bool $jumat
 * @property bool $sabtu
 * @property bool $minggu
 */
#[Table('hari_wajib_presensi_ptk')]
#[Fillable(['ptk_id', 'senin', 'selasa', 'rabu', 'kamis', 'jumat', 'sabtu', 'minggu'])]
class HariWajibPresensiPtk extends Model
{
    /**
     * The column of each day of the week.
     *
     * @var array<int, string>
     */
    public const array KOLOM = [1 => 'senin', 2 => 'selasa', 3 => 'rabu', 4 => 'kamis', 5 => 'jumat', 6 => 'sabtu', 7 => 'minggu'];

    public static function kolom(Hari $hari): string
    {
        return self::KOLOM[$hari->value];
    }

    /**
     * @return BelongsTo<Ptk, $this>
     */
    public function ptk(): BelongsTo
    {
        return $this->belongsTo(Ptk::class);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return array_fill_keys(self::KOLOM, 'boolean');
    }
}
