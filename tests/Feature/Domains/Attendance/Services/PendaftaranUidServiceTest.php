<?php

namespace Tests\Feature\Domains\Attendance\Services;

use App\Domains\Academic\Enums\Tingkat;
use App\Domains\Academic\Models\PenempatanRombel;
use App\Domains\Academic\Models\Rombel;
use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Attendance\Enums\AlasanNonaktifKartu;
use App\Domains\Attendance\Enums\JenisKartu;
use App\Domains\Attendance\Enums\JenisKonfirmasiUid;
use App\Domains\Attendance\Enums\KelompokPresensi;
use App\Domains\Attendance\Enums\StatusPendaftaranUid;
use App\Domains\Attendance\Models\KartuPresensi;
use App\Domains\Attendance\Services\KartuPresensiService;
use App\Domains\Attendance\Services\KonfirmasiUid;
use App\Domains\Foundation\Models\User;
use App\Domains\People\Enums\StatusPtk;
use App\Domains\People\Enums\StatusSiswa;
use App\Domains\People\Models\Ptk;
use App\Domains\People\Models\Siswa;
use Carbon\CarbonImmutable;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class PendaftaranUidServiceTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const string PESAN_KEADAAN_BERUBAH = 'Keadaan kartu berubah sejak konfirmasi diminta. Tidak ada kartu yang ditutup; tempelkan kartu lagi untuk memeriksa ulang.';

    private User $petugas;

    private Rombel $rombel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
        app()->setLocale('id');
        $this->petugas = User::factory()->operator()->create();
        $tahunAjaran = TahunAjaran::factory()->create(['status_aktif' => true]);
        $this->rombel = Rombel::factory()->create(['tahun_ajaran_id' => $tahunAjaran->id, 'tingkat' => Tingkat::X, 'penanda' => 'A']);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_uid_untuk_siswa_yang_belum_punya_uid_tersimpan_persis_sepuluh_angka(): void
    {
        $siswa = $this->siswa('Budi Santoso');

        $hasil = $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Siswa, $siswa->id, "0012345678\r\n");

        $this->assertSame(StatusPendaftaranUid::Tersimpan, $hasil->status);
        $this->assertSame([JenisKartu::Rfid, '0012345678', $siswa->id, null, true], [$hasil->kartu?->jenis, $hasil->kartu->kode, $hasil->kartu->siswa_id, $hasil->kartu->ptk_id, $hasil->kartu->aktif()]);
        $this->assertSame(['0012345678'], KartuPresensi::query()->pluck('kode')->all());

        $log = Activity::query()->where('log_name', 'presensi')->where('event', 'created')->sole();
        $this->assertTrue($log->causer->is($this->petugas));
        $this->assertTrue($log->subject->is($hasil->kartu));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function bacaanTakSah(): array
    {
        return [
            'heksadesimal' => ['00BC614E', 'UID hanya boleh berisi angka 0–9. Bacaan heksadesimal (berisi huruf A–F) ditolak; atur pembaca agar mengetik 10 angka desimal.'],
            'delapan angka' => ['12345678', 'UID harus tepat 10 angka, bacaan ini 8 angka.'],
            'kosong' => ['   ', 'Bacaan kartu kosong. Tempelkan kartu ke pembaca.'],
        ];
    }

    #[DataProvider('bacaanTakSah')]
    public function test_bacaan_tak_sah_ditolak_dengan_alasan_pada_kode(string $bacaan, string $alasan): void
    {
        $siswa = $this->siswa('Budi Santoso');

        try {
            $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Siswa, $siswa->id, $bacaan);
            $this->fail('UID tak sah tersimpan.');
        } catch (ValidationException $exception) {
            $this->assertSame(['kode' => [$alasan]], $exception->errors());
        }

        $this->assertSame(0, KartuPresensi::query()->count());
    }

    public function test_siswa_yang_tidak_aktif_ditolak(): void
    {
        $siswa = $this->siswa('Citra Lestari', status: StatusSiswa::Lulus);

        try {
            $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Siswa, $siswa->id, '0000000111');
            $this->fail('UID untuk siswa yang sudah lulus tersimpan.');
        } catch (ValidationException $exception) {
            $this->assertSame(['pemegang_id' => ['Kartu hanya bisa dibuat untuk siswa atau guru/staf yang aktif. Citra Lestari berstatus Lulus.']], $exception->errors());
        }

        $this->assertSame(0, KartuPresensi::query()->count());
    }

    public function test_ptk_yang_tidak_aktif_ditolak(): void
    {
        $ptk = $this->ptk('Hafida', status: StatusPtk::Pensiun);

        try {
            $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Ptk, $ptk->id, '0000000111');
            $this->fail('UID untuk guru/staf yang sudah pensiun tersimpan.');
        } catch (ValidationException $exception) {
            $this->assertSame(['pemegang_id' => ['Kartu hanya bisa dibuat untuk siswa atau guru/staf yang aktif. Hafida berstatus Pensiun.']], $exception->errors());
        }

        $this->assertSame(0, KartuPresensi::query()->count());
    }

    public function test_orang_yang_tidak_ditemukan_ditolak(): void
    {
        try {
            $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Siswa, 987654, '0000000111');
            $this->fail('UID untuk siswa yang tidak ada tersimpan.');
        } catch (ValidationException $exception) {
            $this->assertSame(['pemegang_id' => ['Siswa tidak ditemukan.']], $exception->errors());
        }
    }

    public function test_uid_milik_siswa_lain_yang_aktif_ditolak_dengan_nama_dan_rombelnya(): void
    {
        $andi = $this->siswa('Andi Pratama');
        $kartuAndi = $this->kartu($andi, '0000000111');
        $budi = $this->siswa('Budi Santoso');

        try {
            $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Siswa, $budi->id, '0000000111');
            $this->fail('UID milik siswa aktif lain tersimpan.');
        } catch (ValidationException $exception) {
            $this->assertSame(['kode' => ['UID ini sudah dipakai Andi Pratama (rombel X-A). Nonaktifkan kartunya dulu kalau memang dipindahkan.']], $exception->errors());
        }

        $this->assertTrue($kartuAndi->refresh()->aktif());
        $this->assertSame(1, KartuPresensi::query()->count());
    }

    public function test_uid_milik_ptk_yang_aktif_ditolak_dengan_keterangan_guru_atau_staf(): void
    {
        $ptk = $this->ptk('Hafida', gelarDepan: 'Dra.', gelarBelakang: 'S.Pd.');
        $this->kartu($ptk, '0000000111');
        $budi = $this->siswa('Budi Santoso');

        try {
            $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Siswa, $budi->id, '0000000111');
            $this->fail('UID milik guru/staf aktif tersimpan.');
        } catch (ValidationException $exception) {
            $this->assertSame(['kode' => ['UID ini sudah dipakai Dra. Hafida, S.Pd. (guru/staf). Nonaktifkan kartunya dulu kalau memang dipindahkan.']], $exception->errors());
        }

        $this->assertSame(1, KartuPresensi::query()->count());
    }

    public function test_uid_milik_alumni_butuh_konfirmasi_pindahkan_lalu_dipindahkan_setelah_dikonfirmasi(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-10 08:00:00', 'Asia/Makassar'));
        $alumni = $this->siswa('Citra Lestari', status: StatusSiswa::Lulus);
        $kartuAlumni = $this->kartu($alumni, '0000000111');
        $budi = $this->siswa('Budi Santoso');

        $langkahSatu = $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Siswa, $budi->id, '0000000111');

        $this->assertSame(StatusPendaftaranUid::ButuhKonfirmasi, $langkahSatu->status);
        $this->assertSame(JenisKonfirmasiUid::Pindahkan, $langkahSatu->jenisKonfirmasi);
        $this->assertSame(['Budi Santoso', '0000000111', null, 'Citra Lestari (rombel X-A)', 'Lulus'], [$langkahSatu->namaOrang, $langkahSatu->uidBaru, $langkahSatu->uidLama, $langkahSatu->pemilikLama, $langkahSatu->statusPemilikLama]);
        $this->assertSame([$kartuAlumni->id, null], [$langkahSatu->konfirmasi?->kartuPindahId, $langkahSatu->konfirmasi?->kartuGantiId]);
        $this->assertTrue($kartuAlumni->refresh()->aktif());
        $this->assertSame(1, KartuPresensi::query()->count());
        $this->assertSame(0, Activity::query()->where('event', 'kartu_dipindahkan')->count());

        $langkahDua = $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Siswa, $budi->id, '0000000111', $langkahSatu->konfirmasi);

        $this->assertSame(StatusPendaftaranUid::Tersimpan, $langkahDua->status);
        $baru = $langkahDua->kartu;
        $this->assertSame([$budi->id, '0000000111', true], [$baru?->siswa_id, $baru->kode, $baru->aktif()]);

        $kartuAlumni->refresh();
        $this->assertSame([AlasanNonaktifKartu::Dipindahkan, 'Dipindahkan ke Budi Santoso lewat pendaftaran UID.', '2026-12-10 08:00:00'], [$kartuAlumni->alasan_nonaktif, $kartuAlumni->keterangan_nonaktif, $kartuAlumni->dinonaktifkan_pada?->format('Y-m-d H:i:s')]);

        $log = Activity::query()->where('log_name', 'presensi')->where('event', 'kartu_dipindahkan')->sole();
        $this->assertTrue($log->causer->is($this->petugas));
        $this->assertTrue($log->subject->is($kartuAlumni));
        $this->assertSame($baru->id, $log->getProperty('kartu_baru_id'));
        $this->assertSame('dipindahkan', $log->attribute_changes['attributes']['alasan_nonaktif']);
        $this->assertSame(1, Activity::query()->where('event', 'created')->where('subject_id', $baru->id)->count());
    }

    public function test_siswa_yang_sudah_punya_uid_lain_butuh_konfirmasi_ganti_lalu_diganti_setelah_dikonfirmasi(): void
    {
        $budi = $this->siswa('Budi Santoso');
        $kartuLama = $this->kartu($budi, '0000000222');
        $qr = $this->service()->tambah($this->petugas, ['kelompok' => 'siswa', 'pemegang_id' => $budi->id, 'jenis' => 'qr']);

        $langkahSatu = $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Siswa, $budi->id, '0000000111');

        $this->assertSame(StatusPendaftaranUid::ButuhKonfirmasi, $langkahSatu->status);
        $this->assertSame(JenisKonfirmasiUid::Ganti, $langkahSatu->jenisKonfirmasi);
        $this->assertSame(['Budi Santoso', '0000000222', '0000000111', null, null], [$langkahSatu->namaOrang, $langkahSatu->uidLama, $langkahSatu->uidBaru, $langkahSatu->pemilikLama, $langkahSatu->statusPemilikLama]);
        $this->assertSame([null, $kartuLama->id], [$langkahSatu->konfirmasi?->kartuPindahId, $langkahSatu->konfirmasi?->kartuGantiId]);
        $this->assertTrue($kartuLama->refresh()->aktif());
        $this->assertSame(2, KartuPresensi::query()->count());

        $langkahDua = $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Siswa, $budi->id, '0000000111', $langkahSatu->konfirmasi);

        $this->assertSame(StatusPendaftaranUid::Tersimpan, $langkahDua->status);
        $this->assertSame(['0000000111', true], [$langkahDua->kartu?->kode, $langkahDua->kartu->aktif()]);
        $kartuLama->refresh();
        $this->assertSame([AlasanNonaktifKartu::Diganti, 'Diganti dengan UID 0000000111 lewat pendaftaran UID.'], [$kartuLama->alasan_nonaktif, $kartuLama->keterangan_nonaktif]);
        $this->assertTrue($qr->refresh()->aktif());

        $log = Activity::query()->where('log_name', 'presensi')->where('event', 'kartu_diganti')->sole();
        $this->assertTrue($log->causer->is($this->petugas));
        $this->assertTrue($log->subject->is($kartuLama));
        $this->assertSame(['diganti', '0000000111', '0000000222'], [$log->attribute_changes['attributes']['alasan_nonaktif'], $log->attribute_changes['attributes']['kode_baru'], $log->attribute_changes['old']['kode']]);
    }

    public function test_memindahkan_dan_mengganti_sekaligus_butuh_satu_konfirmasi_untuk_keduanya(): void
    {
        $alumni = $this->siswa('Citra Lestari', status: StatusSiswa::Lulus);
        $kartuAlumni = $this->kartu($alumni, '0000000111');
        $budi = $this->siswa('Budi Santoso');
        $kartuBudi = $this->kartu($budi, '0000000222');

        $langkahSatu = $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Siswa, $budi->id, '0000000111');

        $this->assertSame(JenisKonfirmasiUid::PindahkanDanGanti, $langkahSatu->jenisKonfirmasi);
        $this->assertSame(['Budi Santoso', '0000000111', '0000000222', 'Citra Lestari (rombel X-A)', 'Lulus'], [$langkahSatu->namaOrang, $langkahSatu->uidBaru, $langkahSatu->uidLama, $langkahSatu->pemilikLama, $langkahSatu->statusPemilikLama]);
        $this->assertSame([$kartuAlumni->id, $kartuBudi->id], [$langkahSatu->konfirmasi?->kartuPindahId, $langkahSatu->konfirmasi?->kartuGantiId]);
        $this->assertTrue($kartuAlumni->refresh()->aktif() && $kartuBudi->refresh()->aktif());

        $langkahDua = $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Siswa, $budi->id, '0000000111', $langkahSatu->konfirmasi);

        $this->assertSame(StatusPendaftaranUid::Tersimpan, $langkahDua->status);
        $this->assertSame([AlasanNonaktifKartu::Dipindahkan, AlasanNonaktifKartu::Diganti], [$kartuAlumni->refresh()->alasan_nonaktif, $kartuBudi->refresh()->alasan_nonaktif]);
        $this->assertSame(['0000000111'], KartuPresensi::query()->where('siswa_id', $budi->id)->whereNull('dinonaktifkan_pada')->pluck('kode')->all());
        $this->assertSame([1, 1], [Activity::query()->where('event', 'kartu_dipindahkan')->count(), Activity::query()->where('event', 'kartu_diganti')->count()]);
    }

    public function test_konfirmasi_basi_karena_kartu_pemilik_lama_sudah_ditutup_tidak_menutup_apa_pun(): void
    {
        $alumni = $this->siswa('Citra Lestari', status: StatusSiswa::Lulus);
        $kartuAlumni = $this->kartu($alumni, '0000000111');
        $budi = $this->siswa('Budi Santoso');
        $langkahSatu = $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Siswa, $budi->id, '0000000111');
        $this->service()->nonaktifkan($this->petugas, $kartuAlumni, ['alasan' => 'hilang']);

        $this->assertKonfirmasiBasi($budi, '0000000111', $langkahSatu->konfirmasi);

        $this->assertSame(AlasanNonaktifKartu::Hilang, $kartuAlumni->refresh()->alasan_nonaktif);
        $this->assertSame(1, KartuPresensi::query()->count());
    }

    public function test_konfirmasi_basi_karena_orang_itu_mendapat_uid_lain_tidak_menutup_kartu_yang_tidak_dikonfirmasi(): void
    {
        $alumni = $this->siswa('Citra Lestari', status: StatusSiswa::Lulus);
        $kartuAlumni = $this->kartu($alumni, '0000000111');
        $budi = $this->siswa('Budi Santoso');
        $langkahSatu = $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Siswa, $budi->id, '0000000111');
        $this->assertSame(JenisKonfirmasiUid::Pindahkan, $langkahSatu->jenisKonfirmasi);
        $kartuBaruBudi = $this->kartu($budi, '0000000333');

        $this->assertKonfirmasiBasi($budi, '0000000111', $langkahSatu->konfirmasi);

        $this->assertTrue($kartuAlumni->refresh()->aktif());
        $this->assertTrue($kartuBaruBudi->refresh()->aktif());
        $this->assertSame(2, KartuPresensi::query()->count());
    }

    public function test_konfirmasi_ganti_basi_karena_kartu_lama_sudah_diganti_orang_lain(): void
    {
        $budi = $this->siswa('Budi Santoso');
        $kartuLama = $this->kartu($budi, '0000000222');
        $langkahSatu = $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Siswa, $budi->id, '0000000111');
        $penggantiManual = $this->service()->ganti($this->petugas, $kartuLama, ['alasan' => 'rusak', 'kode' => '0000000333']);

        $this->assertKonfirmasiBasi($budi, '0000000111', $langkahSatu->konfirmasi);

        $this->assertTrue($penggantiManual->refresh()->aktif());
        $this->assertSame(['0000000222', '0000000333'], KartuPresensi::query()->orderBy('id')->pluck('kode')->all());
    }

    public function test_pemilik_lama_yang_aktif_lagi_menolak_pemindahan_walau_sudah_dikonfirmasi(): void
    {
        $alumni = $this->siswa('Citra Lestari', status: StatusSiswa::Lulus);
        $kartuAlumni = $this->kartu($alumni, '0000000111');
        $budi = $this->siswa('Budi Santoso');
        $langkahSatu = $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Siswa, $budi->id, '0000000111');
        $alumni->update(['status' => StatusSiswa::Aktif]);

        try {
            $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Siswa, $budi->id, '0000000111', $langkahSatu->konfirmasi);
            $this->fail('UID milik siswa yang aktif kembali dipindahkan.');
        } catch (ValidationException $exception) {
            $this->assertSame(['kode' => ['UID ini sudah dipakai Citra Lestari (rombel X-A). Nonaktifkan kartunya dulu kalau memang dipindahkan.']], $exception->errors());
        }

        $this->assertTrue($kartuAlumni->refresh()->aktif());
        $this->assertSame(1, KartuPresensi::query()->count());
    }

    public function test_uid_yang_sama_untuk_orang_yang_sama_tidak_mengubah_apa_pun(): void
    {
        $budi = $this->siswa('Budi Santoso');
        $kartu = $this->kartu($budi, '0000000111');
        $jumlahLog = Activity::query()->count();

        $hasil = $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Siswa, $budi->id, "0000000111\n");

        $this->assertSame(StatusPendaftaranUid::SudahTerdaftar, $hasil->status);
        $this->assertTrue($hasil->kartu?->is($kartu));
        $this->assertTrue($kartu->refresh()->aktif());
        $this->assertSame(1, KartuPresensi::query()->count());
        $this->assertSame($jumlahLog, Activity::query()->count());
    }

    public function test_alasan_dipindahkan_dan_diganti_otomatis_dan_ditolak_di_form_manual(): void
    {
        $this->assertSame(['dipindahkan', 'diganti'], [AlasanNonaktifKartu::tryFrom('dipindahkan')?->value, AlasanNonaktifKartu::tryFrom('diganti')?->value]);
        $this->assertTrue(AlasanNonaktifKartu::Dipindahkan->otomatis() && AlasanNonaktifKartu::Diganti->otomatis());
        $this->assertSame(['Dipindahkan', 'Diganti'], [AlasanNonaktifKartu::Dipindahkan->label(), AlasanNonaktifKartu::Diganti->label()]);
        $this->assertSame(['hilang', 'rusak', 'lainnya'], array_keys(AlasanNonaktifKartu::options()));

        $kartu = $this->kartu($this->siswa('Budi Santoso'), '0000000111');

        foreach (['dipindahkan', 'diganti'] as $alasan) {
            try {
                $this->service()->nonaktifkan($this->petugas, $kartu, ['alasan' => $alasan]);
                $this->fail("Alasan {$alasan} diterima di nonaktifkan manual.");
            } catch (ValidationException $exception) {
                $this->assertSame(['alasan'], array_keys($exception->errors()));
            }

            try {
                $this->service()->ganti($this->petugas, $kartu, ['alasan' => $alasan, 'kode' => '0000000222']);
                $this->fail("Alasan {$alasan} diterima di ganti manual.");
            } catch (ValidationException $exception) {
                $this->assertSame(['alasan'], array_keys($exception->errors()));
            }
        }

        $this->assertTrue($kartu->refresh()->aktif());
    }

    public function test_uid_untuk_ptk_aktif_tersimpan_dan_bisa_diganti_setelah_konfirmasi(): void
    {
        $ptk = $this->ptk('Hafida', gelarDepan: 'Dra.', gelarBelakang: 'S.Pd.');

        $pertama = $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Ptk, $ptk->id, '0000000111');

        $this->assertSame(StatusPendaftaranUid::Tersimpan, $pertama->status);
        $this->assertSame([null, $ptk->id, '0000000111'], [$pertama->kartu?->siswa_id, $pertama->kartu->ptk_id, $pertama->kartu->kode]);

        $langkahSatu = $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Ptk, $ptk->id, '0000000222');

        $this->assertSame(JenisKonfirmasiUid::Ganti, $langkahSatu->jenisKonfirmasi);
        $this->assertSame(['Dra. Hafida, S.Pd.', '0000000111', '0000000222'], [$langkahSatu->namaOrang, $langkahSatu->uidLama, $langkahSatu->uidBaru]);

        $langkahDua = $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Ptk, $ptk->id, '0000000222', $langkahSatu->konfirmasi);

        $this->assertSame(StatusPendaftaranUid::Tersimpan, $langkahDua->status);
        $this->assertSame(AlasanNonaktifKartu::Diganti, $pertama->kartu->refresh()->alasan_nonaktif);
    }

    public function test_uid_milik_siswa_aktif_ditolak_untuk_ptk_dengan_nama_dan_rombel_siswa(): void
    {
        $andi = $this->siswa('Andi Pratama');
        $this->kartu($andi, '0000000111');
        $ptk = $this->ptk('Hafida');

        try {
            $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Ptk, $ptk->id, '0000000111');
            $this->fail('UID milik siswa aktif tersimpan untuk guru/staf.');
        } catch (ValidationException $exception) {
            $this->assertSame(['kode' => ['UID ini sudah dipakai Andi Pratama (rombel X-A). Nonaktifkan kartunya dulu kalau memang dipindahkan.']], $exception->errors());
        }
    }

    private function assertKonfirmasiBasi(Siswa $siswa, string $uid, ?KonfirmasiUid $konfirmasi): void
    {
        try {
            $this->service()->daftarkanUid($this->petugas, KelompokPresensi::Siswa, $siswa->id, $uid, $konfirmasi);
            $this->fail('Konfirmasi basi diterima.');
        } catch (ValidationException $exception) {
            $this->assertSame(['kode' => [self::PESAN_KEADAAN_BERUBAH]], $exception->errors());
        }
    }

    private function siswa(string $nama, StatusSiswa $status = StatusSiswa::Aktif): Siswa
    {
        $siswa = Siswa::factory()->create(['user_id' => User::factory()->create(['name' => $nama])->id, 'status' => $status]);
        PenempatanRombel::factory()->create(['siswa_id' => $siswa->id, 'rombel_id' => $this->rombel->id]);

        return $siswa;
    }

    private function ptk(string $nama, StatusPtk $status = StatusPtk::Aktif, ?string $gelarDepan = null, ?string $gelarBelakang = null): Ptk
    {
        return Ptk::factory()->create(['user_id' => User::factory()->create(['name' => $nama])->id, 'status' => $status, 'gelar_depan' => $gelarDepan, 'gelar_belakang' => $gelarBelakang]);
    }

    private function kartu(Siswa|Ptk $orang, string $uid): KartuPresensi
    {
        return KartuPresensi::factory()->create([
            'kode' => $uid,
            'siswa_id' => $orang instanceof Siswa ? $orang->id : null,
            'ptk_id' => $orang instanceof Ptk ? $orang->id : null,
        ]);
    }

    private function service(): KartuPresensiService
    {
        return app(KartuPresensiService::class);
    }
}
