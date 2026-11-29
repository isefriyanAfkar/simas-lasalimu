<?php

namespace App\Domains\Attendance\Enums;

/**
 * The kind of attendance a scan belongs to. Only the school gate for now;
 * activity and class attendance will add their own kinds.
 */
enum JenisPresensi: string
{
    case Gerbang = 'gerbang';
}
