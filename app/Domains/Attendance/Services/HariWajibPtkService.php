<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\AksiPresensi;
use App\Domains\Attendance\Models\HariWajibPresensiPtk;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Models\Ptk;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The days each staff member must attend. Without a choice of their own
 * (no row), a staff member must attend every day; the day still has to be
 * a school day for staff (JadwalPresensi). Only the end-of-day closing asks
 * this: a staff member who scans on a day outside their days is simply
 * present.
 *
 * Rules for ubah():
 * - hari is a list of days of the week, 1 (Monday) to 7 (Sunday); an empty
 *   list means the person never has to attend
 * - a change is logged (log "presensi", event hari_wajib_ptk_diubah) with
 *   the old and new days, in the same transaction; no change logs nothing
 *
 * Locks only the person's row in hari_wajib_presensi_ptk; the staff row is
 * not locked.
 */
class HariWajibPtkService
{
    private const int ATTEMPTS = 3;

    public function wajib(Ptk $ptk, Hari $hari): bool
    {
        $baris = $this->baris($ptk);

        return $baris === null || $baris->{HariWajibPresensiPtk::kolom($hari)};
    }

    /**
     * @return list<Hari>
     */
    public function hariWajib(Ptk $ptk): array
    {
        $baris = $this->baris($ptk);

        return array_values(array_filter(Hari::cases(), fn (Hari $hari): bool => $baris === null || $baris->{HariWajibPresensiPtk::kolom($hari)}));
    }

    /**
     * @param  array<string, mixed>  $data  hari: list of 1..7
     *
     * @throws ValidationException
     */
    public function ubah(User $pelaku, Ptk $ptk, array $data): void
    {
        /** @var array{hari: list<int|string>} $valid */
        $valid = Validator::make($data, [
            'hari' => ['present', 'array'],
            'hari.*' => ['integer', 'between:1,7'],
        ], [], ['hari' => 'hari wajib', 'hari.*' => 'hari'])->validate();
        $dipilih = array_map('intval', $valid['hari']);

        DB::transaction(function () use ($pelaku, $ptk, $dipilih): void {
            $baris = HariWajibPresensiPtk::query()->where('ptk_id', $ptk->getKey())->lockForUpdate()->first();
            $sebelum = $this->label($this->hariWajib($ptk));
            $kolom = [];

            foreach (Hari::cases() as $hari) {
                $kolom[HariWajibPresensiPtk::kolom($hari)] = in_array($hari->value, $dipilih, true);
            }

            if ($baris === null) {
                HariWajibPresensiPtk::query()->create(['ptk_id' => $ptk->getKey(), ...$kolom]);
            } else {
                $baris->update($kolom);
            }

            $sesudah = $this->label($this->hariWajib($ptk));

            if ($sesudah !== $sebelum) {
                activity('presensi')
                    ->causedBy($pelaku)
                    ->performedOn($ptk)
                    ->event(AksiPresensi::HariWajibPtkDiubah->value)
                    ->withChanges(['attributes' => ['hari_wajib' => $sesudah], 'old' => ['hari_wajib' => $sebelum]])
                    ->log(AksiPresensi::HariWajibPtkDiubah->label());
            }
        }, self::ATTEMPTS);
    }

    /**
     * Active staff who must attend on that day of the week: those without
     * their own choice, and those whose choice includes it.
     *
     * @return Builder<Ptk>
     */
    public function queryPtkWajib(Hari $hari): Builder
    {
        $kolom = HariWajibPresensiPtk::kolom($hari);

        return Ptk::query()
            ->select('ptk.*')
            ->leftJoin('hari_wajib_presensi_ptk', 'hari_wajib_presensi_ptk.ptk_id', '=', 'ptk.id')
            ->where('ptk.status', StatusPtk::Aktif->value)
            ->where(fn (Builder $query): Builder => $query->whereNull('hari_wajib_presensi_ptk.id')->orWhere("hari_wajib_presensi_ptk.{$kolom}", true));
    }

    /**
     * "Senin, Rabu, Jumat", or "—" for no day.
     *
     * @param  list<Hari>  $hari
     */
    public function label(array $hari): string
    {
        return $hari === [] ? '—' : implode(', ', array_map(fn (Hari $satu): string => $satu->label(), $hari));
    }

    private function baris(Ptk $ptk): ?HariWajibPresensiPtk
    {
        return HariWajibPresensiPtk::query()->where('ptk_id', $ptk->getKey())->first();
    }
}
