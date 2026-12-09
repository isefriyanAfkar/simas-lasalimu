<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\AksiAkademik;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Models\WaliKelas;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KeunikanDatabase;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Enums\JenisPtk;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The only place that writes homeroom teachers (wali_kelas).
 *
 * Rules:
 * - only for a rombel of the active school year or a later one; an earlier
 *   school year is only read. Without an active school year nothing is
 *   written
 * - the teacher is a PTK of kind guru whose status is aktif when set
 * - a rombel has at most one active homeroom teacher, and a teacher is
 *   homeroom of at most one active rombel per school year (an active row of
 *   last year does not block this year). Both are checked under locks and
 *   guarded by unique indexes on a generated column; a violation that still
 *   happens becomes a field error (KeunikanDatabase)
 * - the dates lie inside the rombel's school year
 * - ganti() and akhiri() are dated today or earlier: a homeroom teacher is
 *   active while not ended, so a later date would take effect at once
 * - ganti() ends the current one and starts the new one on the same date,
 *   with a reason, in one transaction: a refused new teacher leaves the old
 *   one active. akhiri() ends one with a date and a reason
 * - a teacher whose status changes keeps the homeroom role; peringatan()
 *   tells the rombel page to change it
 * - every change is logged explicitly, with the rombel as subject
 *
 * Locks, in this order: the rombel's school year (shared), the rombel (for
 * update), the teacher (shared), then the rombel's homeroom rows and the
 * teacher's homeroom rows of that school year (for update). The school
 * year comes first because a homeroom row refers to it and
 * TahunAjaranService::delete holds it while it counts rombel. No identity
 * lock. RombelService::delete locks the rombel and then counts these rows,
 * the same direction.
 */
class WaliKelasService
{
    private const int ATTEMPTS = 3;

    /**
     * @var array<string, array{string, string}>
     */
    private const array INDEKS_UNIK = [
        'wali_kelas_satu_per_rombel' => ['ptk_id', 'Wali kelas rombel ini baru saja ditetapkan pengguna lain. Periksa riwayatnya, lalu coba lagi.'],
        'wali_kelas_satu_rombel_per_guru' => ['ptk_id', 'Guru ini baru saja ditetapkan sebagai wali kelas rombel lain. Periksa daftar, lalu coba lagi.'],
    ];

    public function __construct(private PeriodeAkademik $periodeAkademik, private WaktuSekolah $waktuSekolah) {}

    /**
     * @param  array<string, mixed>  $data  ptk_id, tanggal_mulai (Y-m-d)
     *
     * @throws ValidationException
     * @throws PelanggaranAturanAkademik
     */
    public function tetapkan(User $pelaku, Rombel $rombel, array $data): WaliKelas
    {
        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): WaliKelas => DB::transaction(function () use ($pelaku, $rombel, $data): WaliKelas {
            $terkunci = $this->kunciRombelTerbuka($rombel);
            $ptk = $this->kunciPtk($data['ptk_id'] ?? null);
            $aktif = $this->kunciWaliAktif($terkunci);

            if ($aktif !== null) {
                throw PelanggaranAturanAkademik::rombelSudahPunyaWali($terkunci->nama, $aktif->ptk->nama_lengkap);
            }

            $tahunAjaran = $terkunci->tahunAjaran;
            $galat = [];
            $galatPtk = $this->galatPtk($ptk, $terkunci, $tahunAjaran);
            $galatTanggal = $this->galatTanggal($data['tanggal_mulai'] ?? null, $tahunAjaran);

            if ($galatPtk !== null) {
                $galat['ptk_id'] = $galatPtk;
            }

            if ($galatTanggal !== null) {
                $galat['tanggal_mulai'] = $galatTanggal;
            }

            if ($galat !== [] || $ptk === null) {
                throw ValidationException::withMessages($galat);
            }

            $wali = WaliKelas::create([
                'rombel_id' => (int) $terkunci->getKey(),
                'tahun_ajaran_id' => $terkunci->tahun_ajaran_id,
                'ptk_id' => (int) $ptk->getKey(),
                'tanggal_mulai' => (string) $data['tanggal_mulai'],
            ]);

            $this->catat(AksiAkademik::WaliKelasDitetapkan, $pelaku, $terkunci, ['wali_kelas' => $ptk->nama_lengkap, 'tanggal_mulai' => (string) $data['tanggal_mulai']]);

            return $wali;
        }, self::ATTEMPTS));
    }

    /**
     * Ends the current homeroom teacher and starts $data['ptk_id'] on the
     * same date, with a reason.
     *
     * @param  array<string, mixed>  $data  ptk_id, tanggal (Y-m-d), catatan
     *
     * @throws ValidationException
     * @throws PelanggaranAturanAkademik
     */
    public function ganti(User $pelaku, Rombel $rombel, array $data): WaliKelas
    {
        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): WaliKelas => DB::transaction(function () use ($pelaku, $rombel, $data): WaliKelas {
            $terkunci = $this->kunciRombelTerbuka($rombel);
            $ptk = $this->kunciPtk($data['ptk_id'] ?? null);
            $lama = $this->kunciWaliAktif($terkunci);

            if ($lama === null) {
                throw PelanggaranAturanAkademik::rombelBelumPunyaWali($terkunci->nama);
            }

            $tahunAjaran = $terkunci->tahunAjaran;
            $catatan = is_string($data['catatan'] ?? null) ? trim($data['catatan']) : '';
            $galat = [];
            $galatPtk = $ptk !== null && $ptk->is($lama->ptk) ? "{$ptk->nama_lengkap} sudah wali kelas rombel ini." : $this->galatPtk($ptk, $terkunci, $tahunAjaran);
            $galatTanggal = $this->galatTanggal($data['tanggal'] ?? null, $tahunAjaran);

            $galatTanggal ??= $this->galatSesudahHariIni((string) $data['tanggal']);

            if ($galatTanggal === null && (string) $data['tanggal'] < $lama->tanggal_mulai->toDateString()) {
                $galatTanggal = 'Tanggal ganti tidak boleh sebelum wali kelas sekarang mulai ('.$lama->tanggal_mulai->toDateString().').';
            }

            if ($galatPtk !== null) {
                $galat['ptk_id'] = $galatPtk;
            }

            if ($galatTanggal !== null) {
                $galat['tanggal'] = $galatTanggal;
            }

            if ($catatan === '' || mb_strlen($catatan) > 500) {
                $galat['catatan'] = $catatan === '' ? 'Catatan wajib diisi.' : 'Catatan paling banyak 500 karakter.';
            }

            if ($galat !== [] || $ptk === null) {
                throw ValidationException::withMessages($galat);
            }

            $tanggal = (string) $data['tanggal'];
            $lama->update(['tanggal_selesai' => $tanggal, 'catatan' => $catatan]);
            $baru = WaliKelas::create([
                'rombel_id' => (int) $terkunci->getKey(),
                'tahun_ajaran_id' => $terkunci->tahun_ajaran_id,
                'ptk_id' => (int) $ptk->getKey(),
                'tanggal_mulai' => $tanggal,
            ]);

            $this->catat(AksiAkademik::WaliKelasDiganti, $pelaku, $terkunci, ['wali_kelas' => $ptk->nama_lengkap, 'menggantikan' => $lama->ptk->nama_lengkap, 'tanggal' => $tanggal, 'catatan' => $catatan]);

            return $baru;
        }, self::ATTEMPTS));
    }

    /**
     * @param  array<string, mixed>  $data  tanggal_selesai (Y-m-d), catatan
     *
     * @throws ValidationException
     * @throws PelanggaranAturanAkademik
     */
    public function akhiri(User $pelaku, WaliKelas $wali, array $data): WaliKelas
    {
        return DB::transaction(function () use ($pelaku, $wali, $data): WaliKelas {
            $rombel = $this->kunciRombelTerbuka($wali->rombel);
            $terkunci = WaliKelas::query()->whereKey($wali->getKey())->lockForUpdate()->firstOrFail();

            if ($terkunci->tanggal_selesai !== null) {
                throw PelanggaranAturanAkademik::perwalianSudahBerakhir($terkunci->tanggal_selesai->toDateString());
            }

            $catatan = is_string($data['catatan'] ?? null) ? trim($data['catatan']) : '';
            $galat = [];
            $galatTanggal = $this->galatTanggal($data['tanggal_selesai'] ?? null, $rombel->tahunAjaran);

            $galatTanggal ??= $this->galatSesudahHariIni((string) $data['tanggal_selesai']);

            if ($galatTanggal === null && (string) $data['tanggal_selesai'] < $terkunci->tanggal_mulai->toDateString()) {
                $galatTanggal = 'Tanggal selesai tidak boleh sebelum tanggal mulai ('.$terkunci->tanggal_mulai->toDateString().').';
            }

            if ($galatTanggal !== null) {
                $galat['tanggal_selesai'] = $galatTanggal;
            }

            if ($catatan === '' || mb_strlen($catatan) > 500) {
                $galat['catatan'] = $catatan === '' ? 'Catatan wajib diisi.' : 'Catatan paling banyak 500 karakter.';
            }

            if ($galat !== []) {
                throw ValidationException::withMessages($galat);
            }

            $terkunci->update(['tanggal_selesai' => (string) $data['tanggal_selesai'], 'catatan' => $catatan]);
            $this->catat(AksiAkademik::WaliKelasDiakhiri, $pelaku, $rombel, ['wali_kelas' => $terkunci->ptk->nama_lengkap, 'tanggal_selesai' => (string) $data['tanggal_selesai'], 'catatan' => $catatan]);

            return $wali->refresh();
        });
    }

    /**
     * The rombel's active homeroom teacher, a plain read for display.
     */
    public function waliAktif(Rombel $rombel): ?WaliKelas
    {
        return WaliKelas::query()->with('ptk.user')->where('rombel_id', $rombel->getKey())->whereNull('tanggal_selesai')->first();
    }

    /**
     * Rombel tahun ajaran aktif yang wali aktifnya (belum diakhiri) $ptk,
     * urut tampilan, untuk rekap presensi kelas. Wali yang sudah diakhiri
     * tidak lagi mendapat rombel itu. Tanpa tahun ajaran aktif, kosong.
     * Baca polos, tanpa kunci.
     *
     * @return list<Rombel>
     */
    public function rombelDiwalikan(Ptk $ptk): array
    {
        $tahunAjaran = $this->periodeAkademik->tahunAjaranAktif();

        if ($tahunAjaran === null) {
            return [];
        }

        return Rombel::query()
            ->where('tahun_ajaran_id', $tahunAjaran->getKey())
            ->whereIn('id', WaliKelas::query()->select('rombel_id')->where('ptk_id', $ptk->getKey())->where('tahun_ajaran_id', $tahunAjaran->getKey())->whereNull('tanggal_selesai'))
            ->urutanTampilan()
            ->get()
            ->all();
    }

    /**
     * A warning for the rombel page when the active homeroom teacher is no
     * longer active; the role is never released by itself.
     */
    public function peringatan(Rombel $rombel): ?string
    {
        $wali = $this->waliAktif($rombel);

        if ($wali === null || $wali->ptk->status === StatusPtk::Aktif) {
            return null;
        }

        return "Wali kelas {$wali->ptk->nama_lengkap} sudah tidak aktif (status {$wali->ptk->status->label()}). Ganti wali kelasnya.";
    }

    /**
     * Whether the rombel's school year is the active one or later, so its
     * homeroom teacher may still change.
     */
    public function terbuka(Rombel $rombel): bool
    {
        $aktif = $this->periodeAkademik->tahunAjaranAktif();

        return $aktif !== null && $rombel->tahunAjaran->tanggal_mulai->gte($aktif->tanggal_mulai);
    }

    /**
     * @throws PelanggaranAturanAkademik
     */
    private function kunciRombelTerbuka(Rombel $rombel): Rombel
    {
        TahunAjaran::query()->whereKey(Rombel::query()->whereKey($rombel->getKey())->value('tahun_ajaran_id'))->sharedLock()->first(['id']);
        $terkunci = Rombel::query()->whereKey($rombel->getKey())->lockForUpdate()->firstOrFail();

        if ($this->periodeAkademik->tahunAjaranAktif() === null) {
            throw PelanggaranAturanAkademik::belumAdaTahunAjaranAktif();
        }

        if (! $this->terbuka($terkunci)) {
            throw PelanggaranAturanAkademik::tahunAjaranWaliKelasSudahLewat($terkunci->tahunAjaran->nama);
        }

        return $terkunci;
    }

    private function kunciPtk(mixed $ptkId): ?Ptk
    {
        return is_numeric($ptkId) ? Ptk::query()->whereKey((int) $ptkId)->sharedLock()->first() : null;
    }

    private function kunciWaliAktif(Rombel $rombel): ?WaliKelas
    {
        return WaliKelas::query()->where('rombel_id', $rombel->getKey())->whereNull('tanggal_selesai')->lockForUpdate()->first();
    }

    private function galatPtk(?Ptk $ptk, Rombel $rombel, TahunAjaran $tahunAjaran): ?string
    {
        if ($ptk === null) {
            return 'Pilih guru.';
        }

        if ($ptk->jenis_ptk !== JenisPtk::Guru) {
            return "{$ptk->nama_lengkap} bukan guru, jadi tidak bisa menjadi wali kelas.";
        }

        if ($ptk->status !== StatusPtk::Aktif) {
            return "{$ptk->nama_lengkap} tidak aktif (status {$ptk->status->label()}), jadi tidak bisa menjadi wali kelas.";
        }

        $lain = WaliKelas::query()
            ->with('rombel')
            ->where('ptk_id', $ptk->getKey())
            ->where('tahun_ajaran_id', $tahunAjaran->getKey())
            ->whereNull('tanggal_selesai')
            ->where('rombel_id', '!=', $rombel->getKey())
            ->lockForUpdate()
            ->first();

        return $lain === null ? null : "{$ptk->nama_lengkap} sudah wali kelas {$lain->rombel->nama} di tahun ajaran {$tahunAjaran->nama}.";
    }

    private function galatTanggal(mixed $tanggal, TahunAjaran $tahunAjaran): ?string
    {
        $mulai = $tahunAjaran->tanggal_mulai->toDateString();
        $selesai = $tahunAjaran->tanggal_selesai->toDateString();
        $validator = Validator::make(['tanggal' => $tanggal], ['tanggal' => ['required', 'date_format:Y-m-d']], [], ['tanggal' => 'tanggal']);

        if ($validator->fails()) {
            return $validator->errors()->first('tanggal');
        }

        return (string) $tanggal < $mulai || (string) $tanggal > $selesai
            ? "Tanggal harus di dalam tahun ajaran {$tahunAjaran->nama} ({$mulai} sampai {$selesai})."
            : null;
    }

    /**
     * A homeroom teacher is active while not ended, whatever the dates, so
     * ending or changing it later than today is refused: it would take
     * effect at once. Hari ini dibaca lewat WaktuSekolah.
     */
    private function galatSesudahHariIni(string $tanggal): ?string
    {
        $hariIni = $this->waktuSekolah->hariIni();

        return $tanggal > $hariIni ? "Tanggal tidak boleh sesudah hari ini ({$hariIni})." : null;
    }

    /**
     * @param  array<string, string>  $atribut
     */
    private function catat(AksiAkademik $aksi, User $pelaku, Rombel $rombel, array $atribut): void
    {
        activity(AktivitasAkademik::LOG_NAME)
            ->causedBy($pelaku)
            ->performedOn($rombel)
            ->event($aksi->value)
            ->withChanges(['attributes' => $atribut])
            ->log($aksi->label());
    }
}
