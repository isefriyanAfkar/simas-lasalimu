<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\AksiAkademik;
use App\Domains\Academic\Enums\SumberJamPelajaran;
use App\Domains\Academic\Models\PolaJam;
use App\Domains\Academic\Models\PolaJamMingguan;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KeunikanDatabase;
use App\Domains\Foundation\Services\WaktuSekolah;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The only place that writes the weekly lesson schedule (pola_jam_mingguan):
 * which lesson time pattern holds on a day of the week, as dated versions.
 * A change is a new version of that day, in force from the date chosen; a
 * version whose date has come is never changed or removed, so a past date
 * keeps the lesson times that held on it (JamPelajaran::untuk).
 *
 * Rules for ubah:
 * - hari is a day of the week (1 Monday to 7 Sunday); berlaku_mulai is a
 *   Y-m-d date, not before tanggalBerlakuTerawal(hari, pattern): today when
 *   the change may touch today, else tomorrow. Only a version for today's
 *   day of the week changes today, and only when no holiday or special
 *   period covers today; it may then do so only while neither today's
 *   first slot now nor the new pattern's first slot has started
 *   (JamPelajaran::tanggalBerlakuTerawalUntuk, the one rule)
 * - pola_jam_id is an existing pattern, or null for no lessons that day
 * - saving again for a date that already has a version of that day changes
 *   that version (it has not started, by the rule above)
 * - a version equal to the one it replaces, or to the one of that date, is
 *   refused: "Tidak ada yang berubah." A day without any version counts as
 *   no lessons
 * - two first saves of the same day and date at once end as a field error
 *   (retried, then the unique index turned into a field error)
 *
 * batalkan removes a version that has not started: dated on or after the
 * earliest date a change may take effect, the same "started" as ubah's. A
 * version dated today is removed only while the pattern today goes back to
 * has not started either. One already removed is refused with "Jadwal ini
 * sudah dibatalkan.".
 *
 * Locks, in this order: the pattern (shared), then every version of that
 * day (for update), the same order PolaJamService follows (the pattern, then
 * a locking count of the versions), so the two never wait on each other in
 * a cycle. Every change is logged explicitly in the same transaction, with
 * the pattern names (old and new), the version's label kept for when it is
 * cancelled.
 */
class PolaJamMingguanService
{
    public const string PESAN_SAMA = 'Pola itu sudah berlaku pada tanggal tersebut. Pilih pola lain atau tanggal lain.';

    public const string PESAN_BELUM_ADA_JADWAL = 'Hari itu belum punya jadwal, jadi memang tidak ada pelajaran. Pilih pola jam kalau ingin ada pelajaran.';

    public const string PESAN_SUDAH_TANPA_PELAJARAN = 'Hari itu memang sudah tidak ada pelajaran pada tanggal tersebut. Pilih pola jam atau tanggal lain.';

    private const int ATTEMPTS = 3;

    /**
     * @var array<string, array{string, string}>
     */
    private const array INDEKS_UNIK = [
        'pola_jam_mingguan_hari_berlaku_mulai_unique' => ['berlaku_mulai', 'Jadwal hari ini untuk tanggal itu baru saja disimpan dari tempat lain. Muat ulang halaman, lalu periksa lagi.'],
    ];

    private const string TANPA_PELAJARAN = 'Tidak ada pelajaran';

    public function __construct(private JamPelajaran $jamPelajaran, private WaktuSekolah $waktuSekolah) {}

    /**
     * @param  array<string, mixed>  $data  hari, berlaku_mulai, pola_jam_id (null: no lessons)
     *
     * @throws ValidationException
     */
    public function ubah(User $pelaku, array $data): PolaJamMingguan
    {
        /** @var array{hari: int|string, berlaku_mulai: string, pola_jam_id: int|string|null} $valid */
        $valid = Validator::make($data, [
            'hari' => ['required', 'integer', 'between:1,7'],
            'berlaku_mulai' => ['bail', 'required', 'date_format:Y-m-d'],
            'pola_jam_id' => ['present', 'nullable', 'integer'],
        ], [], ['hari' => 'hari', 'berlaku_mulai' => 'berlaku mulai', 'pola_jam_id' => 'pola jam'])->validate();

        $hari = Hari::from((int) $valid['hari']);
        $berlakuMulai = $valid['berlaku_mulai'];

        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): PolaJamMingguan => DB::transaction(function () use ($pelaku, $valid, $hari, $berlakuMulai): PolaJamMingguan {
            $polaJam = $valid['pola_jam_id'] === null ? null : PolaJam::query()->with('slot')->sharedLock()->find((int) $valid['pola_jam_id']);

            if ($valid['pola_jam_id'] !== null && $polaJam === null) {
                throw ValidationException::withMessages(['pola_jam_id' => 'Pola jam tidak ditemukan. Muat ulang halaman, lalu pilih lagi.']);
            }

            $terawal = $this->tanggalBerlakuTerawal($hari, $polaJam);

            if ($berlakuMulai < $terawal) {
                throw ValidationException::withMessages(['berlaku_mulai' => "Jadwal baru berlaku paling cepat {$terawal}."]);
            }

            $versi = PolaJamMingguan::query()->with('polaJam')->where('hari', $hari->value)->lockForUpdate()->get();
            $sama = $versi->first(fn (PolaJamMingguan $satu): bool => $satu->berlaku_mulai->toDateString() === $berlakuMulai);
            $pembanding = $sama ?? $versi
                ->filter(fn (PolaJamMingguan $satu): bool => $satu->berlaku_mulai->toDateString() <= $berlakuMulai)
                ->sortByDesc(fn (PolaJamMingguan $satu): string => $satu->berlaku_mulai->toDateString())
                ->first();

            if ($pembanding?->pola_jam_id === $polaJam?->getKey()) {
                throw ValidationException::withMessages(['berlaku_mulai' => match (true) {
                    $polaJam !== null => self::PESAN_SAMA,
                    $pembanding === null => self::PESAN_BELUM_ADA_JADWAL,
                    default => self::PESAN_SUDAH_TANPA_PELAJARAN,
                }]);
            }

            $lama = self::namaPola($pembanding?->polaJam);

            if ($sama !== null) {
                $sama->update(['pola_jam_id' => $polaJam?->getKey()]);
                $this->catat($pelaku, $sama, AksiAkademik::JamPelajaranDiubah, ['pola' => self::namaPola($polaJam)], ['pola' => $lama]);

                return $sama;
            }

            $baru = PolaJamMingguan::query()->create([
                'hari' => $hari,
                'berlaku_mulai' => $berlakuMulai,
                'pola_jam_id' => $polaJam?->getKey(),
            ]);
            $this->catat($pelaku, $baru, AksiAkademik::JamPelajaranDijadwalkan, ['pola' => self::namaPola($polaJam)], ['pola' => $lama]);

            return $baru;
        }, self::ATTEMPTS));
    }

    /**
     * The earliest date $polaJam (null: no lessons) may take effect as the
     * pattern of $hari: today when it may touch today, else tomorrow, by
     * JamPelajaran::tanggalBerlakuTerawalUntuk. ubah and the forms both ask
     * here.
     */
    public function tanggalBerlakuTerawal(Hari $hari, ?PolaJam $polaJam): string
    {
        return $this->jamPelajaran->tanggalBerlakuTerawalUntuk($this->hariIniJika($hari, $polaJam));
    }

    /**
     * Sama dengan tanggalBerlakuTerawal, untuk form yang hanya memegang id
     * pola (null: tanpa pelajaran). Null kalau pola itu tidak ditemukan.
     */
    public function tanggalBerlakuTerawalUntukId(Hari $hari, ?int $polaJamId): ?string
    {
        if ($polaJamId === null) {
            return $this->tanggalBerlakuTerawal($hari, null);
        }

        $polaJam = PolaJam::query()->with('slot')->find($polaJamId);

        return $polaJam === null ? null : $this->tanggalBerlakuTerawal($hari, $polaJam);
    }

    /**
     * Hari pertama dalam seminggu (mulai Senin) yang belum punya versi
     * jadwal sama sekali, supaya Atur jadwal mulai dari jadwal yang masih
     * kosong; null kalau setiap hari sudah punya.
     */
    public function hariTanpaJadwal(): ?Hari
    {
        $terisi = PolaJamMingguan::query()->distinct()->pluck('hari')
            ->map(fn (Hari $hari): int => $hari->value)
            ->all();

        foreach (Hari::cases() as $hari) {
            if (! in_array($hari->value, $terisi, true)) {
                return $hari;
            }
        }

        return null;
    }

    /**
     * Whether the version has started: dated before the earliest date a
     * change may take effect. Shown as Berlaku or Lama, never cancelled.
     */
    public function sudahMulai(PolaJamMingguan $versi): bool
    {
        return $versi->berlaku_mulai->toDateString() < $this->jamPelajaran->tanggalBerlakuTerawal();
    }

    /**
     * Remove a version that has not started.
     *
     * @throws PelanggaranAturanAkademik
     */
    public function batalkan(User $pelaku, PolaJamMingguan $versi): void
    {
        DB::transaction(function () use ($pelaku, $versi): void {
            $terkunci = PolaJamMingguan::query()->with('polaJam')->lockForUpdate()->find($versi->getKey());

            if ($terkunci === null) {
                throw PelanggaranAturanAkademik::jadwalJamPelajaranSudahDibatalkan();
            }

            if ($this->sudahMulai($terkunci)) {
                throw PelanggaranAturanAkademik::jadwalJamPelajaranSudahBerlaku();
            }

            $sebelumnya = PolaJamMingguan::query()
                ->with('polaJam')
                ->where('hari', $terkunci->hari->value)
                ->whereDate('berlaku_mulai', '<', $terkunci->berlaku_mulai->toDateString())
                ->orderByDesc('berlaku_mulai')
                ->first();

            $dariHariIni = $terkunci->berlaku_mulai->toDateString() === $this->waktuSekolah->hariIni();

            if ($dariHariIni && ! $this->jamPelajaran->hariIniBolehBerubahMenjadi($this->hariIniJika($terkunci->hari, $sebelumnya?->polaJam))) {
                throw PelanggaranAturanAkademik::hariIniSudahBerjalan();
            }

            $this->catat($pelaku, $terkunci, AksiAkademik::JamPelajaranDibatalkan, [], ['pola' => self::namaPola($terkunci->polaJam)]);
            $terkunci->delete();
        });
    }

    /**
     * What today would be if $polaJam became the weekly pattern of $hari
     * from today. Only today's day of the week is touched, and only when the
     * weekly schedule is today's source (no holiday, no special period);
     * otherwise today stays as it is.
     */
    private function hariIniJika(Hari $hari, ?PolaJam $polaJam): HariPelajaran
    {
        $hariIni = $this->jamPelajaran->hariIni();

        if (Hari::dari($hariIni->tanggal) !== $hari || $hariIni->sumber === SumberJamPelajaran::Libur || $hariIni->sumber === SumberJamPelajaran::PeriodeKhusus) {
            return $hariIni;
        }

        return $this->jamPelajaran->hariIniDengan($polaJam, SumberJamPelajaran::Mingguan, $polaJam?->nama);
    }

    /**
     * @param  array<string, string>  $baru
     * @param  array<string, string>  $lama
     */
    private function catat(User $pelaku, PolaJamMingguan $versi, AksiAkademik $aksi, array $baru, array $lama): void
    {
        activity(AktivitasAkademik::LOG_NAME)
            ->causedBy($pelaku)
            ->performedOn($versi)
            ->event($aksi->value)
            ->withChanges(['attributes' => $baru, 'old' => $lama])
            ->log($aksi->label());
    }

    private static function namaPola(?PolaJam $polaJam): string
    {
        return $polaJam->nama ?? self::TANPA_PELAJARAN;
    }
}
