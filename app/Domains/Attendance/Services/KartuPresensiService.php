<?php

namespace App\Domains\Attendance\Services;

use App\Domains\Attendance\Enums\AksiPresensi;
use App\Domains\Attendance\Enums\AlasanNonaktifKartu;
use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KeunikanDatabase;
use App\Domains\Foundation\Settings\PengaturanPresensi;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Support\CauserResolver;

/**
 * The only place that writes attendance cards.
 *
 * Rules:
 * - a card belongs to one active student or one active staff member
 *   (kelompok siswa or ptk, and pemegang_id); a person may hold several
 * - an RFID card's code is the reader's reading, brought into one form by
 *   KodeKartu::normalkanRfid with the school's reader format
 *   (PengaturanPresensi::format_rfid); a QR card's code is made by the
 *   system (KodeKartu::qrBaru), whatever was sent
 * - a code is unique among active cards; the message names the holder. The
 *   code of a deactivated card may be used again
 * - a card is never deleted. nonaktifkan() keeps it with the reason (hilang,
 *   rusak, lainnya) and an optional note; ganti() does that and gives the
 *   same holder a new card of the same kind, in one transaction, so a failed
 *   replacement leaves the old card active
 * - a card that is already deactivated is not deactivated or replaced again
 *
 * Locks: only kartu_presensi rows (the active cards of the code, or the card
 * being changed). The holder's row is read without a lock and no identity
 * lock is ever taken (KunciIdentitas), so card writes never wait on imports
 * or on changes to student data. KeunikanDatabase turns a unique index
 * violation that still slips in into a field error.
 *
 * Creating a card is logged by the model's trait; deactivating and replacing
 * are logged explicitly (log "presensi") in the same transaction.
 */
class KartuPresensiService
{
    private const int ATTEMPTS = 3;

    public const string PESAN_KODE_TAK_TERBACA = 'Kode kartu tidak terbaca. Tempelkan ulang kartu ke pembaca.';

    /**
     * @var array<string, array{string, string}>
     */
    private const array INDEKS_UNIK = [
        'kartu_presensi_kode_aktif_unique' => ['kode', 'Kode ini baru saja dipakai kartu lain. Periksa daftar, lalu simpan lagi.'],
    ];

    /**
     * @param  array<string, mixed>  $data  kelompok, pemegang_id, jenis, and kode for an RFID card
     *
     * @throws ValidationException
     */
    public function tambah(User $pelaku, array $data): KartuPresensi
    {
        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): KartuPresensi => DB::transaction(
            fn (): KartuPresensi => $this->buat($pelaku, $this->validasi($data)),
            self::ATTEMPTS,
        ));
    }

    /**
     * @param  array<string, mixed>  $data  alasan, keterangan
     *
     * @throws ValidationException
     * @throws PelanggaranAturanPresensi
     */
    public function nonaktifkan(User $pelaku, KartuPresensi $kartu, array $data): KartuPresensi
    {
        $alasan = $this->validasiAlasan($data);

        return DB::transaction(function () use ($pelaku, $kartu, $alasan): KartuPresensi {
            $terkunci = $this->kunciAktif($kartu);
            $this->tutup($terkunci, $alasan);

            activity('presensi')
                ->causedBy($pelaku)
                ->performedOn($terkunci)
                ->event(AksiPresensi::KartuDinonaktifkan->value)
                ->withChanges(['attributes' => ['alasan_nonaktif' => $alasan['alasan_nonaktif']->value, 'keterangan_nonaktif' => $alasan['keterangan_nonaktif']]])
                ->withProperties(['label' => $terkunci->labelLog()])
                ->log(AksiPresensi::KartuDinonaktifkan->label());

            return $kartu->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data  alasan, keterangan, and kode for an RFID card
     *
     * @throws ValidationException
     * @throws PelanggaranAturanPresensi
     */
    public function ganti(User $pelaku, KartuPresensi $kartu, array $data): KartuPresensi
    {
        $alasan = $this->validasiAlasan($data);

        return KeunikanDatabase::jaga(self::INDEKS_UNIK, fn (): KartuPresensi => DB::transaction(function () use ($pelaku, $kartu, $data, $alasan): KartuPresensi {
            $terkunci = $this->kunciAktif($kartu);
            $this->tutup($terkunci, $alasan);

            $baru = $this->buat($pelaku, $this->validasi([
                'kelompok' => $terkunci->kelompok()->value,
                'pemegang_id' => $terkunci->siswa_id ?? $terkunci->ptk_id,
                'jenis' => $terkunci->jenis->value,
                'kode' => $data['kode'] ?? null,
            ]));

            activity('presensi')
                ->causedBy($pelaku)
                ->performedOn($terkunci)
                ->event(AksiPresensi::KartuDiganti->value)
                ->withChanges([
                    'attributes' => ['alasan_nonaktif' => $alasan['alasan_nonaktif']->value, 'kode_baru' => $baru->kodeLog()],
                    'old' => ['kode' => $terkunci->kodeLog()],
                ])
                ->withProperties(['label' => $terkunci->labelLog(), 'kartu_baru_id' => $baru->getKey()])
                ->log(AksiPresensi::KartuDiganti->label());

            return $baru;
        }, self::ATTEMPTS));
    }

    /**
     * Siswa atau PTK aktif yang cocok dengan nama, NIS, atau NIP, untuk
     * kolom pemegang: paling banyak 20, urut nama. Dengan
     * $termasukSiswaTidakAktif (form presensi manual), siswa yang sudah
     * Lulus atau Keluar ikut dicari, dengan statusnya di label, karena
     * presensi manual untuk tanggal sebelum tanggal keluarnya masih boleh
     * (PresensiGerbangService::catatManual). Kartu tetap hanya untuk yang
     * aktif.
     *
     * @return array<int, string>
     */
    public function cariPemegang(KelompokPresensi $kelompok, string $cari, bool $termasukSiswaTidakAktif = false): array
    {
        $cari = '%'.addcslashes(trim($cari), '%_\\').'%';

        if ($kelompok === KelompokPresensi::Siswa) {
            return Siswa::query()
                ->with('user')
                ->when(! $termasukSiswaTidakAktif, fn (Builder $query): Builder => $query->where('status', StatusSiswa::Aktif->value))
                ->where(fn (Builder $query): Builder => $query->where('nis', 'like', $cari)->orWhereHas('user', fn (Builder $user): Builder => $user->where('name', 'like', $cari)))
                ->orderBy(User::query()->select('name')->whereColumn('users.id', 'siswa.user_id'))
                ->orderBy('siswa.id')
                ->limit(20)
                ->get()
                ->mapWithKeys(fn (Siswa $siswa): array => [(int) $siswa->getKey() => self::labelSiswa($siswa)])
                ->all();
        }

        return Ptk::query()
            ->with('user')
            ->where('status', StatusPtk::Aktif->value)
            ->where(fn (Builder $query): Builder => $query->where('nip', 'like', $cari)->orWhereHas('user', fn (Builder $user): Builder => $user->where('name', 'like', $cari)))
            ->orderBy(User::query()->select('name')->whereColumn('users.id', 'ptk.user_id'))
            ->orderBy('ptk.id')
            ->limit(20)
            ->get()
            ->mapWithKeys(fn (Ptk $ptk): array => [(int) $ptk->getKey() => self::labelPtk($ptk)])
            ->all();
    }

    /**
     * The holder field's label for a chosen id.
     */
    public function labelPemegang(KelompokPresensi $kelompok, int $id): ?string
    {
        if ($kelompok === KelompokPresensi::Siswa) {
            $siswa = Siswa::query()->with('user')->find($id);

            return $siswa === null ? null : self::labelSiswa($siswa);
        }

        $ptk = Ptk::query()->with('user')->find($id);

        return $ptk === null ? null : self::labelPtk($ptk);
    }

    /**
     * Must run inside a transaction: the active cards of the code are
     * locked before the uniqueness check.
     *
     * @param  array{jenis: JenisKartu, kode: string, siswa_id: int|null, ptk_id: int|null}  $data
     *
     * @throws ValidationException
     */
    private function buat(User $pelaku, array $data): KartuPresensi
    {
        if ($data['jenis'] === JenisKartu::Qr) {
            do {
                $data['kode'] = KodeKartu::qrBaru();
            } while ($this->kartuAktifBerkode($data['kode']) !== null);
        } else {
            $pemilik = $this->kartuAktifBerkode($data['kode']);

            if ($pemilik !== null) {
                throw ValidationException::withMessages(['kode' => "Kode ini sudah dipakai kartu aktif milik {$pemilik->labelPemegang()}. Nonaktifkan kartu itu dulu kalau memang dipindahkan."]);
            }
        }

        return app(CauserResolver::class)->withCauser($pelaku, fn (): KartuPresensi => KartuPresensi::create($data));
    }

    private function kartuAktifBerkode(string $kode): ?KartuPresensi
    {
        return KartuPresensi::query()
            ->where('kode', $kode)
            ->whereNull('dinonaktifkan_pada')
            ->lockForUpdate()
            ->first()
            ?->load(['siswa.user', 'ptk.user']);
    }

    /**
     * @throws PelanggaranAturanPresensi
     */
    private function kunciAktif(KartuPresensi $kartu): KartuPresensi
    {
        $terkunci = KartuPresensi::query()->lockForUpdate()->findOrFail($kartu->getKey());

        if (! $terkunci->aktif()) {
            throw PelanggaranAturanPresensi::kartuSudahNonaktif();
        }

        return $terkunci->load(['siswa.user', 'ptk.user']);
    }

    /**
     * @param  array{alasan_nonaktif: AlasanNonaktifKartu, keterangan_nonaktif: string|null}  $alasan
     */
    private function tutup(KartuPresensi $kartu, array $alasan): void
    {
        $kartu->update(['dinonaktifkan_pada' => now(), ...$alasan]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{jenis: JenisKartu, kode: string, siswa_id: int|null, ptk_id: int|null}
     *
     * @throws ValidationException
     */
    private function validasi(array $data): array
    {
        $validator = Validator::make($data, [
            'kelompok' => ['bail', 'required', 'string', Rule::enum(KelompokPresensi::class)],
            'jenis' => ['bail', 'required', 'string', Rule::enum(JenisKartu::class)],
            'pemegang_id' => ['bail', 'required', 'integer'],
            'kode' => ['nullable', 'string', 'max:100'],
        ], [], ['kelompok' => 'kelompok', 'jenis' => 'jenis kartu', 'pemegang_id' => 'pemegang', 'kode' => 'kode kartu']);

        $kode = null;

        $validator->after(function ($validator) use ($data, &$kode): void {
            if ($validator->errors()->hasAny(['kelompok', 'jenis', 'pemegang_id'])) {
                return;
            }

            $kelompok = KelompokPresensi::from((string) $data['kelompok']);
            $pesan = $this->masalahPemegang($kelompok, (int) $data['pemegang_id']);

            if ($pesan !== null) {
                $validator->errors()->add('pemegang_id', $pesan);
            }

            if ($data['jenis'] === JenisKartu::Rfid->value && ! $validator->errors()->has('kode')) {
                $kode = is_string($data['kode'] ?? null) ? KodeKartu::normalkanRfid($data['kode'], app(PengaturanPresensi::class)->format_rfid) : null;

                if ($kode === null) {
                    $validator->errors()->add('kode', self::PESAN_KODE_TAK_TERBACA);
                }
            }
        });

        $validator->validate();
        $kelompok = KelompokPresensi::from((string) $data['kelompok']);

        return [
            'jenis' => JenisKartu::from((string) $data['jenis']),
            'kode' => $kode ?? '',
            'siswa_id' => $kelompok === KelompokPresensi::Siswa ? (int) $data['pemegang_id'] : null,
            'ptk_id' => $kelompok === KelompokPresensi::Ptk ? (int) $data['pemegang_id'] : null,
        ];
    }

    /**
     * Why the person cannot hold a card, or null. A plain read: no lock on
     * the student or staff row.
     */
    private function masalahPemegang(KelompokPresensi $kelompok, int $id): ?string
    {
        $pesanTidakAktif = 'Kartu hanya bisa dibuat untuk siswa atau guru/staf yang aktif. ';

        if ($kelompok === KelompokPresensi::Siswa) {
            $siswa = Siswa::query()->with('user')->find($id);

            return match (true) {
                $siswa === null => 'Siswa tidak ditemukan.',
                $siswa->status !== StatusSiswa::Aktif => $pesanTidakAktif."{$siswa->user->name} berstatus {$siswa->status->label()}.",
                default => null,
            };
        }

        $ptk = Ptk::query()->with('user')->find($id);

        return match (true) {
            $ptk === null => 'Guru/staf tidak ditemukan.',
            $ptk->status !== StatusPtk::Aktif => $pesanTidakAktif."{$ptk->nama_lengkap} berstatus {$ptk->status->label()}.",
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{alasan_nonaktif: AlasanNonaktifKartu, keterangan_nonaktif: string|null}
     *
     * @throws ValidationException
     */
    private function validasiAlasan(array $data): array
    {
        if (is_string($data['keterangan'] ?? null)) {
            $data['keterangan'] = trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $data['keterangan']));
        }

        /** @var array{alasan: string, keterangan?: string|null} $valid */
        $valid = Validator::make($data, [
            'alasan' => ['required', 'string', Rule::enum(AlasanNonaktifKartu::class)],
            'keterangan' => ['nullable', 'string', 'max:255'],
        ], [], ['alasan' => 'alasan', 'keterangan' => 'keterangan'])->validate();

        return [
            'alasan_nonaktif' => AlasanNonaktifKartu::from($valid['alasan']),
            'keterangan_nonaktif' => filled($valid['keterangan'] ?? null) ? (string) $valid['keterangan'] : null,
        ];
    }

    private static function labelSiswa(Siswa $siswa): string
    {
        return "{$siswa->user->name} (NIS {$siswa->nis})".($siswa->status === StatusSiswa::Aktif ? '' : " — {$siswa->status->label()}");
    }

    private static function labelPtk(Ptk $ptk): string
    {
        return $ptk->nama_lengkap.($ptk->nip === null ? '' : " (NIP {$ptk->nip})");
    }
}
