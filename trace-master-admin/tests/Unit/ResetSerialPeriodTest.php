<?php

namespace Tests\Unit;

use App\Support\ResetSerialPeriod;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ResetSerialPeriodTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.timezone' => 'UTC']);
        Carbon::setTestNow('2026-05-16 14:30:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[DataProvider('normalizeProvider')]
    public function test_normalize_maps_reset_policy(string $input, string $expected): void
    {
        $this->assertSame($expected, ResetSerialPeriod::normalize($input));
    }

    public static function normalizeProvider(): array
    {
        return [
            ['none', 'none'],
            ['never', 'none'],
            ['', 'none'],
            ['MONTHLY', 'monthly'],
            ['yearly', 'yearly'],
            ['WEEKLY', 'weekly'],
        ];
    }

    public function test_period_start_for_weekly_monthly_and_yearly(): void
    {
        // 2026-05-16 is Saturday; week starts Monday 2026-05-11
        $this->assertSame(
            '2026-05-11 00:00:00',
            ResetSerialPeriod::periodStartAt('weekly')?->format('Y-m-d H:i:s')
        );
        $this->assertSame(
            '2026-05-01 00:00:00',
            ResetSerialPeriod::periodStartAt('monthly')?->format('Y-m-d H:i:s')
        );
        $this->assertSame(
            '2026-01-01 00:00:00',
            ResetSerialPeriod::periodStartAt('yearly')?->format('Y-m-d H:i:s')
        );
        $this->assertNull(ResetSerialPeriod::periodStartAt('none'));
    }

    public function test_for_storage_maps_to_allowed_enum_values(): void
    {
        $this->assertSame('none', ResetSerialPeriod::forStorage(null));
        $this->assertSame('weekly', ResetSerialPeriod::forStorage('weekly'));
        $this->assertSame('none', ResetSerialPeriod::forStorage('invalid'));
    }
}
