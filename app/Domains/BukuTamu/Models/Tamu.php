<?php

namespace App\Domains\BukuTamu\Models;

use App\Domains\BukuTamu\Enums\GolonganTamu;
use App\Domains\BukuTamu\Enums\JenisTamu;
use Database\Factories\TamuFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Satu kiriman buku tamu (satu orang atau satu rombongan). Hanya ditulis
 * lewat BukuTamuService. Tidak pernah dihapus permanen; isian sampah
 * ditandai.
 *
 * @property JenisTamu $jenis
 * @property GolonganTamu $golongan
 * @property string $nama
 * @property string|null $asal
 * @property string|null $nama_siswa
 * @property string|null $kelas
 * @property string $keperluan
 * @property string|null $nomor_hp
 * @property string|null $saran
 * @property int $jumlah_orang
 * @property string|null $nama_anggota
 * @property Carbon $tanggal
 * @property Carbon $waktu
 * @property Carbon|null $ditandai_sampah_pada
 * @property int|null $ditandai_sampah_oleh
 */
#[Table('buku_tamu')]
#[Fillable(['jenis', 'golongan', 'nama', 'asal', 'nama_siswa', 'kelas', 'keperluan', 'nomor_hp', 'saran', 'jumlah_orang', 'nama_anggota', 'tanggal', 'waktu', 'ditandai_sampah_pada', 'ditandai_sampah_oleh'])]
#[UseFactory(TamuFactory::class)]
class Tamu extends Model
{
    /** @use HasFactory<TamuFactory> */
    use HasFactory;

    /**
     * Asal yang ditampilkan: untuk orang tua/wali berupa nama siswa dan
     * kelas yang diketik tamu (tanpa dicocokkan dengan data siswa).
     */
    public function asalTampil(): string
    {
        if ($this->jenis === JenisTamu::OrangTua) {
            return "Wali dari {$this->nama_siswa} ({$this->kelas})";
        }

        return (string) $this->asal;
    }

    public function adalahSampah(): bool
    {
        return $this->ditandai_sampah_pada !== null;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'jenis' => JenisTamu::class,
            'golongan' => GolonganTamu::class,
            'jumlah_orang' => 'integer',
            'tanggal' => 'date',
            'waktu' => 'datetime',
            'ditandai_sampah_pada' => 'datetime',
        ];
    }
}
