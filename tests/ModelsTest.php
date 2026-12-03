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

    public function testAPickerBeforeTheListArrivesHasNoModelsRatherThanInventingOne(): void
    {
        self::assertSame([], (new AcpModels())->models());
    }
}
