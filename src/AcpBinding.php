<?php

declare(strict_types=1);

namespace PigAgy;

use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Session\CustomEntry;
use RuntimeException;

/** Local session metadata only; it is never added to a model prompt. */
final class AcpBinding
{
    public const string TYPE = 'agy-conversation';

    private static function latest(ExtensionContext $ctx): ?array
    {
        $manager = $ctx->sessionManager;
        if ($manager === null) {
            return null;
        }
        // The remote conversation belongs to the whole pig session, not the chosen branch.
        foreach (array_reverse($manager->getEntries()) as $entry) {
            $note = $entry->message;
            if (!$note instanceof CustomEntry || $note->customType !== self::TYPE) {
                continue;
            }
            $data = $note->data;
            // A fork/copy must not use the original pig session's remote conversation.
            if (is_array($data) && ($data['pigSessionId'] ?? null) === $manager->getSessionId()) {
                return $data;
            }
        }
        return null;
    }

    /** A previously opened binding remains owned after its remote conversation is closed. */
    public static function isOwned(ExtensionContext $ctx): bool
    {
        $manager = $ctx->sessionManager;
        if ($manager === null) {
            return false;
        }
        foreach ($manager->getEntries() as $entry) {
            $note = $entry->message;
            if (!$note instanceof CustomEntry || $note->customType !== self::TYPE) {
                continue;
            }
            $data = $note->data;
            // Older versions could write a closed marker even without having opened a session.
            // Only an actual binding (or its malformed record) establishes ownership.
            if (is_array($data) && ($data['pigSessionId'] ?? null) === $manager->getSessionId() && (($data['closed'] ?? null) !== true || array_key_exists('sessionId', $data))) {
                return true;
            }
        }
        return false;
    }

    /** @return array{sessionId:string,workspace:string}|null */
    public static function load(ExtensionContext $ctx): ?array
    {
        $data = self::latest($ctx);
        if ($data === null || ($data['closed'] ?? null) === true) {
            return null;
        }
        $id = $data['sessionId'] ?? null;
        $workspace = $data['workspace'] ?? null;
        if (!is_string($id) || $id === '' || !is_string($workspace) || preg_match('/\Apig-agy-session-[0-9a-f]{16}\z/', $workspace) !== 1) {
            throw new RuntimeException('Invalid saved ACP conversation binding; use /agy close to forget it');
        }
        return ['sessionId' => $id, 'workspace' => $workspace];
    }

    public static function save(ExtensionApi $pig, ExtensionContext $ctx, string $id, string $workspace): void
    {
        $manager = $ctx->sessionManager ?? throw new RuntimeException('An ACP binding needs a persistent pig session');
        // ACP-only chats never produce a native assistant reply. Persist ownership explicitly.
        $pig->appendEntry(self::TYPE, ['pigSessionId' => $manager->getSessionId(), 'sessionId' => $id, 'workspace' => $workspace], persist: true, expectedSessionId: $manager->getSessionId());
    }

    public static function forget(ExtensionApi $pig, ExtensionContext $ctx): void
    {
        $manager = $ctx->sessionManager;
        if ($manager !== null && self::isOwned($ctx)) {
            $pig->appendEntry(self::TYPE, ['pigSessionId' => $manager->getSessionId(), 'closed' => true], persist: true, expectedSessionId: $manager->getSessionId());
        }
    }

    /** The only workspace paths accepted are generated names under the OS temporary directory. */
    public static function workspace(string $name): string
    {
        if (preg_match('/\Apig-agy-session-[0-9a-f]{16}\z/', $name) !== 1) {
            throw new RuntimeException('Invalid ACP workspace name');
        }
        $base = realpath(sys_get_temp_dir());
        if ($base === false) {
            throw new RuntimeException('Could not resolve the temporary directory');
        }
        $path = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
        if (is_link($path) || (file_exists($path) && !is_dir($path))) {
            throw new RuntimeException('Unsafe saved ACP workspace');
        }
        if (!is_dir($path) && !mkdir($path, 0700)) {
            throw new RuntimeException('Could not create ACP temporary workspace');
        }
        if (realpath($path) !== $path || (function_exists('posix_geteuid') && fileowner($path) !== posix_geteuid())) {
            throw new RuntimeException('ACP workspace is not owned by the current session user');
        }
        return $path;
    }
}
