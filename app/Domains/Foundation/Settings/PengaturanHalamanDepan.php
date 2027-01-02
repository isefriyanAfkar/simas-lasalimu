<?php

namespace App\Domains\Foundation\Settings;

use Spatie\LaravelSettings\Settings;

/**
 * Isi halaman depan publik yang diisi operator. Hanya ditulis lewat
 * App\Domains\HalamanDepan\Services\PengaturanHalamanDepanService. Nama,
 * logo, kontak, dan kepala sekolah dibaca dari PengaturanSekolah.
 *
 * - slide1..3: tiga tempat tetap di hero. Slide 1 selalu tampil: tanpa judul
 *   diisi nama sekolah, dan tombolnya ditentukan sistem sehingga tidak punya
 *   isian tombol. Slide 2 dan 3 tanpa judul tidak tampil.
 * - *_foto: path di disk public, folder halaman-depan.
 * - sambutan_teks_kepsek_ptk_id dan sambutan_foto_kepsek_ptk_id bukan isian:
 *   kepala sekolah saat teks atau foto sambutan terakhir diubah. Bila
 *   berbeda dengan yang sekarang, isian itu tidak ditampilkan.
 * - pendaftaran_tanggal_mulai dan _selesai: teks Y-m-d, dibandingkan dengan
 *   tanggal menurut zona waktu sekolah.
 * - whatsapp: nomor WhatsApp sekolah berbentuk 62…, terpisah dari telepon di
 *   PengaturanSekolah; tautan wa.me dibentuk sistem.
 *
 * Docblock pada properti akan membuat spatie/laravel-settings berhenti
 * meng-cast menurut tipe properti, jadi catatan ditulis di sini.
 */
class PengaturanHalamanDepan extends Settings
{
    public ?string $slide1_judul;

    public ?string $slide1_teks;

    public ?string $slide1_foto;

    public ?string $slide1_foto_keterangan;

    public ?string $slide2_judul;

    public ?string $slide2_teks;

    public ?string $slide2_foto;

    public ?string $slide2_foto_keterangan;

    public ?string $slide2_tombol_teks;

    public ?string $slide2_tombol_tautan;

    public ?string $slide3_judul;

    public ?string $slide3_teks;

    public ?string $slide3_foto;

    public ?string $slide3_foto_keterangan;

    public ?string $slide3_tombol_teks;

    public ?string $slide3_tombol_tautan;

    public ?string $sambutan_teks;

    public ?int $sambutan_teks_kepsek_ptk_id;

    public ?string $sambutan_foto;

    public ?int $sambutan_foto_kepsek_ptk_id;

    public bool $pendaftaran_diaktifkan;

    public ?string $pendaftaran_tanggal_mulai;

    public ?string $pendaftaran_tanggal_selesai;

    public ?string $pendaftaran_keterangan;

    public ?string $pendaftaran_tautan;

    public ?string $pendaftaran_foto;

    public ?string $pendaftaran_foto_keterangan;

    public ?string $tautan_peta;

    public ?string $whatsapp;

    public ?string $jam_layanan;

    public static function group(): string
    {
        return 'halaman_depan';
    }
}
