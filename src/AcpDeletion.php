<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\CodingAgent\Session\CustomEntry;
use Pig\Tui\Process;
use RuntimeException;

/** Cleanup only ACP conversations explicitly owned by the pig session the user is deleting. */
final class AcpDeletion
{
    /**
     * @param list<CustomEntry> $entries
     * @param Closure(list<string>): array{0:int,1:string,2:string,3:bool}|null $run test seam
     */
    public static function delete(string $pigSessionId, array $entries, ?Closure $run = null): void
    {
        $ids = [];
        foreach ($entries as $entry) {
            $data = $entry->data;
            if (!is_array($data) || ($data['pigSessionId'] ?? null) !== $pigSessionId || !array_key_exists('sessionId', $data)) {
                continue;
            }
            $id = $data['sessionId'];
            // Official ACP conversation IDs are complete UUIDs. Never pass a prefix, flag,
            // filter or arbitrary session-file string to a destructive CLI command.
            if (!is_string($id) || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $id) !== 1) {
                throw new RuntimeException('Invalid saved Antigravity conversation ID; local session retained');
            }
            $ids[$id] = true;
        }
        $run ??= static fn (array $command): array => Process::runAsync($command, 20.0, maxBuffer: 1024 * 1024);
        foreach (array_keys($ids) as $id) {
            // Pig has already authorized the exact local deletion. The official CLI should
            // not ask a second time about its explicitly linked conversation.
            [$exit, $stdout, $stderr, $truncated] = $run([getenv('AGY_BIN') ?: 'agy', 'conversations', 'clean', '--yes', $id]);
            if ($exit === 0 && !$truncated) {
                continue;
            }
            // The official CLI reports an exact not-found error for a previously deleted ID.
            // This makes retrying a partially completed multi-conversation cleanup idempotent.
            if (!$truncated && $exit === 1 && trim($stdout . "\n" . $stderr) === 'Error: conversation "' . $id . '" not found') {
                continue;
            }
            throw new RuntimeException('Official Antigravity conversation deletion failed (exit ' . $exit . '); local session retained');
        }
    }
}
