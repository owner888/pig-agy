<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PigAgy\AcpModels;

/** The official CLI's model list, which `/model` offers directly. */
final class ModelsTest extends TestCase
{
    public function testOnlyIdAndLabelRowsAreTakenFromTheClisOutput(): void
    {
        $stdout = "Fetching available models...\n"
            . "gemini-4-neon-high\tGemini 4 Neon (High)\n"
            . "\n"
            . "claude-opus-5-5-low\tClaude Opus 5.5 (Low)\n"
            . "not a model row\n"
            . "bad id\tName\n";

        self::assertSame([
            ['id' => 'gemini-4-neon-high', 'label' => 'Gemini 4 Neon (High)'],
            ['id' => 'claude-opus-5-5-low', 'label' => 'Claude Opus 5.5 (Low)'],
        ], AcpModels::parse($stdout));
    }

    public function testTheListIsCachedAndRefreshIsExplicit(): void
    {
        $calls = 0;
        $models = new AcpModels(static function () use (&$calls): string {
            $calls++;
            return "fixture-model\tFixture Model\n";
        });
        self::assertSame(['fixture-model'], array_column($models->models(), 'id'));
        self::assertSame(['fixture-model'], array_column($models->models(), 'id'));
        self::assertSame(1, $calls, 'one subprocess, however often the picker opens');

        $fail = false;
        $models = new AcpModels(static function () use (&$fail): string {
            if ($fail) {
                throw new RuntimeException('fixture failure');
            }
            return "fixture-model\tFixture Model\n";
        });
        self::assertSame(['fixture-model'], array_column($models->models(), 'id'));
        $fail = true;
        try {
            $models->refresh();
            self::fail('Expected refresh failure');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Could not load', $error->getMessage());
        }
        self::assertSame(['fixture-model'], array_column($models->models(), 'id'), 'keep the previous successful list');
        $calls = 0;
        $broken = new AcpModels(static function () use (&$calls): string {
            $calls++;
            if ($calls === 1) {
                throw new RuntimeException('fixture failure');
            }
            return "recovered\tRecovered\n";
        });
        try {
            $broken->models();
            self::fail('Expected catalogue failure');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Could not load', $error->getMessage());
        }
        self::assertSame([], $broken->models());
        self::assertSame(1, $calls, 'no automatic retry');
        self::assertSame(['recovered'], array_column($broken->refresh(), 'id'));
        self::assertSame(2, $calls);
    }
}
