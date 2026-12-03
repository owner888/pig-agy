<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use PigAgy\AcpCommand;

/** The ACP command line, and the one setting that changes it. */
final class CommandTest extends TestCase
{
    public function testSandboxStaysAndSkipPermissionsIsOnlyAddedOnRequest(): void
    {
        self::assertSame(['acp', '--process-per-session', '--sandbox'], AcpCommand::arguments());
        self::assertSame(['acp', '--process-per-session', '--sandbox', '--dangerously-skip-permissions'], AcpCommand::arguments(true));
    }

    public function testTheSettingIsThePersonsAndAProjectCannotTurnItOn(): void
    {
        $root = sys_get_temp_dir() . '/pig-agy-command-test-' . bin2hex(random_bytes(8));
        $home = $root . '/home';
        $project = $root . '/project';
        mkdir($home, 0700, true);
        mkdir($project . '/.pig', 0700, true);
        $previous = getenv('PIG_CODING_AGENT_DIR');
        putenv('PIG_CODING_AGENT_DIR=' . $home);
        try {
            file_put_contents($project . '/.pig/settings.json', json_encode(['agy' => ['skipPermissions' => true]], JSON_THROW_ON_ERROR));
            // A cloned project must not be able to switch off its own permission prompts.
            self::assertFalse(AcpCommand::skipPermissions($project));

            foreach ([false, 1, 'true'] as $notTheFlag) {
                file_put_contents($home . '/settings.json', json_encode(['agy' => ['skipPermissions' => $notTheFlag]], JSON_THROW_ON_ERROR));
                self::assertFalse(AcpCommand::skipPermissions($project));
            }

            file_put_contents($home . '/settings.json', json_encode(['agy' => ['skipPermissions' => true]], JSON_THROW_ON_ERROR));
            self::assertTrue(AcpCommand::skipPermissions($project));
        } finally {
            putenv($previous === false ? 'PIG_CODING_AGENT_DIR' : 'PIG_CODING_AGENT_DIR=' . $previous);
            @unlink($home . '/settings.json');
            @unlink($project . '/.pig/settings.json');
            @rmdir($project . '/.pig');
            @rmdir($project);
            @rmdir($home);
            @rmdir($root);
        }
    }
}
