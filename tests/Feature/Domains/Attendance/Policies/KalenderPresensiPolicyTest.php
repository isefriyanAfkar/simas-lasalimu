<?php

namespace Tests\Feature\Domains\Attendance\Policies;

use App\Domains\Attendance\Models\HariLibur;
use App\Domains\Attendance\Models\PengecualianWaktuPresensi;
use App\Domains\Attendance\Models\WaktuPresensi;
use App\Domains\Foundation\Models\User;
use Database\Seeders\PeranDanIzinSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Attendance times, holidays and time exceptions: super_admin and operator
 * manage them; anyone else may not even see them.
 */
class KalenderPresensiPolicyTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PeranDanIzinSeeder::class);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function roles(): array
    {
        return [
            'super_admin' => ['superAdmin'],
            'operator' => ['operator'],
        ];
    }

    #[DataProvider('roles')]
    public function test_super_admin_and_operator_manage_the_attendance_calendar(string $state): void
    {
        $user = User::factory()->{$state}()->create();
        $waktu = WaktuPresensi::query()->firstOrFail();
        $libur = HariLibur::factory()->create();
        $pengecualian = PengecualianWaktuPresensi::factory()->create();

        $this->assertTrue($user->can('viewAny', WaktuPresensi::class));
        $this->assertTrue($user->can('update', $waktu));

        foreach ([$libur, $pengecualian] as $record) {
            $this->assertTrue($user->can('viewAny', $record::class));
            $this->assertTrue($user->can('view', $record));
            $this->assertTrue($user->can('create', $record::class));
            $this->assertTrue($user->can('update', $record));
            $this->assertTrue($user->can('delete', $record));
        }
    }

    public function test_a_user_without_a_role_may_do_nothing(): void
    {
        $user = User::factory()->create();
        $waktu = WaktuPresensi::query()->firstOrFail();
        $libur = HariLibur::factory()->create();
        $pengecualian = PengecualianWaktuPresensi::factory()->create();

        $this->assertFalse($user->can('viewAny', WaktuPresensi::class));
        $this->assertFalse($user->can('update', $waktu));

        foreach ([$libur, $pengecualian] as $record) {
            $this->assertFalse($user->can('viewAny', $record::class));
            $this->assertFalse($user->can('view', $record));
            $this->assertFalse($user->can('create', $record::class));
            $this->assertFalse($user->can('update', $record));
            $this->assertFalse($user->can('delete', $record));
        }
    }
}
