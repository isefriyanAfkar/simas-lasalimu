<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\AksiAkademik;
use App\Domains\Academic\Enums\SumberJamPelajaran;
use App\Domains\Academic\Models\HariPeriodeKhusus;
use App\Domains\Academic\Models\PeriodeKhusus;
use App\Domains\Academic\Models\PolaJam;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\WaktuSekolah;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya tempat yang menulis periode khusus (periode_khusus dan
 * hari_periode_khusus): dari tanggal_mulai sampai tanggal_selesai setiap
 * hari dalam seminggu memakai pola jamnya sendiri, atau tidak ada
 * pelajaran; sesudahnya jadwal mingguan berlaku lagi dengan sendirinya
 * (JamPelajaran::untuk).
 *
 * Aturan:
 * - nama dirapikan (spasi di tepi dibuang, spasi di dalam diringkas),
 *   paling panjang 100 karakter
 * - tanggal_mulai dan tanggal_selesai tanggal Y-m-d, selesai tidak sebelum
 *   mulai, paling lama HARI_MAKS hari
 * - ketujuh hari dipilih, masing-masing pola yang ada atau null (tanpa
 *   pelajaran): "Tidak ada pelajaran" dipilih dengan sengaja, tidak pernah
 *   terlewat
 * - periode tidak pernah bertabrakan (pemeriksaan berkunci atas semua
 *   periode); periode boleh mulai sehari sesudah periode lain selesai
 * - periode mulai paling cepat tanggalMulaiTerawal(harinya): hari ini kalau
 *   pola yang diberikannya untuk hari ini boleh mengambil alih hari ini
 *   (jam pertama hari ini, yang sekarang maupun menurut pola itu, belum
 *   dimulai), selain itu besok
 * - periode yang tanggal mulainya sebelum JamPelajaran::tanggalBerlakuTerawal
 *   (hari ini selama jam pertama hari ini belum dimulai, selain itu besok)
 *   sudah mulai: tanggal mulai dan harinya tidak pernah berubah dan periode
 *   itu tidak pernah dihapus. Namanya boleh diubah, dan tanggal selesainya
 *   boleh digeser selama tidak ada hari sebelum tanggal itu yang berganti
 *   sumber: yang lebih awal dari tanggal selesai lama dan baru tidak lebih
 *   awal dari kemarinnya. Periode yang belum mulai boleh diubah seluruhnya
 *   atau dihapus
 * - simpanan atau penghapusan yang membuat periode mulai mencakup hari ini,
 *   atau berhenti mencakupnya, mengubah pelajaran hari ini: hanya boleh
 *   selama jam pertama hari ini, yang sekarang maupun yang akan berlaku,
 *   belum dimulai (JamPelajaran::hariIniBolehBerubahMenjadi, pemeriksaan
 *   yang sama dengan jadwal mingguan), sehingga perubahan tidak pernah
 *   menulis ulang hari yang sedang berjalan
 * - simpanan ditolak di konfirmasi sampai dikirim lagi dengan konfirmasi
 *   true kalau ada peringatan (peringatan(), dipakai juga oleh form): hari
 *   dalam seminggu yang jam pelajarannya di periode itu lebih sedikit
 *   daripada yang biasa diberikan jadwal mingguan pada tanggal yang sama
 *   ("Jumat: 4 jam pelajaran, biasanya 6"), dan jam roster yang tidak punya
 *   jam selama periode itu ("Roster: Senin jam ke-5 dan ke-6 (X-A
 *   Matematika) tidak ada selama periode ini.", JadwalPelajaran::jamHilang)
 *
 * Kunci, dengan urutan ini: pola yang dipilih (baca), lalu semua periode
 * (tulis), lalu hari periode itu: arah yang sama dengan PolaJamService
 * (pola, lalu hitungan berkunci hari yang memakainya). Roster untuk
 * peringatan dibaca polos, tanpa kunci. Dicatat: nama dan tanggal oleh
 * trait LogsActivity model (log "akademik", dengan label periode disimpan
 * untuk saat periode itu dihapus); hari secara eksplisit, lama dan baru
 * sebagai "Senin: Ramadan Reguler", beserta peringatan yang dikonfirmasi, di
 * transaksi yang sama.
 */
class PeriodeKhususService
{
    public const int HARI_MAKS = 366;

    private const int ATTEMPTS = 3;

    private const string TANPA_PELAJARAN = 'Tidak ada pelajaran';

    public function __construct(private JamPelajaran $jamPelajaran, private WaktuSekolah $waktuSekolah, private JadwalPelajaran $jadwalPelajaran) {}

    /**
     * @param  array<string, mixed>  $data  nama, tanggal_mulai, tanggal_selesai, hari (1..7 => pattern id or null), konfirmasi
     *
     * @throws ValidationException
     */
    public function buat(User $pelaku, array $data): PeriodeKhusus
    {
        return DB::transaction(function () use ($pelaku, $data): PeriodeKhusus {
            $valid = $this->validasi($data, null);
            $this->pastikanHariIniBolehBerubah(null, $valid);
            $peringatan = $this->pastikanDikonfirmasi($data);

            $periode = PeriodeKhusus::query()->create([
                'nama' => $valid['nama'],
                'tanggal_mulai' => $valid['tanggal_mulai'],
                'tanggal_selesai' => $valid['tanggal_selesai'],
            ]);
            $this->tulisHari($periode, $valid['hari']);
            $this->catatHari($pelaku, $periode, [], $valid['pola'], $peringatan);

            return $periode;
        }, self::ATTEMPTS);
    }

    /**
     * @param  array<string, mixed>  $data  nama, tanggal_mulai, tanggal_selesai, hari (1..7 => pattern id or null), konfirmasi
     *
     * @throws ValidationException
     */
    public function ubah(User $pelaku, PeriodeKhusus $periode, array $data): PeriodeKhusus
    {
        return DB::transaction(function () use ($pelaku, $periode, $data): PeriodeKhusus {
            $valid = $this->validasi($data, $periode);
            $terkunci = PeriodeKhusus::query()->with('hari.polaJam')->lockForUpdate()->findOrFail($periode->getKey());
            $hariLama = $this->hariTersimpan($terkunci);

            if ($this->sudahMulai($terkunci)) {
                $this->pastikanBerjalanTetap($terkunci, $valid, $hariLama);
            }

            $this->pastikanHariIniBolehBerubah($terkunci, $valid);
            $peringatan = $this->pastikanDikonfirmasi($data);

            $terkunci->update([
                'nama' => $valid['nama'],
                'tanggal_mulai' => $valid['tanggal_mulai'],
                'tanggal_selesai' => $valid['tanggal_selesai'],
            ]);

            if ($hariLama !== $valid['hari']) {
                HariPeriodeKhusus::query()->where('periode_khusus_id', $terkunci->getKey())->delete();
                $this->tulisHari($terkunci, $valid['hari']);
                $this->catatHari($pelaku, $terkunci, self::ringkasan($terkunci->hari->mapWithKeys(fn (HariPeriodeKhusus $baris): array => [$baris->hari->value => $baris->polaJam])->all()), $valid['pola'], $peringatan);
            }

            return $periode->refresh();
        }, self::ATTEMPTS);
    }

    /**
     * Remove a period that has not started, as long as today does not change
     * under way (bolehDihapus).
     *
     * @throws PelanggaranAturanAkademik
     */
    public function hapus(User $pelaku, PeriodeKhusus $periode): void
    {
        DB::transaction(function () use ($periode): void {
            $terkunci = PeriodeKhusus::query()->lockForUpdate()->findOrFail($periode->getKey());

            if ($this->sudahMulai($terkunci)) {
                throw PelanggaranAturanAkademik::periodeKhususSudahBerlaku();
            }

            if (! $this->hariIniTetapBoleh($terkunci)) {
                throw PelanggaranAturanAkademik::hariIniSudahBerjalan();
            }

            HariPeriodeKhusus::query()->where('periode_khusus_id', $terkunci->getKey())->delete();
            $terkunci->delete();
        });
    }

    /**
     * Whether the period has started: its start is before the earliest date
     * a change may take effect (JamPelajaran::tanggalBerlakuTerawal), the
     * same "started" as the weekly schedule's. Its start and its days are
     * then fixed, and it is never deleted.
     */
    public function sudahMulai(PeriodeKhusus $periode): bool
    {
        return $periode->tanggal_mulai->toDateString() < $this->jamPelajaran->tanggalBerlakuTerawal();
    }

    /**
     * The earliest start of a period with these days (1..7 => pattern id or
     * null): today when the pattern it gives today's day of the week may
     * take over today, else tomorrow, by
     * JamPelajaran::tanggalBerlakuTerawalUntuk. validasi and the form both
     * ask here.
     *
     * @param  array<int|string, mixed>  $hari
     */
    public function tanggalMulaiTerawal(array $hari): string
    {
        $nomor = Hari::dari($this->waktuSekolah->hariIni())->value;
        $id = $hari[$nomor] ?? $hari[(string) $nomor] ?? null;

        return $this->terawalDengan(is_numeric($id) ? PolaJam::query()->with('slot')->find((int) $id) : null);
    }

    /**
     * The earliest start of a period that gives today's day of the week
     * $polaJam (null: no lessons).
     */
    private function terawalDengan(?PolaJam $polaJam): string
    {
        return $this->jamPelajaran->tanggalBerlakuTerawalUntuk($this->jamPelajaran->hariIniDengan($polaJam, SumberJamPelajaran::PeriodeKhusus, null));
    }

    /**
     * Whether hapus would accept the period now: it has not started, and
     * when it covers today, the weekly day today goes back to has not
     * started either.
     */
    public function bolehDihapus(PeriodeKhusus $periode): bool
    {
        return ! $this->sudahMulai($periode) && $this->hariIniTetapBoleh($periode);
    }

    /**
     * Deleting a period that covers today hands today to the weekly
     * schedule; allowed only while neither day has started.
     */
    private function hariIniTetapBoleh(PeriodeKhusus $periode): bool
    {
        $hariIni = $this->waktuSekolah->hariIni();

        if ($periode->tanggal_mulai->toDateString() > $hariIni || $periode->tanggal_selesai->toDateString() < $hariIni) {
            return true;
        }

        return $this->jamPelajaran->hariIniBolehBerubahMenjadi($this->jamPelajaran->hariIniMenurutMingguan());
    }

    /**
     * Simpanan yang membuat periode mulai mencakup hari ini, atau berhenti
     * mencakupnya, mengubah pelajaran hari ini; itu hanya boleh selama jam
     * pertama hari ini, yang sekarang maupun yang akan berlaku, belum
     * dimulai. Galatnya jatuh di tanggal yang memang bisa diubah untuk
     * keluar dari masalah: tanggal selesai untuk periode yang sudah mulai
     * (tanggal mulainya terkunci) atau yang selesai sebelum hari ini, selain
     * itu tanggal mulai.
     *
     * @param  array{nama: string, tanggal_mulai: string, tanggal_selesai: string, hari: array<int, int|null>, pola: array<int, PolaJam|null>}  $valid
     *
     * @throws ValidationException
     */
    private function pastikanHariIniBolehBerubah(?PeriodeKhusus $lama, array $valid): void
    {
        $hariIni = $this->waktuSekolah->hariIni();
        $lamaMencakup = $lama !== null && $lama->tanggal_mulai->toDateString() <= $hariIni && $lama->tanggal_selesai->toDateString() >= $hariIni;
        $baruMencakup = $valid['tanggal_mulai'] <= $hariIni && $valid['tanggal_selesai'] >= $hariIni;

        if (! $lamaMencakup && ! $baruMencakup) {
            return;
        }

        $hariBaru = $baruMencakup
            ? $this->jamPelajaran->hariIniDengan($valid['pola'][Hari::dari($hariIni)->value] ?? null, SumberJamPelajaran::PeriodeKhusus, $valid['nama'])
            : $this->jamPelajaran->hariIniMenurutMingguan();

        if (! $this->jamPelajaran->hariIniBolehBerubahMenjadi($hariBaru)) {
            throw ValidationException::withMessages(match (true) {
                $baruMencakup && ! $lamaMencakup && $lama !== null && $this->sudahMulai($lama) => ['tanggal_selesai' => JamPelajaran::PESAN_HARI_INI.' Pilih tanggal selesai paling lambat kemarin.'],
                $baruMencakup && ! $lamaMencakup && $valid['tanggal_selesai'] > $hariIni => ['tanggal_mulai' => JamPelajaran::PESAN_HARI_INI.' Pilih tanggal mulai besok.'],
                $baruMencakup && ! $lamaMencakup => ['tanggal_mulai' => JamPelajaran::PESAN_HARI_INI.' Pilih tanggal mulai dan tanggal selesai paling cepat besok.'],
                $baruMencakup => ['tanggal_mulai' => JamPelajaran::PESAN_HARI_INI],
                $valid['tanggal_selesai'] < $hariIni => ['tanggal_selesai' => JamPelajaran::PESAN_HARI_INI.' Pilih tanggal selesai paling cepat hari ini.'],
                default => ['tanggal_mulai' => JamPelajaran::PESAN_HARI_INI.' Pilih tanggal mulai paling lambat hari ini.'],
            });
        }
    }

    /**
     * Satu baris per hari dalam seminggu yang jam pelajarannya di periode itu
     * lebih sedikit daripada yang biasa diberikan jadwal mingguan di dalam
     * periode, mulai Senin: "Jumat: 4 jam pelajaran, biasanya 6", atau
     * "Sabtu: tidak ada pelajaran, biasanya 8". Sesudahnya satu baris per
     * hari untuk jam roster yang tidak punya jam selama periode itu: "Roster:
     * Senin jam ke-5 dan ke-6 (X-A Matematika dan X-B Bahasa Inggris) tidak
     * ada selama periode ini." Kosong selama tanggal atau harinya belum
     * lengkap dan sah.
     *
     * @param  array<string, mixed>  $data  tanggal_mulai, tanggal_selesai, hari (1..7 => pattern id or null)
     * @return list<string>
     */
    public function peringatan(array $data): array
    {
        $mulai = self::tanggal($data['tanggal_mulai'] ?? null);
        $selesai = self::tanggal($data['tanggal_selesai'] ?? null);
        $hari = $data['hari'] ?? null;

        if ($mulai === null || $selesai === null || $selesai < $mulai || CarbonImmutable::parse($mulai)->diffInDays(CarbonImmutable::parse($selesai)) >= self::HARI_MAKS || ! is_array($hari)) {
            return [];
        }

        $idPola = array_filter(array_map(fn (mixed $id): ?int => is_numeric($id) ? (int) $id : null, $hari));
        $pola = PolaJam::query()->with('slot')->whereKey($idPola)->get()->keyBy('id');

        $biasanya = [];

        foreach ($this->jamPelajaran->jumlahPelajaranMingguan($mulai, $selesai) as $tanggal => $jumlah) {
            $nomor = CarbonImmutable::parse($tanggal)->dayOfWeekIso;
            $biasanya[$nomor] = max($biasanya[$nomor] ?? 0, $jumlah);
        }

        ksort($biasanya);
        $peringatan = [];

        foreach ($biasanya as $nomor => $jumlahBiasa) {
            $id = $hari[$nomor] ?? $hari[(string) $nomor] ?? null;
            $polaPeriode = is_numeric($id) ? $pola->get((int) $id) : null;
            $jumlah = $polaPeriode === null ? 0 : JamPelajaran::jumlahPelajaran($polaPeriode);

            if ($jumlah < $jumlahBiasa) {
                $isi = $jumlah === 0 ? 'tidak ada pelajaran' : "{$jumlah} jam pelajaran";
                $peringatan[] = Hari::from($nomor)->label().": {$isi}, biasanya {$jumlahBiasa}";
            }
        }

        $jamHilang = $this->jadwalPelajaran->jamHilang($mulai, $selesai, function (string $tanggal) use ($hari, $pola): int {
            $nomor = CarbonImmutable::parse($tanggal)->dayOfWeekIso;
            $id = $hari[$nomor] ?? $hari[(string) $nomor] ?? null;
            $polaPeriode = is_numeric($id) ? $pola->get((int) $id) : null;

            return $polaPeriode === null ? 0 : JamPelajaran::jumlahPelajaran($polaPeriode);
        });

        foreach ($jamHilang as $baris) {
            $peringatan[] = "Roster: {$baris} tidak ada selama periode ini.";
        }

        return $peringatan;
    }

    /**
     * Must run inside a transaction: the chosen patterns are locked (shared),
     * then every period (for update), so two saves of overlapping periods
     * run one after the other.
     *
     * @param  array<string, mixed>  $data
     * @return array{nama: string, tanggal_mulai: string, tanggal_selesai: string, hari: array<int, int|null>, pola: array<int, PolaJam|null>}
     *
     * @throws ValidationException
     */
    private function validasi(array $data, ?PeriodeKhusus $periode): array
    {
        if (is_string($data['nama'] ?? null)) {
            $data['nama'] = trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $data['nama']));
        }

        $validator = Validator::make($data, [
            'nama' => ['required', 'string', 'max:100'],
            'tanggal_mulai' => ['bail', 'required', 'date_format:Y-m-d'],
            'tanggal_selesai' => ['bail', 'required', 'date_format:Y-m-d', 'after_or_equal:tanggal_mulai'],
            'hari' => ['required', 'array'],
        ], [
            'tanggal_selesai.after_or_equal' => 'Tanggal selesai tidak boleh sebelum tanggal mulai.',
        ], ['nama' => 'nama', 'tanggal_mulai' => 'tanggal mulai', 'tanggal_selesai' => 'tanggal selesai', 'hari' => 'pola per hari']);

        /** @var array{nama: string, tanggal_mulai: string, tanggal_selesai: string, hari: array<int|string, mixed>} $valid */
        $valid = $validator->validate();

        if (CarbonImmutable::parse($valid['tanggal_mulai'])->diffInDays(CarbonImmutable::parse($valid['tanggal_selesai'])) >= self::HARI_MAKS) {
            throw ValidationException::withMessages(['tanggal_selesai' => 'Periode paling lama '.self::HARI_MAKS.' hari.']);
        }

        [$hari, $pola] = $this->validasiHari($valid['hari']);
        $terawal = $this->terawalDengan($pola[Hari::dari($this->waktuSekolah->hariIni())->value] ?? null);
        $mulaiLama = $periode?->tanggal_mulai->toDateString();

        if ($valid['tanggal_mulai'] !== $mulaiLama && $valid['tanggal_mulai'] < $terawal && ($mulaiLama === null || $mulaiLama >= $terawal)) {
            throw ValidationException::withMessages(['tanggal_mulai' => "Periode baru berlaku paling cepat {$terawal}."]);
        }

        $this->pastikanTidakBertabrakan($valid['tanggal_mulai'], $valid['tanggal_selesai'], $periode);

        return [
            'nama' => $valid['nama'],
            'tanggal_mulai' => $valid['tanggal_mulai'],
            'tanggal_selesai' => $valid['tanggal_selesai'],
            'hari' => $hari,
            'pola' => $pola,
        ];
    }

    /**
     * @param  array<int|string, mixed>  $masukan
     * @return array{array<int, int|null>, array<int, PolaJam|null>}
     *
     * @throws ValidationException
     */
    private function validasiHari(array $masukan): array
    {
        $galat = [];
        $hari = [];

        foreach (Hari::cases() as $satu) {
            if (! array_key_exists($satu->value, $masukan) && ! array_key_exists((string) $satu->value, $masukan)) {
                $galat["hari.{$satu->value}"] = "Pilih pola jam atau Tidak ada pelajaran untuk {$satu->label()}.";

                continue;
            }

            $id = $masukan[$satu->value] ?? $masukan[(string) $satu->value] ?? null;

            if ($id !== null && $id !== '' && ! (is_int($id) || (is_string($id) && ctype_digit($id)))) {
                $galat["hari.{$satu->value}"] = 'Pola jam tidak ditemukan. Muat ulang halaman, lalu pilih lagi.';

                continue;
            }

            $hari[$satu->value] = $id === null || $id === '' ? null : (int) $id;
        }

        if ($galat !== []) {
            throw ValidationException::withMessages($galat);
        }

        $ada = PolaJam::query()->with('slot')->whereKey(array_filter($hari))->orderBy('id')->sharedLock()->get()->keyBy('id');
        $pola = [];

        foreach ($hari as $nomor => $id) {
            if ($id !== null && ! $ada->has($id)) {
                $galat["hari.{$nomor}"] = 'Pola jam tidak ditemukan. Muat ulang halaman, lalu pilih lagi.';
            }

            $pola[$nomor] = $id === null ? null : $ada->get($id);
        }

        if ($galat !== []) {
            throw ValidationException::withMessages($galat);
        }

        return [$hari, $pola];
    }

    /**
     * @throws ValidationException
     */
    private function pastikanTidakBertabrakan(string $mulai, string $selesai, ?PeriodeKhusus $periode): void
    {
        $lain = PeriodeKhusus::query()
            ->lockForUpdate()
            ->orderBy('tanggal_mulai')
            ->get()
            ->first(fn (PeriodeKhusus $satu): bool => ! $satu->is($periode)
                && $satu->tanggal_mulai->toDateString() <= $selesai
                && $satu->tanggal_selesai->toDateString() >= $mulai);

        if ($lain !== null) {
            throw ValidationException::withMessages(['tanggal_mulai' => "Bertabrakan dengan periode {$lain->nama} ({$lain->tanggal_mulai->toDateString()} s.d. {$lain->tanggal_selesai->toDateString()})."]);
        }
    }

    /**
     * A started period keeps its start and its days; its end may move only
     * where no day before the earliest date a change may take effect changes
     * source.
     *
     * @param  array{nama: string, tanggal_mulai: string, tanggal_selesai: string, hari: array<int, int|null>, pola: array<int, PolaJam|null>}  $valid
     * @param  array<int, int|null>  $hariLama
     *
     * @throws ValidationException
     */
    private function pastikanBerjalanTetap(PeriodeKhusus $periode, array $valid, array $hariLama): void
    {
        if ($valid['tanggal_mulai'] !== $periode->tanggal_mulai->toDateString()) {
            throw ValidationException::withMessages(['tanggal_mulai' => 'Periode ini sudah mulai berlaku, jadi tanggal mulainya tidak bisa diubah.']);
        }

        foreach ($valid['hari'] as $nomor => $id) {
            if (($hariLama[$nomor] ?? null) !== $id) {
                throw ValidationException::withMessages(["hari.{$nomor}" => 'Periode ini sudah mulai berlaku, jadi pola harinya tidak bisa diubah. Akhiri periode ini dan buat periode baru.']);
            }
        }

        $selesaiLama = $periode->tanggal_selesai->toDateString();
        $batas = CarbonImmutable::parse($this->jamPelajaran->tanggalBerlakuTerawal())->subDay()->toDateString();

        if ($valid['tanggal_selesai'] !== $selesaiLama && min($selesaiLama, $valid['tanggal_selesai']) < $batas) {
            throw ValidationException::withMessages(['tanggal_selesai' => "Tanggal selesai paling cepat {$batas}: hari yang sudah berjalan tidak bisa diubah."]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string> the warnings that were confirmed
     *
     * @throws ValidationException
     */
    private function pastikanDikonfirmasi(array $data): array
    {
        $peringatan = $this->peringatan($data);

        if ($peringatan !== [] && ! filter_var($data['konfirmasi'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw ValidationException::withMessages(['konfirmasi' => $peringatan]);
        }

        return $peringatan;
    }

    /**
     * @param  array<int, int|null>  $hari
     */
    private function tulisHari(PeriodeKhusus $periode, array $hari): void
    {
        foreach ($hari as $nomor => $polaJamId) {
            HariPeriodeKhusus::query()->create([
                'periode_khusus_id' => $periode->getKey(),
                'hari' => $nomor,
                'pola_jam_id' => $polaJamId,
            ]);
        }
    }

    /**
     * @return array<int, int|null>
     */
    private function hariTersimpan(PeriodeKhusus $periode): array
    {
        $hari = [];

        foreach ($periode->hari as $baris) {
            $hari[$baris->hari->value] = $baris->pola_jam_id;
        }

        ksort($hari);

        return $hari;
    }

    /**
     * @param  list<string>  $lama
     * @param  array<int, PolaJam|null>  $baru
     * @param  list<string>  $peringatan
     */
    private function catatHari(User $pelaku, PeriodeKhusus $periode, array $lama, array $baru, array $peringatan): void
    {
        $logger = activity(AktivitasAkademik::LOG_NAME)
            ->causedBy($pelaku)
            ->performedOn($periode)
            ->event(AksiAkademik::PeriodeKhususHariDiubah->value)
            ->withChanges(['attributes' => ['hari' => self::ringkasan($baru)], 'old' => ['hari' => $lama]]);

        if ($peringatan !== []) {
            $logger->withProperty('peringatan', $peringatan);
        }

        $logger->log(AksiAkademik::PeriodeKhususHariDiubah->label());
    }

    /**
     * "Senin: Ramadan Reguler", one per day from Monday.
     *
     * @param  array<int, PolaJam|null>  $pola
     * @return list<string>
     */
    private static function ringkasan(array $pola): array
    {
        ksort($pola);

        return array_map(
            fn (int $nomor, ?PolaJam $satu): string => Hari::from($nomor)->label().': '.($satu->nama ?? self::TANPA_PELAJARAN),
            array_keys($pola),
            $pola,
        );
    }

    private static function tanggal(mixed $nilai): ?string
    {
        if (! is_string($nilai) || preg_match('/^\d{4}-\d{2}-\d{2}\z/', $nilai) !== 1 || ! checkdate((int) substr($nilai, 5, 2), (int) substr($nilai, 8, 2), (int) substr($nilai, 0, 4))) {
            return null;
        }

        return $nilai;
    }
}
