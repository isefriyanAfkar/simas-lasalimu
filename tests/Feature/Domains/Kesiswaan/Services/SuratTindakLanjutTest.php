<?php

namespace Tests\Feature\Domains\Kesiswaan\Services;

use App\Domains\Academic\Models\TahunAjaran;
use App\Domains\Foundation\Models\User;
use App\Domains\Foundation\Settings\PengaturanSekolah;
use App\Domains\Kesiswaan\Enums\StatusTindakLanjut;
use App\Domains\Kesiswaan\Models\TindakLanjutPoin;
use App\Domains\Kesiswaan\Services\PetugasKesiswaan;
use App\Domains\Kesiswaan\Services\PoinSiswa;
use App\Domains\Kesiswaan\Services\SuratTindakLanjut;
use App\Domains\Kesiswaan\Services\TindakLanjutService;
use App\Domains\People\Models\Ptk;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Domains\Kesiswaan\PoinContoh;
use Tests\TestCase;

/**
 * SuratTindakLanjut sebagai penyedia isi dan penggambar surat untuk jenis
 * dokumen resmi 'surat-tindak-lanjut': isi yang dibekukan (tanpa rincian
 * pelanggaran), aturan isian pertemuan, dan templat. Alur persetujuan ada
 * di JenisDokumenSuratTindakLanjutTest. Hari ini 26 November 2026. Siswa
 * contoh punya satu pelanggaran biasa 30 poin (keterangan unik) dan satu
 * pelanggaran rahasia 10 poin, total 40, jadi ada tindak lanjut tahap 25
 * yang menunggu.
 */
class SuratTindakLanjutTest extends TestCase
{
    use LazilyRefreshDatabase;
    use PoinContoh;

    private const string SIDIK_FINAL = '152a656e330782eab723f79028e70a942995856162ad8630d347e29bfa7b425e';

    private const string SIDIK_DRAF = 'e9fd6f929ecec1852e24e7ddbda40c95711ae6858b83dee0acd213a75113c164';

    private const array PERTEMUAN = ['tanggal' => '2026-11-30', 'pukul' => '08.00 WITA', 'tempat' => 'Ruang BK'];

    private User $bk;

    private User $kepala;

    private TindakLanjutPoin $tugas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->siapkanPoin();
        app()->setLocale('id');
        $this->siswa->user->update(['name' => 'Budi Santoso']);
        $this->siswa->update(['nis' => '2026001']);
        $this->aturan('I.A.1')->update(['poin' => 30]);
        $this->aturan('I.B.1')->update(['poin' => 10]);
        $this->bk = $this->akunGuruBk();
        $this->bk->ptk->update(['gelar_belakang' => 'S.Pd.', 'nip' => '198001012005011001']);
        $this->bk->update(['name' => 'Siti Aminah']);
        $this->kepala = $this->akunGuru();
        $this->kepala->update(['name' => 'Hafida']);
        $this->kepala->ptk->update(['gelar_depan' => 'Dra.', 'gelar_belakang' => 'M.Pd.', 'nip' => '197501012000122001']);
        $this->aturSekolah($this->kepala->ptk, 'Lasalimu');

        $this->service()->catatPelanggaran($this->bk, $this->siswa, $this->aturan('I.B.1'), '2026-11-19', 'RAHASIA-UNIK-XYZ');
        $this->service()->catatPelanggaran($this->bk, $this->siswa, $this->aturan('I.A.1'), '2026-11-20', 'KETERANGAN-UNIK-ABC');
        $this->tugas = TindakLanjutPoin::query()->sole();
    }

    public function test_the_letter_is_drawn_as_a_pdf(): void
    {
        $salinan = $this->salinan($this->tugas->id, ['nomor_surat' => '421/SP/2026']);

        $this->assertStringStartsWith('%PDF', $this->surat()->pdfDari($salinan, null, true));
    }

    public function test_the_stage_25_letter_has_the_warning_title_and_the_student_facts(): void
    {
        $teks = $this->teks($this->html($this->tugas->id, ['nomor_surat' => '421/SP/2026']));

        $this->assertStringContainsString('Surat Peringatan', $teks);
        $this->assertStringNotContainsString('Surat Panggilan', $teks);
        $this->assertStringNotContainsString('Surat Pemberitahuan', $teks);
        $this->assertStringContainsString('Budi Santoso', $teks);
        $this->assertStringContainsString('2026001', $teks);
        $this->assertStringContainsString($this->rombel->nama, $teks);
        $this->assertStringContainsString('Total poin pelanggaran saat ini : 40 poin', $teks);
        $this->assertStringContainsString('Tahap 25 poin', $teks);
        $this->assertStringContainsString('Diberi peringatan tertulis oleh wali kelas dan BK', $teks);
        $this->assertStringContainsString('Nomor: 421/SP/2026', $teks);
    }

    public function test_the_letter_carries_the_letterhead_and_both_signatures(): void
    {
        $teks = $this->teks($this->html($this->tugas->id, ['nomor_surat' => '421/SP/2026']));

        $this->assertStringContainsString('SMA Negeri 1 Lasalimu', $teks);
        $this->assertStringContainsString('DINAS PENDIDIKAN DAN KEBUDAYAAN', $teks);
        $this->assertStringContainsString('Lasalimu, 26 November 2026', $teks);
        $this->assertStringContainsString('Siti Aminah, S.Pd.', $teks);
        $this->assertStringContainsString('NIP. 198001012005011001', $teks);
        $this->assertStringContainsString('Mengetahui', $teks);
        $this->assertStringContainsString('Kepala Sekolah', $teks);
        $this->assertStringContainsString('Dra. Hafida, M.Pd.', $teks);
        $this->assertStringContainsString('NIP. 197501012000122001', $teks);
    }

    public function test_nip_kosong_tercetak_sebagai_strip_untuk_kepala_sekolah_dan_guru_bk(): void
    {
        $this->bk->ptk->update(['nip' => null]);
        $salinan = $this->salinan($this->tugas->id, ['nomor_surat' => '421/SP/2026']);
        $salinan['penanda_tangan']['nip'] = null;

        $teks = $this->teks($this->surat()->htmlDari($salinan, null, true));

        $this->assertSame(2, substr_count($teks, 'NIP. -'));
        $this->assertStringNotContainsString('NIP 19', $teks);
    }

    public function test_stages_50_70_and_80_are_parent_summons_with_the_meeting_details(): void
    {
        foreach ([50, 70, 80] as $tahap) {
            $tugas = $this->tugasTahap($tahap, StatusTindakLanjut::Menunggu);
            $teks = $this->teks($this->html($tugas->id, ['nomor_surat' => '421/SP/2026'] + self::PERTEMUAN));

            $this->assertStringContainsString('Surat Panggilan Orang Tua/Wali', $teks, "Tahap {$tahap}");
            $this->assertStringNotContainsString('Surat Peringatan', $teks, "Tahap {$tahap}");
            $this->assertStringContainsString('Senin, 30 November 2026', $teks, "Tahap {$tahap}");
            $this->assertStringContainsString('08.00 WITA', $teks, "Tahap {$tahap}");
            $this->assertStringContainsString('Ruang BK', $teks, "Tahap {$tahap}");
            $this->assertStringContainsString("Tahap {$tahap} poin", $teks, "Tahap {$tahap}");
        }
    }

    public function test_stage_100_is_a_notice_without_meeting_details(): void
    {
        $tugas = $this->tugasTahap(100, StatusTindakLanjut::Menunggu);
        $teks = $this->teks($this->html($tugas->id, ['nomor_surat' => '421/SP/2026'] + self::PERTEMUAN));

        $this->assertStringContainsString('Surat Pemberitahuan', $teks);
        $this->assertStringContainsString('Dikembalikan kepada orang tua/dikeluarkan dari sekolah', $teks);
        $this->assertStringNotContainsString('Surat Panggilan', $teks);
        $this->assertStringNotContainsString('Ruang BK', $teks);
    }

    public function test_the_meeting_details_are_not_shown_on_a_stage_25_letter(): void
    {
        $teks = $this->teks($this->html($this->tugas->id, ['nomor_surat' => '421/SP/2026'] + self::PERTEMUAN));

        $this->assertStringNotContainsString('Ruang BK', $teks);
        $this->assertStringNotContainsString('08.00 WITA', $teks);
    }

    public function test_the_letter_never_carries_violation_details_or_bk_notes_and_the_stored_column_number_is_ignored(): void
    {
        app(TindakLanjutService::class)->selesaikan($this->bk, $this->tugas, ['tanggal_tindakan' => '2026-11-25', 'hasil' => 'HASIL-BK-UNIK', 'catatan' => 'CATATAN-BK-UNIK', 'nomor_surat' => 'NS-TERSIMPAN']);
        $html = $this->html($this->tugas->id, ['nomor_surat' => 'NS-BARU']);

        foreach (['KETERANGAN-UNIK-ABC', 'RAHASIA-UNIK-XYZ', 'HASIL-BK-UNIK', 'CATATAN-BK-UNIK', 'NS-TERSIMPAN'] as $terlarang) {
            $this->assertStringNotContainsString($terlarang, $html);
        }

        foreach (['I.A.1', 'I.B.1', $this->aturan('I.A.1')->uraian, $this->aturan('I.B.1')->uraian] as $terlarang) {
            $this->assertStringNotContainsString($terlarang, $html);
        }

        $this->assertStringContainsString('NS-BARU', $html);
    }

    public function test_a_completed_row_can_be_drawn_and_composing_never_changes_the_row(): void
    {
        app(TindakLanjutService::class)->selesaikan($this->bk, $this->tugas, ['tanggal_tindakan' => '2026-11-25', 'hasil' => 'Selesai', 'nomor_surat' => 'NS-TERSIMPAN']);
        $sebelum = TindakLanjutPoin::query()->sole()->getAttributes();

        $this->assertStringContainsString('Nomor: NS-BARU', $this->teks($this->html($this->tugas->id, ['nomor_surat' => 'NS-BARU'])));
        $this->assertSame($sebelum, TindakLanjutPoin::query()->sole()->getAttributes());
        $this->assertSame('NS-TERSIMPAN', TindakLanjutPoin::query()->sole()->nomor_surat);
    }

    public function test_a_dropped_row_is_refused(): void
    {
        $gugur = $this->tugasTahap(50, StatusTindakLanjut::Gugur);

        $this->assertDitolak('tindak_lanjut', 'Tindak lanjut yang gugur tidak bisa disusun suratnya.', fn () => $this->isi($gugur->id, ['nomor_surat' => '1'] + self::PERTEMUAN));
    }

    public function test_an_empty_or_too_long_letter_number_is_refused(): void
    {
        foreach ([null, '', '   '] as $kosong) {
            $this->assertDitolak('nomor_surat', 'Nomor surat wajib diisi.', fn () => $this->isi($this->tugas->id, ['nomor_surat' => $kosong]));
        }

        $this->assertDitolak('nomor_surat', 'Nomor surat terlalu panjang (paling banyak 100 karakter).', fn () => $this->isi($this->tugas->id, ['nomor_surat' => str_repeat('a', 101)]));
        $this->assertStringContainsString(str_repeat('a', 100), $this->html($this->tugas->id, ['nomor_surat' => str_repeat('a', 100)]));
    }

    public function test_the_meeting_details_are_required_for_stages_50_70_and_80_only(): void
    {
        $tugas = $this->tugasTahap(50, StatusTindakLanjut::Menunggu);

        foreach (['tanggal' => 'Tanggal pertemuan wajib diisi dengan tanggal yang valid.', 'pukul' => 'Pukul pertemuan wajib diisi.', 'tempat' => 'Tempat pertemuan wajib diisi.'] as $field => $pesan) {
            $isian = ['nomor_surat' => '421/SP/2026'] + self::PERTEMUAN;
            $isian[$field] = '  ';
            $this->assertDitolak($field, $pesan, fn () => $this->isi($tugas->id, $isian));
        }

        $this->assertDitolak('tanggal', 'Tanggal pertemuan wajib diisi dengan tanggal yang valid.', fn () => $this->isi($tugas->id, ['nomor_surat' => '1', 'tanggal' => '2026-02-31'] + self::PERTEMUAN));
        $this->assertDitolak('tempat', 'Tempat pertemuan terlalu panjang (paling banyak 150 karakter).', fn () => $this->isi($tugas->id, ['nomor_surat' => '1', 'tempat' => str_repeat('t', 151)] + self::PERTEMUAN));
        $this->assertSame(25, $this->isi($this->tugas->id, ['nomor_surat' => '1'])['tahap']);
    }

    public function test_the_meeting_day_is_derived_from_the_date_and_a_typed_day_is_ignored(): void
    {
        $tugas = $this->tugasTahap(50, StatusTindakLanjut::Menunggu);

        foreach (['2026-11-26' => 'Kamis, 26 November 2026', '2026-11-28' => 'Sabtu, 28 November 2026', '2026-11-29' => 'Minggu, 29 November 2026', '2026-11-30' => 'Senin, 30 November 2026'] as $tanggal => $diharapkan) {
            $teks = $this->teks($this->html($tugas->id, ['nomor_surat' => '1', 'hari' => 'Selasa', 'tanggal' => $tanggal] + self::PERTEMUAN));

            $this->assertStringContainsString($diharapkan, $teks);
            $this->assertStringNotContainsString('Selasa', $teks);
        }
    }

    public function test_a_waiting_row_refuses_a_meeting_date_before_today(): void
    {
        $tugas = $this->tugasTahap(50, StatusTindakLanjut::Menunggu);

        $this->assertDitolak('tanggal', 'Tanggal pertemuan tidak boleh sebelum hari ini.', fn () => $this->isi($tugas->id, ['nomor_surat' => '1', 'tanggal' => '2026-11-25'] + self::PERTEMUAN));
        $this->assertStringContainsString('Kamis, 26 November 2026', $this->teks($this->html($tugas->id, ['nomor_surat' => '1', 'tanggal' => '2026-11-26'] + self::PERTEMUAN)));
    }

    public function test_a_completed_row_refuses_a_meeting_date_before_the_stage_was_reached_but_accepts_a_later_past_date(): void
    {
        $tugas = $this->tugasTahap(50, StatusTindakLanjut::Selesai);

        $this->assertDitolak('tanggal', 'Tanggal pertemuan tidak boleh sebelum tanggal tahap tercapai (21 November 2026).', fn () => $this->isi($tugas->id, ['nomor_surat' => '1', 'tanggal' => '2026-11-20'] + self::PERTEMUAN));
        $this->assertStringContainsString('Minggu, 22 November 2026', $this->teks($this->html($tugas->id, ['nomor_surat' => '1', 'tanggal' => '2026-11-22'] + self::PERTEMUAN)));
        $this->assertStringContainsString('Sabtu, 21 November 2026', $this->teks($this->html($tugas->id, ['nomor_surat' => '1', 'tanggal' => '2026-11-21'] + self::PERTEMUAN)));
    }

    public function test_a_missing_signing_place_is_refused_in_indonesian(): void
    {
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->tempat_tanda_tangan = '  ';
        $pengaturan->save();
        $this->lupakanInstance();

        $this->assertDitolak('pengaturan', 'Tempat tanda tangan belum diatur. Isi tempat tanda tangan di Pengaturan Sekolah.', fn () => $this->isi($this->tugas->id, ['nomor_surat' => '1']));
    }

    public function test_the_frozen_content_is_text_and_numbers_only_with_a_text_letterhead(): void
    {
        $isi = $this->isi($this->tugas->id, ['nomor_surat' => '421/SP/2026']);

        $this->assertSame(25, $isi['tahap']);
        $this->assertSame(['nama' => 'Budi Santoso', 'nis' => '2026001', 'rombel' => $this->rombel->nama], $isi['siswa']);
        $this->assertSame(40, $isi['total']);
        $this->assertSame('421/SP/2026', $isi['nomor_surat']);
        $this->assertNull($isi['pertemuan']);
        $this->assertSame(['nama' => 'Siti Aminah, S.Pd.', 'nip' => '198001012005011001'], $isi['bk']);
        $this->assertSame('Lasalimu', $isi['tempat_tanda_tangan']);
        $this->assertSame(['baris', 'keterangan', 'nama_sekolah'], $this->urut(array_keys($isi['kop'])));
        $this->assertStringNotContainsString('data:image', (string) json_encode($isi));
    }

    public function test_a_row_of_another_school_year_or_a_missing_row_is_not_found(): void
    {
        $lama = TahunAjaran::factory()->create(['nama' => '2025/2026', 'tanggal_mulai' => '2025-07-14', 'tanggal_selesai' => '2026-06-27', 'status_aktif' => false]);
        $lain = TindakLanjutPoin::query()->create(['siswa_id' => $this->siswa->id, 'tahun_ajaran_id' => $lama->id, 'tahap' => 50, 'total_saat_tercapai' => 55, 'tercapai_pada' => '2026-03-01', 'status' => StatusTindakLanjut::Menunggu]);

        $this->assertDitolak('tindak_lanjut', 'Tindak lanjut tidak ditemukan di tahun ajaran aktif.', fn () => $this->isi($lain->id, ['nomor_surat' => '1'] + self::PERTEMUAN));
        $this->assertDitolak('tindak_lanjut', 'Tindak lanjut tidak ditemukan di tahun ajaran aktif.', fn () => $this->isi(999999, ['nomor_surat' => '1']));
    }

    /**
     * Test karakterisasi (cakupan, bukan perilaku baru): HTML surat dari
     * salinan tetap, dengan spasi dirapatkan, harus sama persis sebelum dan
     * sesudah kop dipindah ke partial bersama. Sidik direkam dari templat
     * sebelum diekstrak.
     */
    public function test_the_letter_html_for_a_fixed_final_copy_is_unchanged(): void
    {
        $this->assertSame(self::SIDIK_FINAL, $this->sidikHtmlTetap(false));
    }

    public function test_the_letter_html_for_a_fixed_draft_preview_is_unchanged(): void
    {
        $this->assertSame(self::SIDIK_DRAF, $this->sidikHtmlTetap(true));
    }

    private function sidikHtmlTetap(bool $draf): string
    {
        Storage::fake('public');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        Storage::disk('public')->put('logo/kiri.png', $png);
        Storage::disk('public')->put('logo/kanan.png', $png);
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->logo_instansi = 'logo/kiri.png';
        $pengaturan->logo = 'logo/kanan.png';
        $pengaturan->save();
        $this->lupakanInstance();

        $salinan = [
            'versi_salinan' => 1,
            'jenis' => 'surat-tindak-lanjut',
            'isi' => [
                'tahap' => 50,
                'siswa' => ['nama' => 'Budi Santoso', 'nis' => '2026001', 'rombel' => 'X-A'],
                'total' => 55,
                'nomor_surat' => '421/SP/2026',
                'pertemuan' => ['hari' => 'Senin', 'tanggal' => '30 November 2026', 'pukul' => '08.00 WITA', 'tempat' => 'Ruang BK'],
                'kop' => ['baris' => ['PEMERINTAH PROVINSI SULAWESI TENGGARA', 'DINAS PENDIDIKAN DAN KEBUDAYAAN'], 'nama_sekolah' => 'SMA Negeri 1 Lasalimu', 'keterangan' => 'Jl. Pendidikan No. 1, NPSN 40201234'],
                'bk' => ['nama' => 'Siti Aminah, S.Pd.', 'nip' => '198001012005011001'],
                'tempat_tanda_tangan' => 'Lasalimu',
            ],
            'penanda_tangan' => ['nama' => 'Dra. Hafida, M.Pd.', 'nip' => '197501012000122001', 'jabatan' => 'Kepala Sekolah'],
        ];

        if (! $draf) {
            $salinan['disetujui_pada'] = '2026-11-26 09:00:00';
        }

        $html = $this->surat()->htmlDari($salinan, $draf ? null : 'data:image/png;base64,QRTETAP', $draf);
        $rapat = trim((string) preg_replace('/>\s+</', '><', (string) preg_replace('/\s+/', ' ', $html)));

        return hash('sha256', $rapat);
    }

    private function surat(): SuratTindakLanjut
    {
        return app(SuratTindakLanjut::class);
    }

    /**
     * @param  array<string, mixed>  $formulir
     * @return array<string, mixed>
     */
    private function isi(int $tugasId, array $formulir): array
    {
        return $this->surat()->isi($tugasId, $this->surat()->isianDari($this->bk, $formulir));
    }

    /**
     * Bentuk salinan pratinjau: isi ditambah kepala sekolah yang menjabat.
     *
     * @param  array<string, mixed>  $formulir
     * @return array<string, mixed>
     */
    private function salinan(int $tugasId, array $formulir): array
    {
        return [
            'versi_salinan' => 1,
            'jenis' => 'surat-tindak-lanjut',
            'isi' => $this->isi($tugasId, $formulir),
            'penanda_tangan' => ['nama' => 'Dra. Hafida, M.Pd.', 'nip' => '197501012000122001', 'jabatan' => 'Kepala Sekolah'],
        ];
    }

    /**
     * @param  array<string, mixed>  $formulir
     */
    private function html(int $tugasId, array $formulir): string
    {
        return $this->surat()->htmlDari($this->salinan($tugasId, $formulir), null, true);
    }

    /**
     * Teks surat tanpa tag dan dengan spasi dirapatkan, supaya label dan
     * isinya bisa diperiksa sebagai kalimat.
     */
    private function teks(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES)));
    }

    /**
     * @param  list<int|string>  $kunci
     * @return list<int|string>
     */
    private function urut(array $kunci): array
    {
        sort($kunci);

        return $kunci;
    }

    private function tugasTahap(int $tahap, StatusTindakLanjut $status): TindakLanjutPoin
    {
        return TindakLanjutPoin::query()->create([
            'siswa_id' => $this->siswa->id,
            'tahun_ajaran_id' => $this->tahunAjaran->id,
            'tahap' => $tahap,
            'total_saat_tercapai' => $tahap + 5,
            'tercapai_pada' => '2026-11-21',
            'status' => $status,
        ]);
    }

    private function aturSekolah(Ptk $kepala, string $tempat): void
    {
        $pengaturan = app(PengaturanSekolah::class);
        $pengaturan->nama_sekolah = 'SMA Negeri 1 Lasalimu';
        $pengaturan->npsn = '40201234';
        $pengaturan->alamat = 'Jl. Pendidikan No. 1';
        $pengaturan->kepala_sekolah_ptk_id = $kepala->id;
        $pengaturan->tempat_tanda_tangan = $tempat;
        $pengaturan->kop_instansi = ['PEMERINTAH PROVINSI SULAWESI TENGGARA', 'DINAS PENDIDIKAN DAN KEBUDAYAAN'];
        $pengaturan->save();
        $this->lupakanInstance();
    }

    private function lupakanInstance(): void
    {
        app()->forgetInstance(PengaturanSekolah::class);
        app()->forgetInstance(PetugasKesiswaan::class);
        app()->forgetInstance(PoinSiswa::class);
        app()->forgetInstance(SuratTindakLanjut::class);
    }

    /**
     * @param  callable(): mixed  $kerja
     */
    private function assertDitolak(string $field, string $pesan, callable $kerja): void
    {
        try {
            $kerja();
            $this->fail("Seharusnya ditolak dengan galat pada {$field}.");
        } catch (ValidationException $exception) {
            $this->assertSame([$field => [$pesan]], $exception->errors());
        }
    }
}
