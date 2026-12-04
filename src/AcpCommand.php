<?php

declare(strict_types=1);

namespace PigAgy;

/** The official Agent runs in its own sandbox, with native permission requests enabled. */
final class AcpCommand
{
    /** @return list<string> */
    public static function arguments(): array
    {
        return ['acp', '--process-per-session', '--sandbox'];
    }
}
