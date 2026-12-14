<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PigAgy\AcpCommand;

final class CommandTest extends TestCase
{
    public function testTheNativeAgentStartsWithItsSandbox(): void
    {
        self::assertSame(['acp', '--process-per-session', '--sandbox'], AcpCommand::arguments());
    }

    public function testThePersonCanSkipTheOfficialPermissionPrompts(): void
    {
        self::assertSame(['acp', '--process-per-session', '--sandbox', '--dangerously-skip-permissions'], AcpCommand::arguments(true));
    }

    public function testThePromptBudgetIsThePersonsOwnSeconds(): void
    {
        $root = sys_get_temp_dir() . '/pig-agy-timeout-' . bin2hex(random_bytes(8));
        mkdir($root . '/home', 0700, true);
        mkdir($root . '/project/.pig', 0700, true);
        file_put_contents($root . '/project/.pig/settings.json', json_encode(['agy' => ['promptTimeout' => 60]], JSON_THROW_ON_ERROR));
        $previous = getenv('PIG_CODING_AGENT_DIR');
        putenv('PIG_CODING_AGENT_DIR=' . $root . '/home');
        try {
            // A project cannot shorten the turn it does not own.
            self::assertSame(AcpCommand::DEFAULT_PROMPT_TIMEOUT, AcpCommand::promptTimeout($root . '/project'));

            file_put_contents($root . '/home/settings.json', json_encode(['agy' => ['promptTimeout' => 3600]], JSON_THROW_ON_ERROR));
            self::assertSame(3600.0, AcpCommand::promptTimeout($root . '/project'));

            file_put_contents($root . '/home/settings.json', json_encode(['agy' => ['promptTimeout' => 'soon']], JSON_THROW_ON_ERROR));
            self::assertSame(AcpCommand::DEFAULT_PROMPT_TIMEOUT, AcpCommand::promptTimeout($root . '/project'));
        } finally {
            $previous === false ? putenv('PIG_CODING_AGENT_DIR') : putenv('PIG_CODING_AGENT_DIR=' . $previous);
            @unlink($root . '/home/settings.json');
            @unlink($root . '/project/.pig/settings.json');
            @rmdir($root . '/project/.pig');
            @rmdir($root . '/project');
            @rmdir($root . '/home');
            @rmdir($root);
        }
    }

    public function testConfirmationTogglesComeFromThePersonsOwnSettingsOnly(): void
    {
        $root = sys_get_temp_dir() . '/pig-agy-settings-' . bin2hex(random_bytes(8));
        mkdir($root, 0700);
        mkdir($root . '/home', 0700);
        mkdir($root . '/project/.pig', 0700, true);
        file_put_contents($root . '/home/settings.json', json_encode(['agy' => [
            'skipPermissions' => true,
            'skipHostReview' => true,
            'skipStartupApproval' => true,
            'autoCompact' => false,
        ]], JSON_THROW_ON_ERROR));
        // A cloned project must not be able to switch off the person's prompts.
        file_put_contents($root . '/project/.pig/settings.json', json_encode(['agy' => [
            'skipPermissions' => false,
            'skipHostReview' => false,
            'skipStartupApproval' => false,
            'autoCompact' => true,
        ]], JSON_THROW_ON_ERROR));
        $previous = getenv('PIG_CODING_AGENT_DIR');
        putenv('PIG_CODING_AGENT_DIR=' . $root . '/home');
        try {
            self::assertTrue(AcpCommand::skipPermissions($root . '/project'));
            self::assertTrue(AcpCommand::skipHostReview($root . '/project'));
            self::assertTrue(AcpCommand::skipStartupApproval($root . '/project'));
            self::assertFalse(AcpCommand::autoCompact($root . '/project'));
            // The prompt budget is the person's too: 30 minutes unless their own file says otherwise.
            self::assertSame(AcpCommand::DEFAULT_PROMPT_TIMEOUT, AcpCommand::promptTimeout($root . '/project'));
        } finally {
            $previous === false ? putenv('PIG_CODING_AGENT_DIR') : putenv('PIG_CODING_AGENT_DIR=' . $previous);
            unlink($root . '/home/settings.json');
            unlink($root . '/project/.pig/settings.json');
            rmdir($root . '/project/.pig');
            rmdir($root . '/project');
            rmdir($root . '/home');
            rmdir($root);
        }
    }
}
