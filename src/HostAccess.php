<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Session\AgentSession;

/**
 * The one place the host bridge reaches the pig session an extension context belongs to.
 *
 * pig's extension API deliberately hides the mutable `AgentSession` from ordinary handlers.
 * The bridge is a host, not a model turn: it needs the session's own `executeTool()` — schema
 * validation, `tool_call` guards and the codemode sandbox — so an external Agent cannot reach a
 * tool through a second executor. Only that public host-call path is used.
 */
final class HostAccess
{
    /** @var (Closure(ExtensionContext): ?AgentSession)|null */
    private static ?Closure $reader = null;

    public static function session(ExtensionContext $ctx): ?AgentSession
    {
        self::$reader ??= Closure::bind(
            static fn (ExtensionContext $context): ?AgentSession => $context->session,
            null,
            ExtensionContext::class,
        );

        return (self::$reader)($ctx);
    }
}
