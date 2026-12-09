<?php

namespace App\Domains\Foundation\Services;

use RuntimeException;

/**
 * Dilempar PemrosesFoto kalau foto tidak bisa diterima. Pesannya aman
 * ditampilkan kepada pengunggah.
 */
class FotoTidakSah extends RuntimeException {}
