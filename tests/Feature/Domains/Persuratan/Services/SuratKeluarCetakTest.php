<?php

namespace Tests\Feature\Domains\Persuratan\Services;

use App\Domains\Foundation\Services\DokumenResmiService;
use App\Domains\Foundation\Services\GambarQr;
use App\Domains\Persuratan\Models\SuratKeluar;
use App\Domains\Persuratan\Services\SuratKeluarCetak;
use App\Domains\Persuratan\Services\SuratKeluarService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use InvalidArgumentException;
use Tests\Support\MenyiapkanSuratKeluar;
use Tests\TestCase;

/**
 * SuratKeluarCetak: HTML dan PDF surat keluar umum dari pratinjau (DRAF)
 * dan dari salinan yang sudah disetujui. Hari ini 15 Januari 2026.
 */
class SuratKeluarCetakTest extends TestCase
{
    use LazilyRefreshDatabase;
    use MenyiapkanSuratKeluar;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('id');
        $this->siapkanSuratKeluar();
    }

    public function test_isi_berisi_html_ditampilkan_sebagai_teks_ter_escape(): void
    {
        $html = $this->htmlPratinjau($this->isianSurat([
            'isi' => "Halo <script>alert('x')</script> & <b>tebal</b>.",
            'hal' => 'Hal <i>miring</i>',
            'alamat_penerima' => "Yth. <u>Bapak</u>\ndi Tempat",
        ]));

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>tebal</b>', $html);
        $this->assertStringNotContainsString('<i>miring</i>', $html);
        $this->assertStringNotContainsString('<u>Bapak</u>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(&#039;x&#039;)&lt;/script&gt; &amp; &lt;b&gt;tebal&lt;/b&gt;.', $html);
        $this->assertStringContainsString('Hal &lt;i&gt;miring&lt;/i&gt;', $html);
        $this->assertStringContainsString('Yth. &lt;u&gt;Bapak&lt;/u&gt;<br />', $html);
    }

    public function test_paragraf_dipisah_baris_kosong_dan_baris_tunggal_menjadi_br(): void
    {
        $html = $this->htmlPratinjau($this->isianSurat(['isi' => "Paragraf satu.\n\nParagraf dua baris satu.\nBaris dua.\n\nParagraf tiga."]));

        $this->assertSame(3, preg_match_all('/<p class="isi-paragraf">/', $html));
        $this->assertStringContainsString('<p class="isi-paragraf">Paragraf satu.</p>', $html);
        $this->assertStringContainsString('<p class="isi-paragraf">Paragraf dua baris satu.<br />', $html);
        $this->assertStringContainsString('<p class="isi-paragraf">Paragraf tiga.</p>', $html);
    }

    public function test_surat_belum_bernomor_menampilkan_keterangan_nomor_dan_tanggal_diberikan_saat_diajukan(): void
    {
        $teks = $this->teks($this->htmlPratinjau($this->isianSurat()));

        $this->assertStringContainsString('Nomor : (nomor diberikan saat diajukan)', $teks);
        $this->assertStringContainsString('Lasalimu, (tanggal diberikan saat diajukan)', $teks);
    }

    public function test_pratinjau_draf_bertanda_draf_tanpa_qr_dan_tanpa_bingkai_qr(): void
    {
        $html = $this->htmlPratinjau($this->isianSurat());

        $this->assertStringContainsString('data-penanda="draf"', $html);
        $this->assertStringContainsString('DRAF — belum disetujui', $html);
        $this->assertStringNotContainsString('data-penanda="qr"', $html);
        $this->assertStringNotContainsString('class="blok-qr"', $html);
        $this->assertStringNotContainsString('Pindai untuk memeriksa keaslian dokumen', $html);
    }

    public function test_draf_tidak_memuat_qr_walau_gambar_qr_diberikan(): void
    {
        $salinan = $this->salinanPratinjau($this->isianSurat());

        $html = app(SuratKeluarCetak::class)->htmlDari($salinan, app(GambarQr::class)->png('https://simas.sekolah.id/verifikasi/x'), true);

        $this->assertStringNotContainsString('data-penanda="qr"', $html);
        $this->assertStringNotContainsString('data:image/png;base64', $html);
    }

    public function test_surat_disetujui_memuat_nomor_tanggal_isi_sifat_lampiran_dan_penanda_tangan_dari_salinan(): void
    {
        $html = $this->htmlDisetujui($this->isianSurat(['sifat' => 'segera']));
        $teks = $this->teks($html);

        $this->assertStringNotContainsString('data-penanda="draf"', $html);
        $this->assertStringContainsString('Nomor : 421.3/001/I/2026', $teks);
        $this->assertStringContainsString('Sifat : Segera', $teks);
        $this->assertStringContainsString('Lampiran : 1 berkas', $teks);
        $this->assertStringContainsString('Hal : Undangan rapat dinas', $teks);
        $this->assertStringContainsString('Lasalimu, 15 Januari 2026', $teks);
        $this->assertStringContainsString('Kepada Yth.', $teks);
        $this->assertStringContainsString('Yth. Kepala Dinas Pendidikan di Tempat', $teks);
        $this->assertStringContainsString('Dengan hormat,', $teks);
        $this->assertStringContainsString('Kepala Sekolah', $teks);
        $this->assertStringContainsString('Hafida', $teks);
        $this->assertStringContainsString('NIP. 196501011990031001', $teks);
        $this->assertStringContainsString('SMA Negeri 1 Lasalimu', $teks);
        $this->assertStringContainsString('PEMERINTAH PROVINSI SULAWESI TENGGARA', $html);
    }

    public function test_lampiran_kosong_ditulis_strip(): void
    {
        $teks = $this->teks($this->htmlDisetujui($this->isianSurat(['lampiran' => ''])));

        $this->assertStringContainsString('Lampiran : -', $teks);
    }

    public function test_surat_disetujui_memuat_gambar_qr_sungguhan_di_bawah_nip(): void
    {
        $html = $this->htmlDisetujui($this->isianSurat());

        $this->assertSame(1, preg_match('/<img src="data:image\/png;base64,([A-Za-z0-9+\/=]+)" alt="" data-penanda="qr">/', $html, $cocok));
        $png = (string) base64_decode($cocok[1], true);
        $this->assertStringStartsWith("\x89PNG", $png);
        $this->assertGreaterThan(200, strlen($png));
        $this->assertStringContainsString('Pindai untuk memeriksa keaslian dokumen', $html);
        $this->assertLessThan(strpos($html, 'data-penanda="qr"'), strpos($html, 'NIP. 196501011990031001'));
    }

    public function test_nip_kepala_sekolah_kosong_ditulis_strip(): void
    {
        $this->kepala->update(['nip' => null]);
        $salinan = $this->salinanPratinjau($this->isianSurat());
        $this->assertNull($salinan['penanda_tangan']['nip']);

        $html = app(SuratKeluarCetak::class)->htmlDari($salinan, null, true);

        $this->assertStringContainsString('NIP. -', $this->teks($html));
    }

    public function test_surat_final_tanpa_persetujuan_ditolak(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(SuratKeluarCetak::class)->htmlDari($this->salinanPratinjau($this->isianSurat()), 'data:image/png;base64,QR', false);
    }

    public function test_blok_tanda_tangan_tidak_terpotong_antar_halaman(): void
    {
        $html = $this->htmlDisetujui($this->isianSurat());

        $this->assertMatchesRegularExpression('/table\.tanda-tangan\s*\{[^}]*page-break-inside:\s*avoid/', $html);
    }

    public function test_surat_panjang_berlanjut_ke_halaman_berikutnya_dengan_tanda_tangan_utuh(): void
    {
        $paragraf = str_repeat('Kalimat panjang untuk menguji pemisahan halaman surat keluar umum. ', 12);
        $isi = implode("\n\n", array_fill(0, 12, trim($paragraf)));
        $salinan = $this->salinanDisetujui($this->isianSurat(['isi' => $isi]));
        $qr = app(GambarQr::class)->png('https://simas.sekolah.id/verifikasi/x');

        $pdf = app(SuratKeluarCetak::class)->pdfDari($salinan, $qr, false);

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThanOrEqual(2, preg_match_all('/\/Type\s*\/Page\b(?!s)/', $pdf));
    }

    public function test_pdf_surat_pendek_adalah_satu_halaman_a4_valid(): void
    {
        $pdf = app(SuratKeluarCetak::class)->pdfDari($this->salinanPratinjau($this->isianSurat()), null, true);

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertSame(1, preg_match_all('/\/Type\s*\/Page\b(?!s)/', $pdf));
        $this->assertStringContainsString('595.28', $pdf);
    }

    public function test_pdf_surat_disetujui_dengan_isi_pendek_adalah_satu_halaman_termasuk_qr(): void
    {
        $kalimat = 'Sehubungan dengan pelaksanaan kegiatan pembelajaran di sekolah kami pada semester ini, kami memohon kesediaan Bapak atau Ibu untuk hadir dan memberikan masukan yang membangun demi kemajuan peserta didik.';
        $isi = implode("\n\n", [
            $kalimat.' '.$kalimat,
            $kalimat.' '.$kalimat,
            $kalimat.' '.$kalimat.' Demikian surat ini kami sampaikan, atas perhatian Bapak atau Ibu kami ucapkan terima kasih.',
        ]);
        $qr = app(GambarQr::class)->png('https://simas.sekolah.id/verifikasi/kode-uji');

        $pdf = app(SuratKeluarCetak::class)->pdfDari($this->salinanDisetujui($this->isianSurat(['isi' => $isi])), $qr, false);

        $this->assertSame(1, preg_match_all('/\/Type\s*\/Page\b(?!s)/', $pdf));
    }

    public function test_paragraf_terakhir_dan_blok_tanda_tangan_satu_pembungkus_yang_tidak_terpotong(): void
    {
        $html = $this->htmlDisetujui($this->isianSurat(['isi' => "Paragraf satu.\n\nParagraf dua.\n\nParagraf terakhir."]));

        $this->assertMatchesRegularExpression('/\.penutup\s*\{[^}]*page-break-inside:\s*avoid/', $html);
        $this->assertSame(1, preg_match('/<div class="penutup">(.*?)<\/div>\s*<\/body>/s', $html, $cocok));
        $this->assertStringContainsString('Paragraf terakhir.', $cocok[1]);
        $this->assertStringNotContainsString('Paragraf dua.', $cocok[1]);
        $this->assertStringContainsString('class="tanda-tangan"', $cocok[1]);
        $this->assertStringContainsString('data-penanda="qr"', $cocok[1]);
    }

    /**
     * @param  array<string, mixed>  $isian
     */
    private function htmlPratinjau(array $isian): string
    {
        return app(SuratKeluarCetak::class)->htmlDari($this->salinanPratinjau($isian), null, true);
    }

    /**
     * @param  array<string, mixed>  $isian
     */
    private function htmlDisetujui(array $isian): string
    {
        $qr = app(GambarQr::class)->png('https://simas.sekolah.id/verifikasi/kode-uji');

        return app(SuratKeluarCetak::class)->htmlDari($this->salinanDisetujui($isian), $qr, false);
    }

    /**
     * @param  array<string, mixed>  $isian
     * @return array<string, mixed>
     */
    private function salinanPratinjau(array $isian): array
    {
        $surat = app(SuratKeluarService::class)->susun($this->petugas, $isian);

        return app(DokumenResmiService::class)->pratinjau($this->dokumenDari($surat))->salinan;
    }

    /**
     * Salinan beku sesudah diajukan (bernomor) dan disetujui kepala sekolah.
     *
     * @param  array<string, mixed>  $isian
     * @return array<string, mixed>
     */
    private function salinanDisetujui(array $isian): array
    {
        $surat = app(SuratKeluarService::class)->ajukan($this->petugas, app(SuratKeluarService::class)->susun($this->petugas, $isian));
        $this->setujuiSebagaiKepala($surat);
        $dokumen = app(DokumenResmiService::class);
        $baris = SuratKeluar::query()->findOrFail($surat->id);
        $persetujuan = $dokumen->persetujuanSah($this->dokumenDari($baris));

        return $dokumen->salinanTerverifikasi($persetujuan);
    }

    private function teks(string $html): string
    {
        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES)));
    }
}
