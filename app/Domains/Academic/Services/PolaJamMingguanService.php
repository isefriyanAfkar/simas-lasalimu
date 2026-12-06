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
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya tempat yang menulis jadwal jam pelajaran mingguan
 * (pola_jam_mingguan): pola jam mana yang berlaku pada suatu hari dalam
 * seminggu, sebagai versi bertanggal. Perubahan adalah versi baru untuk hari
 * itu, berlaku mulai tanggal yang dipilih; versi yang tanggalnya sudah tiba
 * tidak pernah diubah atau dihapus, sehingga tanggal yang sudah lewat tetap
 * memakai jam pelajaran yang berlaku saat itu (JamPelajaran::untuk).
 *
 * Aturan ubah:
 * - hari adalah hari dalam seminggu (1 Senin sampai 7 Minggu); berlaku_mulai
 *   tanggal Y-m-d, tidak sebelum tanggalBerlakuTerawal(hari, pola): hari ini
 *   kalau perubahan boleh mengenai hari ini, selain itu besok. Hanya versi
 *   untuk hari yang sama dengan hari ini yang mengubah hari ini, dan hanya
 *   kalau tidak ada libur atau periode khusus yang mencakup hari ini; itu
 *   pun hanya selama jam pertama hari ini, menurut jadwal lama maupun pola
 *   baru, belum dimulai (JamPelajaran::tanggalBerlakuTerawalUntuk, satu
 *   aturan untuk semua)
 * - pola_jam_id adalah pola yang ada, atau null untuk tanpa pelajaran
 * - menyimpan lagi untuk tanggal yang sudah punya versi hari itu mengubah
 *   versi tersebut (versi itu belum mulai, menurut aturan di atas)
 * - versi yang sama dengan versi yang digantikannya, atau dengan versi pada
 *   tanggal itu, ditolak di berlaku_mulai. Pesannya menurut keadaan: pola
 *   yang dipilih sudah berlaku (PESAN_SAMA); tanpa pelajaran pada hari yang
 *   belum punya jadwal pada tanggal tersebut (PESAN_BELUM_ADA_JADWAL); tanpa
 *   pelajaran pada hari yang memang sudah tanpa pelajaran
 *   (PESAN_SUDAH_TANPA_PELAJARAN). Hari tanpa versi dihitung tanpa pelajaran
 * - dua simpanan pertama untuk hari dan tanggal yang sama pada saat
 *   bersamaan berakhir sebagai galat isian (dicoba ulang, lalu indeks unik
 *   diubah menjadi galat isian)
 * - kalau jam roster hari itu tidak punya jam lagi dengan pola baru, dari
 *   berlaku_mulai sampai sehari sebelum versi berikutnya hari itu (atau
 *   sampai akhir semester terakhir), simpanan ditolak di konfirmasi dengan
 *   "Roster: Senin jam ke-5 dan ke-6 (X-A Matematika) tidak ada mulai
 *   2026-12-14." sampai dikirim lagi dengan konfirmasi true; peringatan()
 *   memberi baris yang sama untuk form, dan peringatan yang dikonfirmasi
 *   ikut dicatat. Roster dibaca polos lewat JadwalPelajaran::jamHilang
 *
 * batalkan menghapus versi yang belum mulai: bertanggal pada atau sesudah
 * tanggal paling awal sebuah perubahan boleh berlaku, arti "mulai" yang sama
 * dengan ubah. Versi bertanggal hari ini hanya dihapus selama pola yang
 * kembali berlaku hari ini juga belum dimulai. Versi yang sudah dihapus
 * ditolak dengan "Jadwal ini sudah dibatalkan.". Kalau pola yang kembali
 * berlaku menghilangkan jam roster, pembatalan ditolak di konfirmasi dengan
 * baris yang sama seperti ubah (peringatanBatal untuk form). Tanggal libur
 * dan periode khusus tidak dihitung di kedua peringatan.
 *
 * Kunci, dengan urutan ini: pola (kunci baca), lalu semua versi hari itu
 * (kunci tulis), urutan yang sama dengan PolaJamService (pola, lalu hitungan
 * versi dengan kunci), sehingga keduanya tidak pernah saling menunggu
 * berputar. Setiap perubahan dicatat eksplisit di transaksi yang sama,
 * dengan nama pola (lama dan baru); label versi disimpan untuk saat versi
 * itu dibatalkan.
 */
class PolaJamMingguanService
{
    public const string PESAN_SAMA = 'Pola itu sudah berlaku pada tanggal tersebut. Pilih pola lain atau tanggal lain.';

    public const string PESAN_BELUM_ADA_JADWAL = 'Hari itu belum punya jadwal pada tanggal tersebut, jadi memang tidak ada pelajaran. Pilih pola jam kalau ingin ada pelajaran.';

    public const string PESAN_SUDAH_TANPA_PELAJARAN = 'Hari itu memang sudah tidak ada pelajaran pada tanggal tersebut. Pilih pola jam atau tanggal lain.';

    private const int ATTEMPTS = 3;

    /**
     * @var array<string, array{string, string}>
     */
    private const array INDEKS_UNIK = [
        'pola_jam_mingguan_hari_berlaku_mulai_unique' => ['berlaku_mulai', 'Jadwal hari ini untuk tanggal itu baru saja disimpan dari tempat lain. Muat ulang halaman, lalu periksa lagi.'],
    ];

    private const string TANPA_PELAJARAN = 'Tidak ada pelajaran';

    public function __construct(private JamPelajaran $jamPelajaran, private WaktuSekolah $waktuSekolah, private JadwalPelajaran $jadwalPelajaran) {}

    /**
     * @param  array<string, mixed>  $data  hari, berlaku_mulai, pola_jam_id (null: tanpa pelajaran), konfirmasi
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

        $konfirmasi = filter_var($data['konfirmasi'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): PolaJamMingguan => DB::transaction(function () use ($pelaku, $valid, $hari, $berlakuMulai, $konfirmasi): PolaJamMingguan {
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

            $peringatan = $this->peringatanUntuk($hari, $berlakuMulai, $polaJam);

            if ($peringatan !== [] && ! $konfirmasi) {
                throw ValidationException::withMessages(['konfirmasi' => $peringatan]);
            }

            $lama = self::namaPola($pembanding?->polaJam);

            if ($sama !== null) {
                $sama->update(['pola_jam_id' => $polaJam?->getKey()]);
                $this->catat($pelaku, $sama, AksiAkademik::JamPelajaranDiubah, ['pola' => self::namaPola($polaJam)], ['pola' => $lama], $peringatan);

                return $sama;
            }

            $baru = PolaJamMingguan::query()->create([
                'hari' => $hari,
                'berlaku_mulai' => $berlakuMulai,
                'pola_jam_id' => $polaJam?->getKey(),
            ]);
            $this->catat($pelaku, $baru, AksiAkademik::JamPelajaranDijadwalkan, ['pola' => self::namaPola($polaJam)], ['pola' => $lama], $peringatan);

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
     * Remove a version that has not started. Kalau jam roster hilang karena
     * pola versi sebelumnya kembali berlaku (peringatanBatal), ditolak di
     * konfirmasi sampai dikirim lagi dengan $konfirmasi true; peringatan yang
     * dikonfirmasi ikut dicatat.
     *
     * @throws PelanggaranAturanAkademik
     * @throws ValidationException
     */
    public function batalkan(User $pelaku, PolaJamMingguan $versi, bool $konfirmasi = false): void
    {
        DB::transaction(function () use ($pelaku, $versi, $konfirmasi): void {
            $terkunci = PolaJamMingguan::query()->with('polaJam')->lockForUpdate()->find($versi->getKey());

            if ($terkunci === null) {
                throw PelanggaranAturanAkademik::jadwalJamPelajaranSudahDibatalkan();
            }

            if ($this->sudahMulai($terkunci)) {
                throw PelanggaranAturanAkademik::jadwalJamPelajaranSudahBerlaku();
            }

            $sebelumnya = $this->sebelumnya($terkunci);

            $dariHariIni = $terkunci->berlaku_mulai->toDateString() === $this->waktuSekolah->hariIni();

            if ($dariHariIni && ! $this->jamPelajaran->hariIniBolehBerubahMenjadi($this->hariIniJika($terkunci->hari, $sebelumnya?->polaJam))) {
                throw PelanggaranAturanAkademik::hariIniSudahBerjalan();
            }

            $peringatan = $this->peringatanUntuk($terkunci->hari, $terkunci->berlaku_mulai->toDateString(), $sebelumnya?->polaJam);

            if ($peringatan !== [] && ! $konfirmasi) {
                throw ValidationException::withMessages(['konfirmasi' => $peringatan]);
            }

            $this->catat($pelaku, $terkunci, AksiAkademik::JamPelajaranDibatalkan, [], ['pola' => self::namaPola($terkunci->polaJam)], $peringatan);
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
     * Baris peringatan untuk form, sama dengan yang ditolak ubah: jam roster
     * hari itu yang tidak punya jam lagi dengan pola baru. Kosong selama
     * isian belum lengkap dan sah.
     *
     * @param  array<string, mixed>  $data  hari, berlaku_mulai, pola_jam_id (null: tanpa pelajaran)
     * @return list<string>
     */
    public function peringatan(array $data): array
    {
        $hari = is_numeric($data['hari'] ?? null) ? Hari::tryFrom((int) $data['hari']) : null;
        $berlakuMulai = $data['berlaku_mulai'] ?? null;
        $polaJamId = $data['pola_jam_id'] ?? null;

        if ($hari === null || ! is_string($berlakuMulai) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $berlakuMulai) !== 1) {
            return [];
        }

        $polaJam = is_numeric($polaJamId) ? PolaJam::query()->with('slot')->find((int) $polaJamId) : null;

        if (is_numeric($polaJamId) && $polaJam === null) {
            return [];
        }

        return $this->peringatanUntuk($hari, $berlakuMulai, $polaJam);
    }

    /**
     * Baris peringatan untuk form batal: jam roster yang hilang kalau $versi
     * dibatalkan, yaitu kalau pola versi sebelumnya hari itu kembali berlaku
     * mulai tanggal $versi. Sama dengan yang ditolak batalkan.
     *
     * @return list<string>
     */
    public function peringatanBatal(PolaJamMingguan $versi): array
    {
        return $this->peringatanUntuk($versi->hari, $versi->berlaku_mulai->toDateString(), $this->sebelumnya($versi)?->polaJam);
    }

    /**
     * Versi hari yang sama tepat sebelum $versi, beserta polanya.
     */
    private function sebelumnya(PolaJamMingguan $versi): ?PolaJamMingguan
    {
        return PolaJamMingguan::query()
            ->with('polaJam')
            ->where('hari', $versi->hari->value)
            ->whereDate('berlaku_mulai', '<', $versi->berlaku_mulai->toDateString())
            ->orderByDesc('berlaku_mulai')
            ->first();
    }

    /**
     * Jam roster hari $hari yang lebih besar dari jumlah jam pelajaran
     * $polaJam, dari $berlakuMulai sampai sehari sebelum versi berikutnya
     * hari itu (tanpa versi berikutnya: sampai akhir semester terakhir).
     * Tanggal yang jamnya tidak diambil dari jadwal mingguan (libur atau
     * periode khusus) tidak dihitung, karena pola baru tidak berlaku di sana.
     *
     * @return list<string>
     */
    private function peringatanUntuk(Hari $hari, string $berlakuMulai, ?PolaJam $polaJam): array
    {
        $berikut = PolaJamMingguan::query()
            ->where('hari', $hari->value)
            ->whereDate('berlaku_mulai', '>', $berlakuMulai)
            ->orderBy('berlaku_mulai')
            ->first();
        $sampai = $berikut === null ? $this->jadwalPelajaran->akhirRoster() : CarbonImmutable::parse($berikut->berlaku_mulai->toDateString())->subDay()->toDateString();
        $jumlah = $polaJam === null ? 0 : JamPelajaran::jumlahPelajaran($polaJam);
        $bukanMingguan = $this->jamPelajaran->tanggalBukanMingguan($berlakuMulai, $sampai);

        return array_map(
            fn (string $baris): string => "Roster: {$baris} tidak ada mulai {$berlakuMulai}.",
            $this->jadwalPelajaran->jamHilang($berlakuMulai, $sampai, fn (string $tanggal): int => Hari::dari($tanggal) === $hari && ! isset($bukanMingguan[$tanggal]) ? $jumlah : PHP_INT_MAX),
        );
    }

    /**
     * @param  array<string, string>  $baru
     * @param  array<string, string>  $lama
     * @param  list<string>  $peringatan  peringatan yang dikonfirmasi
     */
    private function catat(User $pelaku, PolaJamMingguan $versi, AksiAkademik $aksi, array $baru, array $lama, array $peringatan = []): void
    {
        $logger = activity(AktivitasAkademik::LOG_NAME)
            ->causedBy($pelaku)
            ->performedOn($versi)
            ->event($aksi->value)
            ->withChanges(['attributes' => $baru, 'old' => $lama]);

        if ($peringatan !== []) {
            $logger->withProperty('peringatan', $peringatan);
        }

        $logger->log($aksi->label());
    }

    private static function namaPola(?PolaJam $polaJam): string
    {
        return $polaJam->nama ?? self::TANPA_PELAJARAN;
    }
}
