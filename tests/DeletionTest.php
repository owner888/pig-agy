<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Session\CustomEntry;
use PigAgy\AcpBinding;
use PigAgy\AcpDeletion;

final class DeletionTest extends TestCase
{
    public function testOnlyExactOwnedConversationsAreDeletedOnceWithoutAnotherPrompt(): void
    {
        $one = '00000000-0000-4000-8000-000000000001';
        $two = '00000000-0000-4000-8000-000000000002';
        $entries = [
            new CustomEntry(AcpBinding::TYPE, ['pigSessionId' => 'target', 'sessionId' => $one]),
            new CustomEntry(AcpBinding::TYPE, ['pigSessionId' => 'target', 'closed' => true]),
            new CustomEntry(AcpBinding::TYPE, ['pigSessionId' => 'target', 'sessionId' => $two]),
            new CustomEntry(AcpBinding::TYPE, ['pigSessionId' => 'target', 'sessionId' => $two]),
            new CustomEntry(AcpBinding::TYPE, ['pigSessionId' => 'different', 'sessionId' => '00000000-0000-4000-8000-000000000003']),
        ];
        $commands = [];
        AcpDeletion::delete('target', $entries, static function (array $command) use (&$commands, $one): array {
            $commands[] = $command;
            return end($command) === $one ? [1, '', 'Error: conversation "' . $one . '" not found', false] : [0, '', '', false];
        });
        self::assertSame([
            ['conversations', 'clean', '--yes', $one],
            ['conversations', 'clean', '--yes', $two],
        ], array_map(static fn (array $command): array => array_slice($command, 1), $commands));
    }

    public function testInvalidIdNeverBecomesADeletionArgument(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid saved Antigravity conversation ID');
        AcpDeletion::delete('target', [new CustomEntry(AcpBinding::TYPE, ['pigSessionId' => 'target', 'sessionId' => '--older-than'])], static fn () => throw new LogicException('Invalid ID must not run a process'));
    }

    public function testOfficialCleanupFailureRetainsLocalSession(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('local session retained');
        AcpDeletion::delete('target', [new CustomEntry(AcpBinding::TYPE, ['pigSessionId' => 'target', 'sessionId' => '00000000-0000-4000-8000-000000000001'])], static fn (): array => [1, '', 'fixture permission error', false]);
    }

    public function testExtensionRegistersTheGenericDeletionHandlerWhenAvailable(): void
    {
        ExtensionApi::forgetSessionDeletionHandlers();
        try {
            $factory = require __DIR__ . '/../extensions/pig-agy.php';
            $factory(new ExtensionApi(sys_get_temp_dir(), 'pig-agy.php'));
            self::assertArrayHasKey(AcpBinding::TYPE, ExtensionApi::sessionDeletionHandlers());
        } finally {
            ExtensionApi::forgetSessionDeletionHandlers();
        }
    }
}
