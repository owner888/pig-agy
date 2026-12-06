<?php

declare(strict_types=1);

namespace PigAgy;

use Pig\CodingAgent\Settings;

/** The one place the official ACP server's command line and the person's own toggles live. */
final class AcpCommand
{
    public const string SETTING = 'agy.skipPermissions';

    public const string HOST_REVIEW_SETTING = 'agy.skipHostReview';

    public const string STARTUP_SETTING = 'agy.skipStartupApproval';

    public const string AUTO_COMPACT_SETTING = 'agy.autoCompact';

    /** @return list<string> */
    public static function arguments(bool $skipPermissions = false): array
    {
        return ['acp', '--process-per-session', '--sandbox', ...($skipPermissions ? ['--dangerously-skip-permissions'] : [])];
    }

    /**
     * The person's own setting only: a cloned project's `.pig/settings.json` must not be able to
     * switch off the official permission prompts for their machine.
     */
    public static function skipPermissions(string $cwd): bool
    {
        return self::setting($cwd, self::SETTING);
    }

    /** The same file, the same rule: the conversation-start dialog is answered for you. */
    public static function skipStartupApproval(string $cwd): bool
    {
        return self::setting($cwd, self::STARTUP_SETTING);
    }

    /** The same file, the same rule: pig's own per-call host tool dialogs are skipped. */
    public static function skipHostReview(string $cwd): bool
    {
        return self::setting($cwd, self::HOST_REVIEW_SETTING);
    }

    /** Automatic compaction is on unless the person turned it off in their own settings. */
    public static function autoCompact(string $cwd): bool
    {
        return Settings::load($cwd, projectTrusted: false)->get(self::AUTO_COMPACT_SETTING) !== false;
    }

    private static function setting(string $cwd, string $key): bool
    {
        return Settings::load($cwd, projectTrusted: false)->get($key) === true;
    }
}
