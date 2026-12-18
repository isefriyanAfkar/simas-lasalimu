<?php

namespace App\Domains\Foundation\Enums;

/**
 * Aksi dokumen resmi yang dicatat di log aktivitas (kolom `event`).
 */
enum AksiDokumen: string
{
    case Disusun = 'dokumen_resmi_disusun';
    case IsianDiubah = 'dokumen_resmi_isian_diubah';
    case Diajukan = 'dokumen_resmi_diajukan';
    case Disetujui = 'dokumen_resmi_disetujui';
    case Ditolak = 'dokumen_resmi_ditolak';
    case Dicabut = 'dokumen_resmi_dicabut';

    public function label(): string
    {
        return match ($this) {
            self::Disusun => 'Dokumen resmi disusun',
            self::IsianDiubah => 'Isian dokumen resmi diubah',
            self::Diajukan => 'Dokumen resmi diajukan',
            self::Disetujui => 'Dokumen resmi disetujui',
            self::Ditolak => 'Dokumen resmi ditolak',
            self::Dicabut => 'Dokumen resmi dicabut',
        };
    }
}
