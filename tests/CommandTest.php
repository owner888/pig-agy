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
}
