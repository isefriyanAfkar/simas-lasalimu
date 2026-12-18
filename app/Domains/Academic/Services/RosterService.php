<?php

namespace App\Domains\Academic\Services;

use App\Domains\Academic\Enums\AksiAkademik;
use App\Domains\Academic\Enums\StatusVersiRoster;
use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\EntriRoster;
use App\Domains\Academic\Models\KelompokMapelPilihan;
use App\Domains\Academic\Models\PenugasanMengajar;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\Semester;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Academic\Models\VersiRoster;
use App\Domains\Foundation\Enums\Hari;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Services\KeunikanDatabase;
use App\Domains\Foundation\Services\WaktuSekolah;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya penulis roster pelajaran (versi_roster dan entri_roster).
 * Modul lain membaca roster hanya lewat JadwalPelajaran.
 *
 * Aturan versi:
 * - draf hanya untuk semester aktif atau sesudahnya, paling banyak satu per
 *   semester (pemeriksaan berkunci dan indeks unik versi_roster_satu_draf).
 *   Draf bisa kosong atau salinan versi terbit terakhir semester itu (yang
 *   berlaku_mulai-nya paling akhir). Saat menyalin, penugasan yang sudah
 *   berakhir dialihkan ke penugasan pengganti kalau penggantinya tepat satu
 *   menurut JadwalPelajaran::penggantiTunggal (aturan yang sama dengan
 *   pembaca: rekan team teaching di versi itu bukan pengganti), dengan hari
 *   ini dari WaktuSekolah; selain itu entri disalin apa adanya. Kalau dua
 *   penugasan berakhir di jam yang sama digantikan penugasan yang sama,
 *   salinan ditolak dengan pesan (indeks entri_roster_unik_penugasan)
 * - isi hanya bisa diubah selama draf; isi versi terbit tidak pernah berubah
 * - terbitkan: berlaku_mulai di dalam semester, tidak sebelum
 *   JamPelajaran::tanggalBerlakuTerawal (aturan "hari ini" yang sama dengan
 *   jam pelajaran), dan belum dipakai versi terbit lain semester itu. Draf
 *   kosong ditolak. Pemeriksaan yang menolak, masing-masing menyebut hari dan
 *   jam ke-nya: penugasan yang berakhir sebelum berlaku_mulai, guru bentrok,
 *   rombel mendapat dua mapel berbeda pada jam yang sama, siswa bentrok, dan
 *   jam ke- yang tidak ada di jadwal mingguan pada minggu mulai berlakunya.
 *   Jumlah jam per minggu yang berbeda dari JP penugasan atau kelompok, dan
 *   jam ke- yang hilang karena jadwal mingguan sudah dijadwalkan berubah
 *   sesudah minggu pertama, adalah peringatan: ditolak dengan galat
 *   konfirmasi sampai dikirim ulang dengan konfirmasi true, lalu dicatat di
 *   log
 * - batalkan hanya versi terbit yang belum mulai (berlaku_mulai tidak
 *   sebelum tanggalBerlakuTerawal); versi itu dan isinya dihapus, roster
 *   sebelumnya tetap berlaku. Draf tidak dibatalkan tetapi dihapus
 *
 * Aturan entri: hari 1..7 dan jam ke- 1..20; sumber tepat satu, penugasan
 * mengajar atau kelompok mapel pilihan dari semester yang sama (CHECK
 * entri_roster_tepat_satu_sumber di database); penugasan yang sudah
 * berakhir tidak bisa dipakai; sumber yang sama hanya sekali per jam; isian
 * yang menambah bentrok baru di jam itu (guru, rombel, atau siswa, pesan
 * yang sama dengan terbitkan) ditolak, sedangkan bentrok lama dari salinan
 * tidak menghalangi isian lain. Blok jam (aturBlok) semuanya atau tidak
 * sama sekali. Team teaching (dua guru, rombel dan mapel sama, jam sama)
 * adalah satu pertemuan.
 *
 * Siswa bentrok dihitung tanpa query per siswa: anggota aktif semua rombel
 * yang dipakai dibaca sekali lewat RombelSiswa::siswaAktifPerRombel, anggota
 * aktif semua kelompok sekali lewat PenugasanGuru::siswaAktifPerKelompok,
 * lalu per jam dibangun peta siswa ke pertemuan di PHP. Keanggotaan dibaca
 * apa adanya sekarang (tidak bertanggal) dan tanpa kunci.
 *
 * Urutan kunci setiap penulisan: tahun ajaran (shared), semester (shared),
 * penugasan yang dipakai (shared, urut id), kelompok yang dipakai (shared,
 * urut id), versi roster semester itu (for update), lalu entri.
 * PenugasanMengajarService::hapus dan KelompokMapelPilihanService::hapus
 * mengunci penugasan atau kelompoknya lalu menghitung entri, arah yang sama,
 * jadi tidak ada siklus. Entri dibaca dulu tanpa kunci untuk mengetahui
 * sumber yang dikunci, lalu dibaca ulang sesudah versi dikunci; kalau
 * sumbernya berubah di antara keduanya, permintaan ditolak untuk diulang.
 * Tidak mengambil kunci identitas: roster bukan data identitas.
 */
class RosterService
{
    public const string STATUS_DRAF = 'Draf';

    public const string STATUS_TERJADWAL = 'Terjadwal';

    public const string STATUS_BERLAKU = 'Berlaku';

    public const string STATUS_LEWAT = 'Sudah lewat';

    /**
     * Alasan pilihanSel untuk calon yang sudah mengisi jam itu.
     */
    public const string SUDAH_ADA = 'Sudah ada di jam ini.';

    private const int ATTEMPTS = 3;

    private const int BATAS_NAMA = 5;

    private const string INDEKS_DRAF = 'versi_roster_satu_draf';

    public function __construct(
        private PeriodeAkademik $periodeAkademik,
        private JamPelajaran $jamPelajaran,
        private RombelSiswa $rombelSiswa,
        private PenugasanGuru $penugasanGuru,
        private JadwalPelajaran $jadwalPelajaran,
        private WaktuSekolah $waktuSekolah,
    ) {}

    /**
     * Draf baru untuk $semester: kosong, atau dengan $salin salinan isi versi
     * terbit terakhir semester itu.
     *
     * @throws PelanggaranAturanAkademik
     */
    public function buatDraf(User $pelaku, Semester $semester, bool $salin = false): VersiRoster
    {
        try {
            return DB::transaction(function () use ($pelaku, $semester, $salin): VersiRoster {
                $semester = $this->kunciSemesterTerbuka($semester);
                $label = AktivitasAkademik::label($semester);
                $sumber = null;
                $isi = [];

                if ($salin) {
                    $sumber = $this->versiTerbitTerakhir($semester) ?? throw PelanggaranAturanAkademik::belumAdaRosterUntukDisalin($label);
                    $isi = $this->isiSalinan($sumber);
                    $this->kunciSumber(array_column($isi, 'penugasan_mengajar_id'), array_column($isi, 'kelompok_mapel_pilihan_id'));
                }

                $versi = $this->kunciVersiSemester($semester);

                if ($versi->contains(fn (VersiRoster $satu): bool => $satu->draf())) {
                    throw PelanggaranAturanAkademik::rosterSudahPunyaDraf($label);
                }

                if ($sumber !== null) {
                    $terakhir = $versi->filter(fn (VersiRoster $satu): bool => ! $satu->draf())->sortByDesc(fn (VersiRoster $satu): string => (string) $satu->berlaku_mulai?->toDateString())->first();
                    $jumlahSumber = EntriRoster::query()->where('versi_roster_id', $sumber->getKey())->sharedLock()->count();

                    if ($terakhir?->getKey() !== $sumber->getKey() || $jumlahSumber !== count($isi)) {
                        throw PelanggaranAturanAkademik::rosterBerubahSaatDiproses();
                    }
                }

                $draf = VersiRoster::create([
                    'semester_id' => (int) $semester->getKey(),
                    'status' => StatusVersiRoster::Draf,
                    'berlaku_mulai' => null,
                    'disalin_dari_id' => $sumber?->getKey(),
                ]);

                $sekarang = now();
                EntriRoster::query()->insert(array_map(fn (array $satu): array => [...$satu, 'versi_roster_id' => (int) $draf->getKey(), 'created_at' => $sekarang, 'updated_at' => $sekarang], $isi));

                $this->catat(AksiAkademik::RosterDrafDibuat, $pelaku, $draf, [
                    'disalin_dari' => $sumber === null ? null : AktivitasAkademik::label($sumber),
                    'jumlah_jam' => count($isi),
                ]);

                return $draf->setRelation('semester', $semester);
            }, self::ATTEMPTS);
        } catch (UniqueConstraintViolationException $exception) {
            if (str_contains($exception->getMessage(), "'".self::INDEKS_DRAF."'")) {
                throw PelanggaranAturanAkademik::rosterSudahPunyaDraf(AktivitasAkademik::label($semester));
            }

            if (str_contains($exception->getMessage(), "'entri_roster_unik_penugasan'")) {
                throw PelanggaranAturanAkademik::salinanRosterGanda();
            }

            throw $exception;
        }
    }

    /**
     * Mengisi satu jam draf dengan sebuah penugasan atau kelompok. Ditolak
     * kalau isian itu menambah bentrok baru di jam itu (guru, rombel, atau
     * siswa, pesan yang sama dengan penolakan terbitkan). Bentrok lama yang
     * sudah ada di jam itu, misalnya dari salinan, tidak menghalangi.
     *
     * @throws ValidationException
     * @throws PelanggaranAturanAkademik
     */
    public function aturEntri(User $pelaku, VersiRoster $draf, Hari $hari, mixed $jamKe, PenugasanMengajar|KelompokMapelPilihan $sumber): EntriRoster
    {
        $validator = Validator::make(['jam_ke' => $jamKe], ['jam_ke' => ['required', 'integer', 'between:1,20']], [
            'jam_ke.*' => 'Jam ke- harus bilangan bulat 1 sampai 20.',
        ]);
        $validator->validate();
        $jamKe = (int) $jamKe;

        return $this->isiJam($pelaku, $draf, $hari, [$jamKe], $sumber, $jamKe)[0];
    }

    /**
     * Mengisi $jumlah jam berurutan mulai jam ke-$jamMulai dengan $sumber,
     * semuanya atau tidak sama sekali, dengan aturan yang sama seperti
     * aturEntri untuk setiap jamnya. Jam ke- dihitung dari jam pelajaran
     * saja, jadi istirahat di tengah blok dilangkahi; jam terakhir hari itu
     * dibaca dari jadwal mingguan yang berlaku pada $tanggalAcuan
     * (JamPelajaran::mingguanPada). Dicatat sekali di log ("3 sampai 5").
     *
     * @return list<EntriRoster>
     *
     * @throws ValidationException
     * @throws PelanggaranAturanAkademik
     */
    public function aturBlok(User $pelaku, VersiRoster $draf, Hari $hari, mixed $jamMulai, mixed $jumlah, PenugasanMengajar|KelompokMapelPilihan $sumber, string $tanggalAcuan): array
    {
        Validator::make(['jam_ke' => $jamMulai, 'jumlah' => $jumlah], [
            'jam_ke' => ['required', 'integer', 'between:1,20'],
            'jumlah' => ['required', 'integer', 'between:1,4'],
        ], [
            'jam_ke.*' => 'Jam ke- harus bilangan bulat 1 sampai 20.',
            'jumlah.*' => 'Jumlah jam berurutan harus 1 sampai 4.',
        ])->validate();
        $jamMulai = (int) $jamMulai;
        $jumlah = (int) $jumlah;
        $jamTerakhir = $jamMulai + $jumlah - 1;
        $tersedia = ($this->jamPelajaran->mingguanPada($tanggalAcuan)[$hari->value] ?? null)?->jumlahJamPelajaran() ?? 0;

        if ($tersedia === 0) {
            throw ValidationException::withMessages(['jam_ke' => "{$hari->label()} tidak punya jam pelajaran pada jadwal jam yang dipakai."]);
        }

        if ($jamTerakhir > $tersedia) {
            throw ValidationException::withMessages(['jam_ke' => "{$hari->label()} hanya punya {$tersedia} jam pelajaran. Blok {$jumlah} jam mulai jam ke-{$jamMulai} melewatinya."]);
        }

        return $this->isiJam($pelaku, $draf, $hari, range($jamMulai, $jamTerakhir), $sumber, $jumlah === 1 ? $jamMulai : "{$jamMulai} sampai {$jamTerakhir}");
    }

    /**
     * Calon isi satu sel draf: penugasan yang masih berjalan untuk rombel
     * $kolom, atau kelompok mapel pilihan tingkat $kolom, di semester draf
     * itu, urut label. Alasan sebuah calon adalah bentrok yang baru muncul
     * kalau calon itu ditambahkan ke jam itu (pesan yang sama dengan
     * penolakan terbitkan, tanpa awalan hari dan jam ke-); bentrok yang
     * sudah ada sebelumnya tidak dihitung. Calon yang sudah ada di jam itu
     * diberi alasan "Sudah ada di jam ini.". Dibaca tanpa kunci; aturEntri
     * memeriksanya lagi.
     *
     * @return list<PilihanSel>
     */
    public function pilihanSel(VersiRoster $draf, Hari $hari, int $jamKe, Rombel|Tingkat $kolom): array
    {
        $isi = $this->entriLengkapQuery($draf)->where('hari', $hari->value)->where('jam_ke', $jamKe)->get()->all();

        /** @var list<PenugasanMengajar|KelompokMapelPilihan> $calon */
        $calon = $kolom instanceof Rombel
            ? PenugasanMengajar::query()->with(['rombel', 'mataPelajaran', 'ptk.user'])->where('semester_id', $draf->semester_id)->where('rombel_id', $kolom->getKey())->berjalan()->get()->all()
            : KelompokMapelPilihan::query()->with(['mataPelajaran', 'ptk.user'])->where('semester_id', $draf->semester_id)->where('tingkat', $kolom->value)->get()->all();

        $kolomSumber = $kolom instanceof Rombel ? 'penugasan_mengajar_id' : 'kelompok_mapel_pilihan_id';
        $terisi = EntriRoster::query()
            ->where('versi_roster_id', $draf->getKey())
            ->whereIn($kolomSumber, array_map(fn (PenugasanMengajar|KelompokMapelPilihan $satu): int => (int) $satu->getKey(), $calon))
            ->pluck($kolomSumber)
            ->countBy()
            ->all();
        $sudahAda = array_flip(array_map(fn (EntriRoster $satu): int => (int) $satu->getAttribute($kolomSumber), $isi));

        $slot = ['awal' => $isi];

        foreach ($calon as $satu) {
            if (! array_key_exists((int) $satu->getKey(), $sudahAda)) {
                $slot["c{$satu->getKey()}"] = [...$isi, self::entriSementara($hari, $jamKe, $satu)];
            }
        }

        $galat = $this->galatPerSlot($slot);
        $pilihan = array_map(fn (PenugasanMengajar|KelompokMapelPilihan $satu): PilihanSel => new PilihanSel(
            $satu,
            $this->labelSumber($satu),
            $terisi[$satu->getKey()] ?? 0,
            (int) $satu->jp,
            array_key_exists((int) $satu->getKey(), $sudahAda) ? [self::SUDAH_ADA] : array_values(array_diff($galat["c{$satu->getKey()}"], $galat['awal'])),
        ), $calon);

        usort($pilihan, fn (PilihanSel $a, PilihanSel $b): int => strnatcmp($a->label, $b->label));

        return $pilihan;
    }

    /**
     * Penugasan yang masih berjalan dan kelompok di semester versi itu yang
     * jamnya di versi itu masih kurang dari JP-nya: penugasan dulu (urut
     * rombel, mapel, lalu guru), lalu kelompok (urut tingkat lalu nama).
     *
     * @return list<KekuranganJam>
     */
    public function belumTerjadwal(VersiRoster $versi): array
    {
        $entri = EntriRoster::query()->where('versi_roster_id', $versi->getKey())->get(['penugasan_mengajar_id', 'kelompok_mapel_pilihan_id']);
        $jamPenugasan = $entri->whereNotNull('penugasan_mengajar_id')->countBy('penugasan_mengajar_id')->all();
        $jamKelompok = $entri->whereNotNull('kelompok_mapel_pilihan_id')->countBy('kelompok_mapel_pilihan_id')->all();

        $penugasan = PenugasanMengajar::query()
            ->with(['rombel', 'mataPelajaran', 'ptk.user'])
            ->where('semester_id', $versi->semester_id)
            ->berjalan()
            ->get()
            ->sortBy(fn (PenugasanMengajar $satu): array => [$satu->rombel->tingkat->value, strlen($satu->rombel->penanda), $satu->rombel->penanda, $satu->mataPelajaran->nama, $satu->ptk->nama_lengkap]);

        $kelompok = KelompokMapelPilihan::query()
            ->with(['mataPelajaran', 'ptk.user'])
            ->where('semester_id', $versi->semester_id)
            ->orderBy('tingkat')
            ->orderBy('nama')
            ->get();

        $kurang = [];

        foreach ($penugasan as $satu) {
            $jam = $jamPenugasan[$satu->getKey()] ?? 0;

            if ($jam < $satu->jp) {
                $kurang[] = new KekuranganJam($satu->rombel->nama, $this->labelSumber($satu), $jam, (int) $satu->jp);
            }
        }

        foreach ($kelompok as $satu) {
            $jam = $jamKelompok[$satu->getKey()] ?? 0;

            if ($jam < $satu->jp) {
                $kurang[] = new KekuranganJam("Pilihan {$satu->tingkat->label()}", $this->labelSumber($satu), $jam, (int) $satu->jp);
            }
        }

        return $kurang;
    }

    /**
     * Versi roster dengan semester dan tahun ajarannya, atau null kalau
     * tidak ada. Untuk dokumen resmi (JenisDokumenRoster).
     */
    public function cariVersi(int $versiId): ?VersiRoster
    {
        return VersiRoster::query()->with('semester.tahunAjaran')->find($versiId);
    }

    /**
     * Draf $semester, atau null kalau belum ada.
     */
    public function draf(Semester $semester): ?VersiRoster
    {
        return VersiRoster::query()
            ->where('semester_id', $semester->getKey())
            ->where('status', StatusVersiRoster::Draf->value)
            ->first()
            ?->setRelation('semester', $semester);
    }

    /**
     * Kolom kisi penyusun per tingkat: rombel tahun ajaran semester itu
     * (urutan tampilan), dan apakah tingkat itu punya kelompok mapel
     * pilihan di semester itu (kolom "Pilihan").
     *
     * @return list<array{tingkat: Tingkat, rombel: list<Rombel>, pilihan: bool}>
     */
    public function kolomKisi(Semester $semester): array
    {
        $tingkatBerkelompok = array_flip(KelompokMapelPilihan::query()
            ->where('semester_id', $semester->getKey())
            ->distinct()
            ->pluck('tingkat')
            ->map(fn (Tingkat|int $tingkat): int => $tingkat instanceof Tingkat ? $tingkat->value : $tingkat)
            ->all());
        $kolom = [];

        foreach (Rombel::query()->where('tahun_ajaran_id', $semester->tahun_ajaran_id)->urutanTampilan()->get() as $rombel) {
            $kolom[$rombel->tingkat->value] ??= ['tingkat' => $rombel->tingkat, 'rombel' => [], 'pilihan' => isset($tingkatBerkelompok[$rombel->tingkat->value])];
            $kolom[$rombel->tingkat->value]['rombel'][] = $rombel;
        }

        return array_values($kolom);
    }

    /**
     * Sel kisi yang terlibat bentrok di sebuah versi (misalnya dari
     * salinan), dengan alasannya: pesan yang sama dengan galat terbit tanpa
     * awalan hari dan jam ke-. Sebuah kolom (rombel, atau kolom Pilihan
     * tingkat) terlibat kalau bentrok itu hilang saat isinya di jam itu
     * diabaikan. Isi versi diterima dari JadwalPelajaran::versi yang sudah
     * dibaca layar, jadi tidak dibaca ulang.
     *
     * @return array<string, list<string>> kunciSel => alasan
     */
    public function bentrokSel(RosterMingguan $roster): array
    {
        $perJam = [];

        foreach ($roster->semua() as $satu) {
            $perJam["{$satu->hari->value}-{$satu->jam_ke}"][] = $satu;
        }

        $galat = $this->galatPerSlot($perJam);
        $tanpaKolom = [];
        $kolomSlot = [];

        foreach ($perJam as $kunci => $daftar) {
            if ($galat[$kunci] === []) {
                continue;
            }

            foreach ($daftar as $satu) {
                $kolomSlot[$kunci][self::kunciKolom($satu)] = $satu;
            }

            foreach (array_keys($kolomSlot[$kunci]) as $kolom) {
                $tanpaKolom["{$kunci}|{$kolom}"] = array_values(array_filter($daftar, fn (EntriRoster $satu): bool => self::kunciKolom($satu) !== $kolom));
            }
        }

        $galatTanpaKolom = $this->galatPerSlot($tanpaKolom);
        $hasil = [];

        foreach (array_keys($tanpaKolom) as $varian) {
            [$kunci, $kolom] = explode('|', $varian);
            $hilang = array_values(array_diff($galat[$kunci], $galatTanpaKolom[$varian]));

            if ($hilang !== []) {
                $hasil["{$kunci}-{$kolom}"] = $hilang;
            }
        }

        return $hasil;
    }

    /**
     * Kolom kisi sebuah entri: "r5" untuk pelajaran rombel id 5, "t10" untuk
     * kelompok tingkat X.
     */
    private static function kunciKolom(EntriRoster $entri): string
    {
        $penugasan = $entri->penugasanMengajar;

        return $penugasan !== null ? "r{$penugasan->rombel_id}" : 't'.$entri->kelompokMapelPilihan?->tingkat->value;
    }

    /**
     * Kunci sel kisi: "1-3-r5" (Senin jam ke-3 rombel id 5) atau "1-3-t10"
     * (Senin jam ke-3 kolom Pilihan tingkat X).
     */
    public static function kunciSel(Hari $hari, int $jamKe, Rombel|Tingkat $kolom): string
    {
        return "{$hari->value}-{$jamKe}-".($kolom instanceof Rombel ? "r{$kolom->getKey()}" : "t{$kolom->value}");
    }

    /**
     * Mengosongkan satu jam draf. Kalau isi jam itu atau drafnya sudah
     * dihapus pengguna lain, ditolak dengan pesan untuk memuat ulang kisi.
     *
     * @throws PelanggaranAturanAkademik
     */
    public function hapusEntri(User $pelaku, EntriRoster $entri): void
    {
        DB::transaction(function () use ($pelaku, $entri): void {
            $versi = VersiRoster::query()->find($entri->versi_roster_id) ?? throw PelanggaranAturanAkademik::isiJamSudahBerubah();
            $semester = $this->kunciSemester($versi->semester_id);
            $terkunci = $this->kunciDraf($versi, $semester);
            $entriTerkunci = EntriRoster::query()->with(['penugasanMengajar', 'kelompokMapelPilihan'])->whereKey($entri->getKey())->lockForUpdate()->first() ?? throw PelanggaranAturanAkademik::isiJamSudahBerubah();
            $sumber = $entriTerkunci->penugasanMengajar ?? $entriTerkunci->kelompokMapelPilihan;

            $entriTerkunci->delete();

            $this->catat(AksiAkademik::RosterJamDikosongkan, $pelaku, $terkunci, [
                'hari' => $entriTerkunci->hari->label(),
                'jam_ke' => $entriTerkunci->jam_ke,
                'isi' => $sumber === null ? null : $this->labelSumber($sumber),
            ]);
        }, self::ATTEMPTS);
    }

    /**
     * Menerbitkan draf mulai berlaku_mulai.
     *
     * @param  array<string, mixed>  $data  berlaku_mulai (Y-m-d), konfirmasi
     *
     * @throws ValidationException galat pada berlaku_mulai, entri (pemeriksaan yang menolak), atau konfirmasi (peringatan)
     * @throws PelanggaranAturanAkademik
     */
    public function terbitkan(User $pelaku, VersiRoster $draf, array $data): VersiRoster
    {
        return KeunikanDatabase::jaga(
            ['versi_roster_satu_tanggal_terbit' => ['berlaku_mulai', 'Sudah ada roster mulai tanggal itu. Batalkan dulu atau pilih tanggal lain.']],
            fn (): VersiRoster => DB::transaction(function () use ($pelaku, $draf, $data): VersiRoster {
                $semester = $this->kunciSemester($draf->semester_id);
                $sumberAwal = $this->sumberEntri($draf, false);
                $this->kunciSumber($sumberAwal['penugasan'], $sumberAwal['kelompok']);
                $semuaVersi = $this->kunciVersiSemester($semester);
                $terkunci = $semuaVersi->firstWhere('id', $draf->getKey()) ?? throw PelanggaranAturanAkademik::rosterBerubahSaatDiproses();

                if (! $terkunci->draf()) {
                    throw PelanggaranAturanAkademik::rosterTerbitTidakBerubah();
                }

                if ($this->sumberEntri($terkunci, true) !== $sumberAwal) {
                    throw PelanggaranAturanAkademik::rosterBerubahSaatDiproses();
                }

                $berlakuMulai = $this->validasiTanggal($data, $semester, $semuaVersi);
                $entri = $this->entriLengkap($terkunci);

                if ($entri->isEmpty()) {
                    throw ValidationException::withMessages(['entri' => 'Draf ini belum berisi jam pelajaran.']);
                }

                $galat = $this->galatTerbit($entri, $berlakuMulai);

                if ($galat !== []) {
                    throw ValidationException::withMessages(['entri' => $galat]);
                }

                $peringatan = [...$this->peringatanJp($entri, $semester, $berlakuMulai), ...$this->peringatanMingguan($entri, $semester, $berlakuMulai, $semuaVersi)];

                if ($peringatan !== [] && ! filter_var($data['konfirmasi'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    throw ValidationException::withMessages(['konfirmasi' => $peringatan]);
                }

                $terkunci->update(['status' => StatusVersiRoster::Terbit, 'berlaku_mulai' => $berlakuMulai]);
                $terkunci->setRelation('semester', $semester);

                $logger = activity(AktivitasAkademik::LOG_NAME)
                    ->causedBy($pelaku)
                    ->performedOn($terkunci)
                    ->event(AksiAkademik::RosterDiterbitkan->value)
                    ->withChanges(['attributes' => ['berlaku_mulai' => $berlakuMulai, 'jumlah_jam' => $entri->count()]]);

                if ($peringatan !== []) {
                    $logger->withProperty('peringatan', $peringatan);
                }

                $logger->log(AksiAkademik::RosterDiterbitkan->label());

                return $draf->refresh();
            }, self::ATTEMPTS),
        );
    }

    /**
     * Membatalkan versi terbit yang belum mulai berlaku: versi dan isinya
     * dihapus, roster sebelumnya tetap berlaku.
     *
     * @throws PelanggaranAturanAkademik
     */
    public function batalkan(User $pelaku, VersiRoster $versi): void
    {
        DB::transaction(function () use ($pelaku, $versi): void {
            $semester = $this->kunciSemester($versi->semester_id);
            $terkunci = $this->kunciVersiSemester($semester)->firstWhere('id', $versi->getKey()) ?? throw PelanggaranAturanAkademik::rosterBerubahSaatDiproses();

            if ($terkunci->draf() || $terkunci->berlaku_mulai === null) {
                throw PelanggaranAturanAkademik::drafRosterTidakPerluDibatalkan();
            }

            $berlakuMulai = $terkunci->berlaku_mulai->toDateString();

            if ($berlakuMulai < $this->jamPelajaran->tanggalBerlakuTerawal()) {
                throw PelanggaranAturanAkademik::rosterSudahBerlaku($berlakuMulai);
            }

            $terkunci->setRelation('semester', $semester);
            $this->catat(AksiAkademik::RosterDibatalkan, $pelaku, $terkunci, ['berlaku_mulai' => $berlakuMulai, 'jumlah_jam' => $terkunci->entri()->count()]);
            $terkunci->delete();
        }, self::ATTEMPTS);
    }

    /**
     * Menghapus draf beserta isinya.
     *
     * @throws PelanggaranAturanAkademik
     */
    public function hapusDraf(User $pelaku, VersiRoster $draf): void
    {
        DB::transaction(function () use ($pelaku, $draf): void {
            $semester = $this->kunciSemester($draf->semester_id);
            $terkunci = $this->kunciDraf($draf, $semester);

            $this->catat(AksiAkademik::RosterDrafDihapus, $pelaku, $terkunci, ['jumlah_jam' => $terkunci->entri()->count()]);
            $terkunci->delete();
        }, self::ATTEMPTS);
    }

    /**
     * Semester yang boleh dipilih di layar roster: semester aktif dan
     * sesudahnya, urut tanggal mulai. Kosong kalau belum ada semester aktif.
     *
     * @return array<int, string> id semester => "Ganjil 2026/2027"
     */
    public function opsiSemester(): array
    {
        $aktif = $this->periodeAkademik->semesterAktif();

        if ($aktif === null) {
            return [];
        }

        return Semester::query()
            ->with('tahunAjaran')
            ->where('tanggal_mulai', '>=', $aktif->tanggal_mulai->toDateString())
            ->orderBy('tanggal_mulai')
            ->get()
            ->mapWithKeys(fn (Semester $semester): array => [(int) $semester->getKey() => AktivitasAkademik::label($semester)])
            ->all();
    }

    /**
     * Keadaan setiap versi sebuah semester, urut id:
     * - Draf;
     * - Terjadwal: versi terbit yang belum mulai, yaitu berlaku_mulai tidak
     *   sebelum JamPelajaran::tanggalBerlakuTerawal (versi hari ini tetap
     *   terjadwal sampai jam pertamanya);
     * - Berlaku: versi terbit terakhir sebelum itu, selama semesternya belum
     *   selesai sebelum hari terakhir yang tidak bisa berubah lagi;
     * - Sudah lewat: sisanya.
     *
     * @return array<int, string> id versi => keadaan
     */
    public function statusVersi(Semester $semester): array
    {
        $terawal = $this->jamPelajaran->tanggalBerlakuTerawal();
        $kemarin = CarbonImmutable::parse($terawal)->subDay()->toDateString();
        $versi = VersiRoster::query()->where('semester_id', $semester->getKey())->orderBy('id')->get(['id', 'status', 'berlaku_mulai']);

        $berlaku = $semester->tanggal_selesai->toDateString() < $kemarin ? null : $versi
            ->filter(fn (VersiRoster $satu): bool => ! $satu->draf() && (string) $satu->berlaku_mulai?->toDateString() <= $kemarin)
            ->sortByDesc(fn (VersiRoster $satu): string => (string) $satu->berlaku_mulai?->toDateString())
            ->first();

        return $versi->mapWithKeys(fn (VersiRoster $satu): array => [(int) $satu->getKey() => match (true) {
            $satu->draf() => self::STATUS_DRAF,
            (string) $satu->berlaku_mulai?->toDateString() >= $terawal => self::STATUS_TERJADWAL,
            $satu->getKey() === $berlaku?->getKey() => self::STATUS_BERLAKU,
            default => self::STATUS_LEWAT,
        }])->all();
    }

    /**
     * Versi sebuah semester untuk dipilih di Lihat Jadwal, urut seperti
     * daftarVersi (tanggal mulai, draf terakhir), dengan keadaannya:
     * "Berlaku · mulai 30 Nov 2026" atau "Draf".
     *
     * @return array<int, string> id versi => label
     */
    public function opsiVersi(Semester $semester): array
    {
        $status = $this->statusVersi($semester);

        return VersiRoster::query()
            ->where('semester_id', $semester->getKey())
            ->orderByRaw('berlaku_mulai IS NULL')
            ->orderBy('berlaku_mulai')
            ->orderBy('id')
            ->get(['id', 'berlaku_mulai'])
            ->mapWithKeys(fn (VersiRoster $versi): array => [(int) $versi->getKey() => $versi->berlaku_mulai === null
                ? $status[(int) $versi->getKey()]
                : $status[(int) $versi->getKey()].' · mulai '.$versi->berlaku_mulai->locale('id')->translatedFormat('j M Y')])
            ->all();
    }

    /**
     * Versi yang ditampilkan lebih dulu di Lihat Jadwal: yang berlaku, lalu
     * yang terjadwal paling awal, lalu draf, lalu versi terakhir; null kalau
     * semester itu belum punya versi.
     */
    public function versiBawaan(Semester $semester): ?int
    {
        $status = $this->statusVersi($semester);
        $urut = array_keys($this->opsiVersi($semester));

        foreach ([self::STATUS_BERLAKU, self::STATUS_TERJADWAL, self::STATUS_DRAF] as $dicari) {
            foreach ($urut as $id) {
                if ($status[$id] === $dicari) {
                    return $id;
                }
            }
        }

        return $urut === [] ? null : $urut[array_key_last($urut)];
    }

    /**
     * Tanggal (Y-m-d) yang jadwal jam mingguannya dipakai untuk menampilkan
     * sebuah versi: hari ini untuk versi yang berlaku, tanggal terbit paling
     * awal untuk draf, dan tanggal mulainya untuk versi terbit lain.
     */
    public function tanggalAcuanVersi(VersiRoster $versi): string
    {
        $semester = $versi->semester;

        if ($versi->draf()) {
            return $this->tanggalTerbitTerawal($semester);
        }

        if (($this->statusVersi($semester)[(int) $versi->getKey()] ?? null) === self::STATUS_BERLAKU) {
            return $this->waktuSekolah->hariIni();
        }

        return (string) $versi->berlaku_mulai?->toDateString();
    }

    /**
     * Tanggal paling awal sebuah draf semester itu boleh terbit: tanggal
     * mulai semester atau JamPelajaran::tanggalBerlakuTerawal, mana yang
     * lebih akhir.
     */
    public function tanggalTerbitTerawal(Semester $semester): string
    {
        return max($semester->tanggal_mulai->toDateString(), $this->jamPelajaran->tanggalBerlakuTerawal());
    }

    /**
     * Apakah draf baru boleh dibuat untuk $semester sekarang: semester aktif
     * atau sesudahnya, dan belum punya draf. Dibaca tanpa kunci; buatDraf
     * memeriksanya lagi.
     */
    public function bisaBuatDraf(Semester $semester): bool
    {
        $aktif = $this->periodeAkademik->semesterAktif();

        if ($aktif === null || $semester->tanggal_mulai->lt($aktif->tanggal_mulai)) {
            return false;
        }

        return ! VersiRoster::query()->where('semester_id', $semester->getKey())->where('status', StatusVersiRoster::Draf->value)->exists();
    }

    /**
     * Apakah $semester punya versi terbit untuk disalin ke draf baru.
     */
    public function bisaSalin(Semester $semester): bool
    {
        return $this->versiTerbitTerakhir($semester) !== null;
    }

    /**
     * Pratinjau terbitkan untuk layar, tanpa kunci: galat yang akan menolak
     * dan peringatan JP yang akan meminta konfirmasi kalau draf diterbitkan
     * mulai $tanggal. Tanggal yang belum lengkap atau tidak sah memberi
     * pratinjau kosong; aturan tanggal diperiksa terbitkan.
     *
     * @return array{galat: list<string>, peringatan: list<string>}
     */
    public function pratinjauTerbit(VersiRoster $draf, mixed $tanggal): array
    {
        if (Validator::make(['tanggal' => $tanggal], ['tanggal' => ['required', 'date_format:Y-m-d']])->fails()) {
            return ['galat' => [], 'peringatan' => []];
        }

        /** @var string $tanggal */
        $entri = $this->entriLengkap($draf);

        if ($entri->isEmpty()) {
            return ['galat' => ['Draf ini belum berisi jam pelajaran.'], 'peringatan' => []];
        }

        return [
            'galat' => $this->galatTerbit($entri, $tanggal),
            'peringatan' => [
                ...$this->peringatanJp($entri, $draf->semester, $tanggal),
                ...$this->peringatanMingguan($entri, $draf->semester, $tanggal, VersiRoster::query()->where('semester_id', $draf->semester_id)->get()),
            ],
        ];
    }

    /**
     * Versi roster sebuah semester untuk daftar di layar, dengan jumlah jam
     * (entri_count) dan versi asal salinannya, urut tanggal berlaku; draf
     * terakhir.
     *
     * @return Builder<VersiRoster>
     */
    public function daftarVersi(Semester $semester): Builder
    {
        return VersiRoster::query()
            ->with(['semester.tahunAjaran', 'disalinDari'])
            ->withCount('entri')
            ->where('semester_id', $semester->getKey())
            ->orderByRaw('berlaku_mulai IS NULL')
            ->orderBy('berlaku_mulai')
            ->orderBy('id');
    }

    /**
     * Isi sebuah versi untuk dibaca di layar, per hari lalu per jam:
     * "Jam ke-1: X-A Matematika (Hafida); X-B Matematika (Darto)".
     *
     * @return array<string, list<string>> nama hari => baris per jam
     */
    public function isiPerHari(VersiRoster $versi): array
    {
        $perJam = [];

        foreach ($this->entriLengkap($versi) as $satu) {
            $perJam[$satu->hari->label()][$satu->jam_ke][] = $satu;
        }

        $isi = [];

        foreach ($perJam as $hari => $jam) {
            foreach ($jam as $jamKe => $daftar) {
                $label = array_map(fn (EntriRoster $satu): string => $this->labelSumber($satu->penugasanMengajar ?? $satu->kelompokMapelPilihan), $this->urutPertemuan($daftar));
                $isi[$hari][] = "Jam ke-{$jamKe}: ".implode('; ', $label);
            }
        }

        return $isi;
    }

    /**
     * Label sumber sebuah entri dalam bahasa sekolah, dengan nama mapel:
     * "X-A Matematika (Hafida)" atau "kelompok PJOK 1 (7) · Olahraga (Sari)".
     */
    public function labelSumber(PenugasanMengajar|KelompokMapelPilihan $sumber): string
    {
        return "{$this->labelPertemuan($sumber)} ({$sumber->ptk->nama_lengkap})";
    }

    /**
     * Inti aturEntri dan aturBlok: mengisi jam-jam $jamKe hari $hari dengan
     * $sumber dalam satu transaksi, lalu mencatat sekali dengan jam_ke
     * $jamDicatat. Melempar ValidationException dan PelanggaranAturanAkademik
     * seperti aturEntri.
     *
     * @param  list<int>  $jamKe
     * @return list<EntriRoster>
     */
    private function isiJam(User $pelaku, VersiRoster $draf, Hari $hari, array $jamKe, PenugasanMengajar|KelompokMapelPilihan $sumber, int|string $jamDicatat): array
    {
        $pesanKembar = 'Jam ini baru saja diisi pengguna lain. Periksa lagi, lalu ulangi.';

        return KeunikanDatabase::jaga([
            'entri_roster_unik_penugasan' => ['sumber', $pesanKembar],
            'entri_roster_unik_kelompok' => ['sumber', $pesanKembar],
        ], fn (): array => DB::transaction(function () use ($pelaku, $draf, $hari, $jamKe, $sumber, $jamDicatat): array {
            $semester = $this->kunciSemester($draf->semester_id);
            $penugasan = $sumber instanceof PenugasanMengajar ? [(int) $sumber->getKey()] : [];
            $kelompok = $sumber instanceof KelompokMapelPilihan ? [(int) $sumber->getKey()] : [];
            [$penugasanTerkunci, $kelompokTerkunci] = $this->kunciSumber($penugasan, $kelompok);
            $terkunci = $this->kunciDraf($draf, $semester);
            $sumber = $penugasanTerkunci->first() ?? $kelompokTerkunci->firstOrFail();
            $sumber->loadMissing($sumber instanceof PenugasanMengajar ? ['rombel', 'mataPelajaran', 'ptk.user'] : ['ptk.user']);
            $label = $this->labelSumber($sumber);

            if ($sumber->semester_id !== $terkunci->semester_id) {
                throw ValidationException::withMessages(['sumber' => "{$label} bukan dari semester ".AktivitasAkademik::label($semester).'.']);
            }

            if ($sumber instanceof PenugasanMengajar && $sumber->sudahBerakhir()) {
                throw ValidationException::withMessages(['sumber' => "Penugasan {$label} sudah berakhir pada {$sumber->tanggal_selesai?->toDateString()}."]);
            }

            $kolom = $sumber instanceof PenugasanMengajar ? 'penugasan_mengajar_id' : 'kelompok_mapel_pilihan_id';
            $isi = $this->entriLengkapQuery($terkunci)->where('hari', $hari->value)->whereIn('jam_ke', $jamKe)->sharedLock()->get();

            foreach ($jamKe as $satuJam) {
                if ($isi->contains(fn (EntriRoster $satu): bool => (int) $satu->jam_ke === $satuJam && (int) $satu->getAttribute($kolom) === (int) $sumber->getKey())) {
                    throw ValidationException::withMessages(['sumber' => "{$hari->label()} jam ke-{$satuJam} sudah berisi {$label}."]);
                }
            }

            $slot = [];

            foreach ($jamKe as $satuJam) {
                $lama = $isi->where('jam_ke', $satuJam)->values()->all();
                $slot["a{$satuJam}"] = $lama;
                $slot["b{$satuJam}"] = [...$lama, self::entriSementara($hari, $satuJam, $sumber)];
            }

            $galatSlot = $this->galatPerSlot($slot);
            $galat = [];

            foreach ($jamKe as $satuJam) {
                foreach (array_diff($galatSlot["b{$satuJam}"], $galatSlot["a{$satuJam}"]) as $pesan) {
                    $galat[] = "{$hari->label()} jam ke-{$satuJam}: {$pesan}";
                }
            }

            if ($galat !== []) {
                throw ValidationException::withMessages(['sumber' => $galat]);
            }

            $entri = array_map(fn (int $satuJam): EntriRoster => EntriRoster::create([
                'versi_roster_id' => (int) $terkunci->getKey(),
                'hari' => $hari,
                'jam_ke' => $satuJam,
                $kolom => (int) $sumber->getKey(),
            ]), $jamKe);

            $this->catat(AksiAkademik::RosterJamDiisi, $pelaku, $terkunci, ['hari' => $hari->label(), 'jam_ke' => $jamDicatat, 'isi' => $label]);

            return $entri;
        }, self::ATTEMPTS));
    }

    /**
     * Entri yang belum disimpan untuk menguji bentrok sebuah calon isi.
     */
    private static function entriSementara(Hari $hari, int $jamKe, PenugasanMengajar|KelompokMapelPilihan $sumber): EntriRoster
    {
        $entri = new EntriRoster;
        $entri->forceFill([
            'hari' => $hari,
            'jam_ke' => $jamKe,
            'penugasan_mengajar_id' => $sumber instanceof PenugasanMengajar ? (int) $sumber->getKey() : null,
            'kelompok_mapel_pilihan_id' => $sumber instanceof KelompokMapelPilihan ? (int) $sumber->getKey() : null,
        ]);
        $entri->setRelation('penugasanMengajar', $sumber instanceof PenugasanMengajar ? $sumber : null);
        $entri->setRelation('kelompokMapelPilihan', $sumber instanceof KelompokMapelPilihan ? $sumber : null);

        return $entri;
    }

    /**
     * "X-A Matematika" atau "kelompok PJOK 1 (7) · Olahraga"
     * (JadwalPelajaran::labelKelompokBernama), tanpa nama guru.
     */
    private function labelPertemuan(PenugasanMengajar|KelompokMapelPilihan $sumber): string
    {
        return $sumber instanceof PenugasanMengajar
            ? "{$sumber->rombel->nama} {$sumber->mataPelajaran->nama}"
            : 'kelompok '.JadwalPelajaran::labelKelompokBernama($sumber);
    }

    /**
     * Isi salinan dari $sumber, sebagai baris siap simpan. Penugasan yang
     * sudah berakhir sebelum hari ini (WaktuSekolah) dialihkan ke penggantinya
     * menurut JadwalPelajaran::penggantiTunggal. Calon pengganti dibaca dalam
     * satu query.
     *
     * @return list<array{hari: int, jam_ke: int, penugasan_mengajar_id: int|null, kelompok_mapel_pilihan_id: int|null}>
     */
    private function isiSalinan(VersiRoster $sumber): array
    {
        $entri = EntriRoster::query()->with('penugasanMengajar')->where('versi_roster_id', $sumber->getKey())->orderBy('hari')->orderBy('jam_ke')->orderBy('id')->get();
        $hariIni = $this->waktuSekolah->hariIni();
        $calon = $this->jadwalPelajaran->calonPengganti($entri, $hariIni);
        $dipakaiVersi = array_flip($entri->pluck('penugasan_mengajar_id')->filter()->map(fn (mixed $id): int => (int) $id)->all());
        $pengganti = [];

        foreach ($entri as $satu) {
            $penugasan = $satu->penugasanMengajar;

            if ($penugasan?->tanggal_selesai === null || $penugasan->tanggal_selesai->toDateString() >= $hariIni || array_key_exists((int) $penugasan->getKey(), $pengganti)) {
                continue;
            }

            $pengganti[(int) $penugasan->getKey()] = (int) (JadwalPelajaran::penggantiTunggal($penugasan, $calon, $dipakaiVersi, $hariIni) ?? $penugasan)->getKey();
        }

        return $entri->map(fn (EntriRoster $satu): array => [
            'hari' => $satu->hari->value,
            'jam_ke' => $satu->jam_ke,
            'penugasan_mengajar_id' => $satu->penugasan_mengajar_id === null ? null : ($pengganti[$satu->penugasan_mengajar_id] ?? $satu->penugasan_mengajar_id),
            'kelompok_mapel_pilihan_id' => $satu->kelompok_mapel_pilihan_id,
        ])->values()->all();
    }

    private function versiTerbitTerakhir(Semester $semester): ?VersiRoster
    {
        return VersiRoster::query()
            ->where('semester_id', $semester->getKey())
            ->where('status', StatusVersiRoster::Terbit->value)
            ->orderByDesc('berlaku_mulai')
            ->first();
    }

    /**
     * Id penugasan dan kelompok yang dipakai entri sebuah versi, urut id.
     * Dengan $kunci dibaca berkunci (sesudah versinya dikunci).
     *
     * @return array{penugasan: list<int>, kelompok: list<int>}
     */
    private function sumberEntri(VersiRoster $versi, bool $kunci): array
    {
        $entri = EntriRoster::query()
            ->where('versi_roster_id', $versi->getKey())
            ->when($kunci, fn ($query) => $query->sharedLock())
            ->get(['penugasan_mengajar_id', 'kelompok_mapel_pilihan_id']);

        $urut = function (string $kolom) use ($entri): array {
            $id = $entri->pluck($kolom)->filter()->map(fn (mixed $satu): int => (int) $satu)->unique()->sort()->values()->all();

            return $id;
        };

        return ['penugasan' => $urut('penugasan_mengajar_id'), 'kelompok' => $urut('kelompok_mapel_pilihan_id')];
    }

    /**
     * Mengunci penugasan lalu kelompok yang dipakai (shared, urut id).
     *
     * @param  array<int|null>  $penugasanId
     * @param  array<int|null>  $kelompokId
     * @return array{EloquentCollection<int, PenugasanMengajar>, EloquentCollection<int, KelompokMapelPilihan>}
     */
    private function kunciSumber(array $penugasanId, array $kelompokId): array
    {
        $penugasanId = array_values(array_unique(array_filter($penugasanId, fn (?int $id): bool => $id !== null)));
        $kelompokId = array_values(array_unique(array_filter($kelompokId, fn (?int $id): bool => $id !== null)));

        $penugasan = $penugasanId === [] ? new EloquentCollection : PenugasanMengajar::query()->whereKey($penugasanId)->orderBy('id')->sharedLock()->get();
        $kelompok = $kelompokId === [] ? new EloquentCollection : KelompokMapelPilihan::query()->whereKey($kelompokId)->orderBy('id')->sharedLock()->get();

        return [$penugasan, $kelompok];
    }

    /**
     * Tahun ajaran semester itu (shared), lalu semesternya (shared), seperti
     * PenugasanMengajarService.
     */
    private function kunciSemester(int $semesterId): Semester
    {
        $tahunAjaranId = Semester::query()->whereKey($semesterId)->value('tahun_ajaran_id');
        TahunAjaran::query()->whereKey($tahunAjaranId)->sharedLock()->first(['id']);

        return Semester::query()->with('tahunAjaran')->whereKey($semesterId)->sharedLock()->firstOrFail();
    }

    /**
     * @throws PelanggaranAturanAkademik
     */
    private function kunciSemesterTerbuka(Semester $semester): Semester
    {
        $aktif = $this->periodeAkademik->semesterAktif() ?? throw PelanggaranAturanAkademik::belumAdaSemesterAktif();
        $terkunci = $this->kunciSemester((int) $semester->getKey());

        if ($terkunci->tanggal_mulai->lt($aktif->tanggal_mulai)) {
            throw PelanggaranAturanAkademik::semesterRosterSudahLewat(AktivitasAkademik::label($terkunci));
        }

        return $terkunci;
    }

    /**
     * Semua versi semester itu (for update, urut id): menjaga satu draf dan
     * tanggal terbit yang berbeda-beda.
     *
     * @return EloquentCollection<int, VersiRoster>
     */
    private function kunciVersiSemester(Semester $semester): EloquentCollection
    {
        return VersiRoster::query()->where('semester_id', $semester->getKey())->orderBy('id')->lockForUpdate()->get();
    }

    /**
     * @throws PelanggaranAturanAkademik
     */
    private function kunciDraf(VersiRoster $draf, Semester $semester): VersiRoster
    {
        $terkunci = $this->kunciVersiSemester($semester)->firstWhere('id', $draf->getKey()) ?? throw PelanggaranAturanAkademik::rosterBerubahSaatDiproses();

        if (! $terkunci->draf()) {
            throw PelanggaranAturanAkademik::rosterTerbitTidakBerubah();
        }

        return $terkunci->setRelation('semester', $semester);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  EloquentCollection<int, VersiRoster>  $semuaVersi
     *
     * @throws ValidationException
     */
    private function validasiTanggal(array $data, Semester $semester, EloquentCollection $semuaVersi): string
    {
        /** @var array{berlaku_mulai: string} $valid */
        $valid = Validator::make($data, ['berlaku_mulai' => ['required', 'date_format:Y-m-d']], [], ['berlaku_mulai' => 'tanggal berlaku'])->validate();
        $tanggal = $valid['berlaku_mulai'];
        $mulai = $semester->tanggal_mulai->toDateString();
        $selesai = $semester->tanggal_selesai->toDateString();
        $terawal = $this->jamPelajaran->tanggalBerlakuTerawal();

        $galat = match (true) {
            $tanggal < $mulai || $tanggal > $selesai => "Tanggal berlaku harus di dalam semester ({$mulai} sampai {$selesai}).",
            $tanggal < $terawal => "Roster baru berlaku paling cepat {$terawal}.",
            $semuaVersi->contains(fn (VersiRoster $satu): bool => ! $satu->draf() && $satu->berlaku_mulai?->toDateString() === $tanggal) => "Sudah ada roster mulai {$tanggal}. Batalkan dulu atau pilih tanggal lain.",
            default => null,
        };

        if ($galat !== null) {
            throw ValidationException::withMessages(['berlaku_mulai' => $galat]);
        }

        return $tanggal;
    }

    /**
     * Entri sebuah versi beserta sumber, rombel, mapel, dan gurunya, urut
     * hari dan jam ke-.
     *
     * @return EloquentCollection<int, EntriRoster>
     */
    private function entriLengkap(VersiRoster $versi): EloquentCollection
    {
        return $this->entriLengkapQuery($versi)->get();
    }

    /**
     * @return Builder<EntriRoster>
     */
    private function entriLengkapQuery(VersiRoster $versi): Builder
    {
        return EntriRoster::query()
            ->with(['penugasanMengajar.rombel', 'penugasanMengajar.mataPelajaran', 'penugasanMengajar.ptk.user', 'kelompokMapelPilihan.mataPelajaran', 'kelompokMapelPilihan.ptk.user'])
            ->where('versi_roster_id', $versi->getKey())
            ->orderBy('hari')
            ->orderBy('jam_ke')
            ->orderBy('id');
    }

    /**
     * Pemeriksaan yang menolak penerbitan, urut hari dan jam ke-.
     *
     * @param  EloquentCollection<int, EntriRoster>  $entri
     * @return list<string>
     */
    private function galatTerbit(EloquentCollection $entri, string $berlakuMulai): array
    {
        $jumlahJam = [];

        foreach ($this->jamPelajaran->jumlahPelajaranMingguan($berlakuMulai, CarbonImmutable::parse($berlakuMulai)->addDays(6)->toDateString()) as $tanggal => $jumlah) {
            $jumlahJam[Hari::dari($tanggal)->value] = $jumlah;
        }

        $perJam = [];

        foreach ($entri as $satu) {
            $perJam["{$satu->hari->value}-{$satu->jam_ke}"][] = $satu;
        }

        $bentrok = $this->galatPerSlot($perJam);
        $galat = [];

        foreach ($perJam as $kunci => $daftar) {
            $hari = $daftar[0]->hari;
            $jamKe = $daftar[0]->jam_ke;
            $awalan = "{$hari->label()} jam ke-{$jamKe}";

            foreach ($daftar as $satu) {
                $penugasan = $satu->penugasanMengajar;

                if ($penugasan?->tanggal_selesai !== null && $penugasan->tanggal_selesai->toDateString() < $berlakuMulai) {
                    $galat[] = "{$awalan}: penugasan {$this->labelSumber($penugasan)} sudah berakhir pada {$penugasan->tanggal_selesai->toDateString()}.";
                }
            }

            foreach ($bentrok[$kunci] as $pesan) {
                $galat[] = "{$awalan}: {$pesan}";
            }

            $tersedia = $jumlahJam[$hari->value] ?? 0;

            if ($jamKe > $tersedia) {
                $galat[] = $tersedia === 0
                    ? "{$awalan}: hari {$hari->label()} tidak punya jam pelajaran."
                    : "{$awalan}: hari {$hari->label()} hanya punya {$tersedia} jam pelajaran.";
            }
        }

        return $galat;
    }

    /**
     * Bentrok guru, rombel, lalu siswa untuk setiap kelompok entri satu jam,
     * tanpa awalan hari dan jam ke-. Dipakai galatTerbit (satu kelompok per
     * jam), pilihanSel, dan isiJam (keadaan jam sebelum dan sesudah sebuah
     * calon ditambahkan). Anggota rombel dan kelompok serta nama siswa yang
     * bentrok dibaca sekali untuk semua kelompok.
     *
     * @template TKunci of array-key
     *
     * @param  array<TKunci, list<EntriRoster>>  $slot
     * @return array<TKunci, list<string>>
     */
    private function galatPerSlot(array $slot): array
    {
        $rombelId = [];
        $kelompokId = [];

        foreach ($slot as $daftar) {
            foreach ($daftar as $satu) {
                if ($satu->penugasanMengajar !== null) {
                    $rombelId[(int) $satu->penugasanMengajar->rombel_id] = true;
                } elseif ($satu->kelompokMapelPilihan !== null) {
                    $kelompokId[(int) $satu->kelompokMapelPilihan->getKey()] = true;
                }
            }
        }

        $pesertaRombel = $this->rombelSiswa->siswaAktifPerRombel(array_keys($rombelId));
        $pesertaKelompok = $this->penugasanGuru->siswaAktifPerKelompok(array_keys($kelompokId));
        $bentrok = [];

        foreach ($slot as $daftar) {
            foreach (array_keys($this->siswaBentrok($daftar, $pesertaRombel, $pesertaKelompok)) as $siswaId) {
                $bentrok[$siswaId] = true;
            }
        }

        $nama = $bentrok === [] ? [] : Siswa::query()->with('user')->whereKey(array_keys($bentrok))->get()
            ->mapWithKeys(fn (Siswa $siswa): array => [(int) $siswa->getKey() => $siswa->user->name])->all();

        $galat = [];

        foreach ($slot as $kunci => $daftar) {
            $galat[$kunci] = [
                ...$this->guruBentrok($daftar),
                ...$this->rombelBentrok($daftar),
                ...$this->pesanSiswaBentrok($daftar, $pesertaRombel, $pesertaKelompok, $nama),
            ];
        }

        return $galat;
    }

    /**
     * @param  list<EntriRoster>  $daftar
     * @return list<string>
     */
    private function guruBentrok(array $daftar): array
    {
        $perGuru = [];

        foreach ($this->urutPertemuan($daftar) as $satu) {
            $sumber = $satu->penugasanMengajar ?? $satu->kelompokMapelPilihan;

            if ($sumber !== null) {
                $perGuru[$sumber->ptk_id][] = $sumber;
            }
        }

        $galat = [];

        foreach ($perGuru as $sumber) {
            if (count($sumber) > 1) {
                $galat[] = "{$sumber[0]->ptk->nama_lengkap} mengajar ".self::gabung(array_map(fn (PenugasanMengajar|KelompokMapelPilihan $satu): string => $this->labelPertemuan($satu), $sumber)).' sekaligus.';
            }
        }

        return $galat;
    }

    /**
     * Rombel yang mendapat mapel berbeda pada jam yang sama. Team teaching
     * (mapel sama) bukan bentrok.
     *
     * @param  list<EntriRoster>  $daftar
     * @return list<string>
     */
    private function rombelBentrok(array $daftar): array
    {
        $perRombel = [];

        foreach ($this->urutPertemuan($daftar) as $satu) {
            $penugasan = $satu->penugasanMengajar;

            if ($penugasan !== null) {
                $perRombel[$penugasan->rombel_id]['nama'] = $penugasan->rombel->nama;
                $perRombel[$penugasan->rombel_id]['mapel'][$penugasan->mataPelajaran->nama] = true;
            }
        }

        $galat = [];

        foreach ($perRombel as $rombel) {
            $mapel = array_keys($rombel['mapel']);

            if (count($mapel) > 1) {
                $jumlah = count($mapel) === 2 ? 'dua' : (string) count($mapel);
                $galat[] = "{$rombel['nama']} mendapat {$jumlah} pelajaran sekaligus, ".self::gabung($mapel).'.';
            }
        }

        return $galat;
    }

    /**
     * Pertemuan dalam satu jam: entri penugasan dengan rombel dan mapel yang
     * sama adalah satu pertemuan (team teaching); setiap kelompok satu
     * pertemuan. Kunci pertemuan => [label, daftar siswa_id].
     *
     * @param  list<EntriRoster>  $daftar
     * @param  array<int, list<int>>  $pesertaRombel
     * @param  array<int, list<int>>  $pesertaKelompok
     * @return array<string, array{string, list<int>}>
     */
    private function pertemuan(array $daftar, array $pesertaRombel, array $pesertaKelompok): array
    {
        $pertemuan = [];

        foreach ($this->urutPertemuan($daftar) as $satu) {
            $penugasan = $satu->penugasanMengajar;
            $kelompok = $satu->kelompokMapelPilihan;

            if ($penugasan !== null) {
                $pertemuan["r{$penugasan->rombel_id}-{$penugasan->mata_pelajaran_id}"] = [$this->labelPertemuan($penugasan), $pesertaRombel[$penugasan->rombel_id] ?? []];
            } elseif ($kelompok !== null) {
                $pertemuan["k{$kelompok->getKey()}"] = [$this->labelPertemuan($kelompok), $pesertaKelompok[(int) $kelompok->getKey()] ?? []];
            }
        }

        return $pertemuan;
    }

    /**
     * Siswa yang ada di lebih dari satu pertemuan pada satu jam, dengan
     * paling sedikit satu pertemuan kelompok. Dua pertemuan rombel berarti
     * rombel yang sama, dan itu sudah dilaporkan rombelBentrok.
     *
     * @param  list<EntriRoster>  $daftar
     * @param  array<int, list<int>>  $pesertaRombel
     * @param  array<int, list<int>>  $pesertaKelompok
     * @return array<int, list<string>> siswa_id => kunci pertemuannya
     */
    private function siswaBentrok(array $daftar, array $pesertaRombel, array $pesertaKelompok): array
    {
        $perSiswa = [];

        foreach ($this->pertemuan($daftar, $pesertaRombel, $pesertaKelompok) as $kunci => [, $siswa]) {
            foreach ($siswa as $siswaId) {
                $perSiswa[$siswaId][] = $kunci;
            }
        }

        return array_filter($perSiswa, fn (array $kunci): bool => count($kunci) > 1 && array_filter($kunci, fn (string $satu): bool => str_starts_with($satu, 'k')) !== []);
    }

    /**
     * @param  list<EntriRoster>  $daftar
     * @param  array<int, list<int>>  $pesertaRombel
     * @param  array<int, list<int>>  $pesertaKelompok
     * @param  array<int, string>  $nama
     * @return list<string>
     */
    private function pesanSiswaBentrok(array $daftar, array $pesertaRombel, array $pesertaKelompok, array $nama): array
    {
        $pertemuan = $this->pertemuan($daftar, $pesertaRombel, $pesertaKelompok);
        $perGabungan = [];

        foreach ($this->siswaBentrok($daftar, $pesertaRombel, $pesertaKelompok) as $siswaId => $kunci) {
            $perGabungan[implode('|', $kunci)][] = $nama[$siswaId] ?? (string) $siswaId;
        }

        $galat = [];

        foreach ($perGabungan as $kunci => $daftarNama) {
            sort($daftarNama);
            $label = array_map(fn (string $satu): string => $pertemuan[$satu][0], explode('|', $kunci));
            $disebut = array_slice($daftarNama, 0, self::BATAS_NAMA);
            $sisa = count($daftarNama) - count($disebut);

            if ($sisa > 0) {
                $disebut[] = "dan {$sisa} lainnya";
            }

            $galat[] = count($daftarNama).' siswa ada di '.self::gabung($label).' sekaligus ('.implode(', ', $disebut).').';
        }

        return $galat;
    }

    /**
     * Jumlah jam per minggu yang berbeda dari JP: setiap penugasan yang
     * berjalan pada $berlakuMulai dan setiap kelompok semester itu.
     *
     * @param  EloquentCollection<int, EntriRoster>  $entri
     * @return list<string>
     */
    private function peringatanJp(EloquentCollection $entri, Semester $semester, string $berlakuMulai): array
    {
        $jamPenugasan = $entri->whereNotNull('penugasan_mengajar_id')->countBy('penugasan_mengajar_id')->all();
        $jamKelompok = $entri->whereNotNull('kelompok_mapel_pilihan_id')->countBy('kelompok_mapel_pilihan_id')->all();

        $penugasan = PenugasanMengajar::query()
            ->with(['rombel', 'mataPelajaran', 'ptk.user'])
            ->where('semester_id', $semester->getKey())
            ->berjalan($berlakuMulai)
            ->get()
            ->sortBy(fn (PenugasanMengajar $satu): array => [$satu->rombel->tingkat->value, strlen($satu->rombel->penanda), $satu->rombel->penanda, $satu->mataPelajaran->nama, $satu->ptk->nama_lengkap]);

        $kelompok = KelompokMapelPilihan::query()
            ->with(['mataPelajaran', 'ptk.user'])
            ->where('semester_id', $semester->getKey())
            ->orderBy('nama')
            ->get();

        $peringatan = [];

        foreach ([...$penugasan->all(), ...$kelompok->all()] as $sumber) {
            $jam = $sumber instanceof PenugasanMengajar ? ($jamPenugasan[$sumber->getKey()] ?? 0) : ($jamKelompok[$sumber->getKey()] ?? 0);

            if ($jam === $sumber->jp) {
                continue;
            }

            $peringatan[] = $jam === 0
                ? "{$this->labelSumber($sumber)}: belum ada di roster, JP {$sumber->jp}."
                : "{$this->labelSumber($sumber)}: {$jam} jam di roster, JP {$sumber->jp}.";
        }

        return $peringatan;
    }

    /**
     * Jam roster yang hilang karena jadwal mingguan sudah dijadwalkan berubah
     * sesudah minggu pertama (minggu pertama diperiksa galatTerbit), dari
     * minggu kedua sampai sehari sebelum versi terbit berikutnya semester itu
     * atau akhir semester. Jumlah jam dibaca dari jadwal mingguan saja, sama
     * seperti minggu pertama. Satu baris per hari dan tanggal mulai hilang:
     * "Roster: Senin jam ke-5 dan ke-6 (X-A Matematika) tidak ada mulai
     * 2026-12-21."
     *
     * @param  EloquentCollection<int, EntriRoster>  $entri
     * @param  EloquentCollection<int, VersiRoster>  $semuaVersi
     * @return list<string>
     */
    private function peringatanMingguan(EloquentCollection $entri, Semester $semester, string $berlakuMulai, EloquentCollection $semuaVersi): array
    {
        $berikut = $semuaVersi
            ->filter(fn (VersiRoster $satu): bool => ! $satu->draf() && $satu->berlaku_mulai !== null && $satu->berlaku_mulai->toDateString() > $berlakuMulai)
            ->map(fn (VersiRoster $satu): string => $satu->berlaku_mulai->toDateString())
            ->min();
        $dari = CarbonImmutable::parse($berlakuMulai)->addDays(7)->toDateString();
        $sampai = $berikut === null ? $semester->tanggal_selesai->toDateString() : CarbonImmutable::parse($berikut)->subDay()->toDateString();

        if ($dari > $sampai) {
            return [];
        }

        $jumlahJam = $this->jamPelajaran->jumlahPelajaranMingguan($dari, $sampai);
        $hilang = [];

        foreach ($entri as $satu) {
            foreach ($jumlahJam as $tanggal => $jumlah) {
                if (Hari::dari($tanggal) === $satu->hari && $satu->jam_ke > $jumlah) {
                    $hilang[$tanggal]['jam'][$satu->jam_ke] = true;
                    $hilang[$tanggal]['label'][JadwalPelajaran::labelEntri($satu)] = true;

                    break;
                }
            }
        }

        ksort($hilang);
        $peringatan = [];

        foreach ($hilang as $tanggal => $isi) {
            $jam = array_keys($isi['jam']);
            sort($jam);
            $peringatan[] = 'Roster: '.Hari::dari($tanggal)->label().' jam '.JadwalPelajaran::gabung(array_map(fn (int $jamKe): string => "ke-{$jamKe}", $jam))
                .' ('.JadwalPelajaran::gabung(array_keys($isi['label'])).") tidak ada mulai {$tanggal}.";
        }

        return $peringatan;
    }

    /**
     * Entri satu jam dengan urutan tetap: pelajaran rombel (urut rombel lalu
     * mapel), lalu kelompok (urut nama).
     *
     * @param  list<EntriRoster>  $daftar
     * @return list<EntriRoster>
     */
    private function urutPertemuan(array $daftar): array
    {
        usort($daftar, function (EntriRoster $a, EntriRoster $b): int {
            return $this->kunciUrut($a) <=> $this->kunciUrut($b);
        });

        return $daftar;
    }

    /**
     * @return array{int, int, int, string, string}
     */
    private function kunciUrut(EntriRoster $entri): array
    {
        $penugasan = $entri->penugasanMengajar;

        if ($penugasan !== null) {
            return [0, $penugasan->rombel->tingkat->value, strlen($penugasan->rombel->penanda), $penugasan->rombel->penanda, $penugasan->mataPelajaran->nama];
        }

        return [1, 0, 0, '', (string) $entri->kelompokMapelPilihan?->nama];
    }

    /**
     * "A", "A dan B", "A, B, dan C".
     *
     * @param  list<string>  $bagian
     */
    private static function gabung(array $bagian): string
    {
        if (count($bagian) <= 2) {
            return implode(' dan ', $bagian);
        }

        $akhir = array_pop($bagian);

        return implode(', ', $bagian).", dan {$akhir}";
    }

    /**
     * @param  array<string, mixed>  $atribut
     */
    private function catat(AksiAkademik $aksi, User $pelaku, VersiRoster $versi, array $atribut): void
    {
        activity(AktivitasAkademik::LOG_NAME)
            ->causedBy($pelaku)
            ->performedOn($versi)
            ->event($aksi->value)
            ->withChanges(['attributes' => $atribut])
            ->log($aksi->label());
    }
}
