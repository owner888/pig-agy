<?php

declare(strict_types=1);

namespace PigAgy;

use DateTimeImmutable;
use Pig\CodingAgent\Usage\UsageGroup;
use Pig\CodingAgent\Usage\UsageMeter;
use Pig\CodingAgent\Usage\UsageReport;
use Pig\Tui\Process;
use RuntimeException;

/** Official CLI quota command. No internal requests, credential reads or background polling. */
final class AgyUsage
{
    public static function fetch(): UsageReport
    {
        [$exit, $stdout, , $truncated] = Process::runAsync([getenv('AGY_BIN') ?: 'agy', 'usage', '--json'], 20.0, maxBuffer: 1024 * 1024);
        if ($exit !== 0 || $truncated) {
            throw new RuntimeException('Official agy usage failed (exit ' . $exit . ')');
        }
        return self::parse($stdout);
    }

    public static function parse(string $json): UsageReport
    {
        $reply = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        if (($reply['status'] ?? null) !== 'SUCCESS' || !is_array($reply['command']['data']['groups'] ?? null)) {
            throw new RuntimeException('Official agy usage did not return quota groups');
        }
        $groups = [];
        foreach ($reply['command']['data']['groups'] as $group) {
            if (!is_array($group) || !is_string($group['name'] ?? null) || !is_array($group['buckets'] ?? null)) {
                throw new RuntimeException('Invalid official agy quota group');
            }
            $meters = [];
            foreach ($group['buckets'] as $bucket) {
                $remaining = $bucket['remaining_fraction'] ?? null;
                if (!is_string($bucket['name'] ?? null) || (!is_float($remaining) && !is_int($remaining)) || $remaining < 0 || $remaining > 1) {
                    throw new RuntimeException('Invalid official agy quota bucket');
                }
                $reset = null;
                if (is_string($bucket['reset_time'] ?? null) && $bucket['reset_time'] !== '') {
                    $time = new DateTimeImmutable($bucket['reset_time']);
                    // The CLI reports the Unix epoch for a pool without a known reset.
                    if ($time->getTimestamp() !== 0) {
                        $reset = $time;
                    }
                }
                $short = match ($bucket['window'] ?? null) {
                    '5h' => '5h',
                    'weekly' => 'wk',
                    'monthly' => 'mo',
                    default => null,
                };
                $meters[] = new UsageMeter($bucket['name'], (float) $remaining, $reset, short: $short);
            }
            if ($meters !== []) {
                $groups[] = new UsageGroup($meters, $group['name']);
            }
        }
        return $groups === [] ? UsageReport::note('Official CLI returned no quota buckets.') : new UsageReport($groups);
    }
}
