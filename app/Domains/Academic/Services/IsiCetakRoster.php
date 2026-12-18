<?php

namespace App\Domains\Academic\Services;

/**
 * Isi cetak satu versi roster tanpa HTML (DokumenRoster::untuk), digambar
 * templat cetak/roster lewat PdfRoster sebagai satu tabel seminggu. Huruf
 * besar dan gaya lain diatur di templat, bukan di sini.
 *
 * - kop: logo instansi (kiri) dan logo sekolah (kanan) sebagai path file
 *   atau null, baris kop instansi, nama sekolah, dan keterangan (alamat ·
 *   NPSN).
 * - tingkat: nama tingkat ("X") dan rombelnya, urut kolom; tanpa kolom
 *   Pilihan.
 * - minggu: per hari, baris pemisah (label dan pukul) atau jam (nomor
 *   Romawi, pukul, dan petak PetakRoster). Isi pelajaran "D3" (kode huruf
 *   cetak dan nomor guru), kelompok "BIO 2 (25)" (kode mapel, nomor
 *   kelompok, dan nomor guru), Kegiatan hanya kode mapel SIMAS-nya ("P5").
 * - kodeMapel: kode cetak => nama mapel; guru: nomor guru (ptk.kode) =>
 *   nama lengkap (nomor berupa angka menjadi kunci int di PHP).
 * - keterangan: jenis petak berwarna yang ada (kelompok dan kegiatan) per
 *   nomor tingkat, untuk keterangan di bawah tabel.
 * - qr: gambar QR verifikasi (data URI PNG) yang mengisi kotak QR di
 *   dekat tanda tangan, hanya untuk dokumen yang sudah disetujui; null
 *   berarti kotak dibiarkan kosong.
 * - draf: menandai cetakan "DRAF — belum disetujui" (versi roster yang
 *   belum terbit, atau pratinjau dokumen yang belum disetujui).
 *
 * @phpstan-import-type BarisPetak from PetakRoster
 */
final readonly class IsiCetakRoster
{
    /**
     * @param  array{logo_kiri: ?string, logo_kanan: ?string, baris: list<string>, nama_sekolah: string, keterangan: string}  $kop
     * @param  array<int|string, string>  $guru
     * @param  array{tempat: string, tanggal: string, jabatan: string, nama: string, nip: ?string}  $tandaTangan
     * @param  list<array{nama: string, rombel: list<string>}>  $tingkat
     * @param  list<array{nama: string, baris: list<BarisPetak>}>  $minggu
     * @param  array<string, string>  $kodeMapel
     * @param  list<array{jenis: 'kelompok'|'kegiatan', tingkat: int}>  $keterangan
     */
    public function __construct(
        public array $kop,
        public string $judul,
        public string $subjudul,
        public array $guru,
        public array $tandaTangan,
        public array $tingkat,
        public array $minggu,
        public array $kodeMapel,
        public array $keterangan,
        public ?string $qr = null,
        public bool $draf = false,
    ) {}

    /**
     * Isi yang dibekukan sebagai bagian salinan dokumen resmi: pohon
     * skalar (teks, bilangan bulat, ya/tidak, larik) tanpa logo (path
     * logo tidak ikut; logo diambil dari Pengaturan Sekolah saat
     * menggambar), tanpa QR dan tanda draf (ditentukan saat cetak), dan
     * tanda tangan hanya tempatnya (nama, NIP, jabatan, dan tanggal
     * berasal dari penanda tangan persetujuan, bukan dari isi). Daftar
     * guru dan kode mapel disimpan sebagai pasangan kode dan nama, supaya
     * kode berupa angka tidak berubah menjadi daftar.
     *
     * @return array<string, mixed>
     */
    public function keArray(): array
    {
        return [
            'kop' => [
                'baris' => $this->kop['baris'],
                'nama_sekolah' => $this->kop['nama_sekolah'],
                'keterangan' => $this->kop['keterangan'],
            ],
            'judul' => $this->judul,
            'subjudul' => $this->subjudul,
            'guru' => self::keDaftarPasangan($this->guru),
            'tempat' => $this->tandaTangan['tempat'],
            'tingkat' => $this->tingkat,
            'minggu' => $this->minggu,
            'kode_mapel' => self::keDaftarPasangan($this->kodeMapel),
            'keterangan' => $this->keterangan,
        ];
    }

    /**
     * Membentuk kembali isi cetak dari bentuk keArray(), dengan penanda
     * tangan dan tanggalnya dari persetujuan (atau penanda tangan yang
     * menjabat untuk pratinjau), logo dari Pengaturan Sekolah saat ini,
     * dan QR bila dokumen sudah disetujui.
     *
     * @param  array<string, mixed>  $isi
     * @param  array{nama: string, nip: ?string, jabatan: string, tanggal: string}  $penandaTangan
     */
    public static function dariArray(array $isi, array $penandaTangan, ?string $logoKiri, ?string $logoKanan, ?string $qr, bool $draf): self
    {
        /** @var array{baris: list<string>, nama_sekolah: string, keterangan: string} $kop */
        $kop = $isi['kop'];
        /** @var list<array{kode: string, nama: string}> $guru */
        $guru = $isi['guru'];
        /** @var list<array{kode: string, nama: string}> $kodeMapel */
        $kodeMapel = $isi['kode_mapel'];
        /** @var list<array{nama: string, rombel: list<string>}> $tingkat */
        $tingkat = $isi['tingkat'];
        /** @var list<array{nama: string, baris: list<BarisPetak>}> $minggu */
        $minggu = $isi['minggu'];
        /** @var list<array{jenis: 'kelompok'|'kegiatan', tingkat: int}> $keterangan */
        $keterangan = $isi['keterangan'];

        return new self(
            kop: ['logo_kiri' => $logoKiri, 'logo_kanan' => $logoKanan, ...$kop],
            judul: (string) $isi['judul'],
            subjudul: (string) $isi['subjudul'],
            guru: self::dariDaftarPasangan($guru),
            tandaTangan: [
                'tempat' => (string) $isi['tempat'],
                'tanggal' => $penandaTangan['tanggal'],
                'jabatan' => $penandaTangan['jabatan'],
                'nama' => $penandaTangan['nama'],
                'nip' => $penandaTangan['nip'],
            ],
            tingkat: $tingkat,
            minggu: $minggu,
            kodeMapel: self::dariDaftarPasangan($kodeMapel),
            keterangan: $keterangan,
            qr: $qr,
            draf: $draf,
        );
    }

    /**
     * @param  array<int|string, string>  $daftar
     * @return list<array{kode: string, nama: string}>
     */
    private static function keDaftarPasangan(array $daftar): array
    {
        $pasangan = [];

        foreach ($daftar as $kode => $nama) {
            $pasangan[] = ['kode' => (string) $kode, 'nama' => $nama];
        }

        return $pasangan;
    }

    /**
     * @param  list<array{kode: string, nama: string}>  $pasangan
     * @return array<int|string, string>
     */
    private static function dariDaftarPasangan(array $pasangan): array
    {
        $daftar = [];

        foreach ($pasangan as $satu) {
            $daftar[$satu['kode']] = $satu['nama'];
        }

        return $daftar;
    }
}
