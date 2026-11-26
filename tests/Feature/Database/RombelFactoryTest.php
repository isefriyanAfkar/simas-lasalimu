<?php

namespace Tests\Feature\Database;

use App\Domains\Academic\Models\Rombel;
use Tests\TestCase;

/**
 * RombelFactory names its rombel Z00, Z01, ... ZZZ (Z and two base-36
 * characters), always 3 characters and so always a valid penanda, and never
 * one a test names itself (tests use letters, numbers below 100, or names
 * not starting with Z). After ZZZ it starts again at Z00; the school years
 * from the factory are unique, so two rombel of the same school year and
 * tingkat never share a penanda.
 */
class RombelFactoryTest extends TestCase
{
    public function test_two_thousand_penanda_in_a_row_are_valid_and_start_with_z(): void
    {
        $penanda = Rombel::factory()->count(2000)->make(['tahun_ajaran_id' => 0])->pluck('penanda')->all();

        foreach ($penanda as $satu) {
            $this->assertMatchesRegularExpression('/^[A-Z0-9]{1,3}$/', $satu);
            $this->assertMatchesRegularExpression('/^Z[0-9A-Z]{2}$/', $satu);
        }

        $this->assertCount(36 * 36, array_unique(array_slice($penanda, 0, 36 * 36)));
    }
}
