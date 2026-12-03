<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PigAgy\AcpContextUsage;
use PigAgy\AgyUsage;

final class UsageTest extends TestCase
{
    public function testOfficialQuotaGroupsUseActualFractionsAndUnknownResetIsNotEpoch(): void
    {
        $report = AgyUsage::parse(json_encode([
            'status' => 'SUCCESS',
            'command' => ['name' => 'usage', 'data' => ['groups' => [
                ['name' => 'Fixture model pool', 'buckets' => [
                    ['name' => 'Five Hour Limit Remaining', 'window' => '5h', 'remaining_fraction' => 0.72, 'reset_time' => '2030-01-01T12:00:00Z'],
                    ['name' => 'Weekly Limit Remaining', 'window' => 'weekly', 'remaining_fraction' => 1, 'reset_time' => '1970-01-01T00:00:00Z'],
                ]],
            ]]],
        ], JSON_THROW_ON_ERROR));
        self::assertNull($report->plan);
        self::assertCount(1, $report->groups);
        self::assertSame('Fixture model pool', $report->groups[0]->name);
        $meters = $report->groups[0]->meters;
        self::assertSame(0.72, $meters[0]->remaining);
        self::assertSame('5h', $meters[0]->short);
        self::assertSame('2030-01-01T12:00:00+00:00', $meters[0]->resetsAt->format(DATE_ATOM));
        self::assertSame(1.0, $meters[1]->remaining);
        self::assertSame('wk', $meters[1]->short);
        self::assertNull($meters[1]->resetsAt);
    }

    public function testQuotaRefusalDoesNotInventAReport(): void
    {
        $this->expectException(RuntimeException::class);
        AgyUsage::parse('{"status":"ERROR","response":"fixture refusal"}');
    }

    public function testContextUsageIsSeparateFromAccountQuotaAndUnknownCostStaysUnknown(): void
    {
        $usage = AcpContextUsage::fromUpdate(['used' => 1200, 'size' => 200000]);
        self::assertNotNull($usage);
        self::assertSame('0.6%/200k', $usage->line());
        self::assertSame('ACP context: 1,200/200,000 (0.6%)', $usage->label());
        self::assertSame(['used' => 1200, 'size' => 200000], $usage->toArray());
        self::assertNull(AcpContextUsage::fromUpdate(['used' => 100, 'size' => 0]));
        self::assertNull(AcpContextUsage::fromUpdate(['used' => -1, 'size' => 200000]));
        $cost = AcpContextUsage::fromUpdate(['used' => 1200, 'size' => 200000, 'cost' => ['amount' => 0, 'currency' => 'USD']]);
        self::assertSame('0.6%/200k · 0 USD', $cost->line());
    }
}
