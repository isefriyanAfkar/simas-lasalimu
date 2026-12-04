<?php

namespace App\Domains\Academic\Services;

/**
 * The holidays the lesson schedule needs, without Academic depending on the
 * domain that keeps them. Attendance fills it
 * (App\Domains\Attendance\Services\HariLiburUntukPelajaran, bound in
 * AppServiceProvider).
 */
interface HariLiburPelajaran
{
    /**
     * The name of a holiday on $tanggal (Y-m-d), of any kind: for everyone,
     * for students only or for staff only. Without teachers nobody teaches
     * or fills the class journal, so every holiday stops the lessons. Null
     * when $tanggal is not a holiday.
     */
    public function liburPada(string $tanggal): ?string;
}
