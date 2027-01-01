<?php

use App\Domains\People\Services\ImportSiswaService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * One cron line on the server runs `schedule:run` every minute (see
 * docs/pemasangan-hostinger.md). It starts the queue worker, which handles
 * the queued import jobs and stops when the queue is empty; while one
 * worker still runs, the next minute starts none. The mutex expires after
 * BATAS_MACET_DETIK (30 minutes), the same limit after which an import is
 * marked stuck, so a worker killed by the server never blocks the queue for
 * longer than that.
 *
 * A worker that is still busy after 30 minutes (several imports in a row)
 * loses its mutex too, and the next minute may start a second worker. That
 * is accepted: the database queue reserves each job under a row lock, so no
 * job runs twice, and imports wait for each other on the identity locks
 * (KunciIdentitas).
 */
Schedule::command('queue:work', ['--stop-when-empty', '--tries=1', '--timeout='.ImportSiswaService::BATAS_WAKTU_JOB])
    ->everyMinute()
    ->withoutOverlapping(intdiv(ImportSiswaService::BATAS_MACET_DETIK, 60))
    ->runInBackground();

/*
 * The cleanup takes seconds. Its mutex expires after 10 minutes instead of
 * the default 24 hours, so a run killed by the server holds back the
 * cleanup for at most two turns.
 */
Schedule::command('simas:bersihkan-import')
    ->everyFiveMinutes()
    ->withoutOverlapping(10);

/*
 * Penerapan izin dan sakit dari wali kelas: setiap 15 menit, supaya tanggal
 * mendatang menjadi presensi pada harinya dan yang gagal dicoba lagi.
 * simas:tutup-presensi juga memanggilnya sebelum menutup. Aman diulang:
 * hanya tanggal yang belum diterapkan yang diproses, di bawah kunci barisnya.
 * Mutex-nya kedaluwarsa sesudah 10 menit.
 */
Schedule::command('simas:terapkan-permohonan')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10);

/*
 * Closing the attendance days: every 15 minutes, so a day closes soon after
 * its leaving limit (which differs per group and per date), and days missed
 * while the cron was down are caught up. A run takes seconds; its mutex
 * expires after 10 minutes, so a run killed by the server holds back the
 * next one at most once. Two runs at once would be safe anyway: each day is
 * closed in a transaction that first inserts its unique penutupan_presensi
 * row.
 */
Schedule::command('simas:tutup-presensi')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10);

/*
 * Penutupan jurnal mengajar: setiap 15 menit, untuk tanggal yang sudah
 * lewat (jam tidak terisi, alpa, dan bolos presensi kelas), dan tanggal
 * yang terlewat saat cron mati ikut ditutup. Mutex-nya kedaluwarsa sesudah
 * 10 menit, seperti penutupan presensi. Dua proses sekaligus tetap aman:
 * setiap tanggal ditutup dalam transaksi yang lebih dulu menyisipkan baris
 * unik penutupan_jurnal.
 */
Schedule::command('simas:tutup-jurnal')
    ->everyFifteenMinutes()
    ->withoutOverlapping(10);

/*
 * Hitung ulang poin otomatis (alpa, terlambat, bolos): sekali sehari pukul
 * 01:30, sesudah simas:tutup-jurnal menutup tanggal kemarin (penutupan
 * jurnal mengubah bolos dan alpa), untuk 7 hari terakhir. Ini jaring
 * pengaman bagi pendengar sinkron yang gagal atau koreksi tanpa event;
 * setiap tanggal yang sama dihitung ulang dengan aman karena hasilnya
 * idempoten. Mutex-nya kedaluwarsa sesudah 60 menit, jadi lari yang
 * dihentikan server menahan lari berikutnya paling lama sampai itu.
 */
Schedule::command('simas:hitung-ulang-poin')
    ->dailyAt('01:30')
    ->withoutOverlapping(60);
