<?php

declare(strict_types=1);

namespace PigAgy;

use Pig\CodingAgent\Extensions\ExternalAgentModel;
use Pig\Tui\Process;

/**
 * The official CLI's own model catalogue (`agy models`), cached for the picker.
 *
 * `models()` is read while a picker is being built and must not do I/O, so the subprocess is
 * warmed once per process from `session_start` and an empty cache simply leaves the single
 * agent row in place.
 */
final class AcpModels
{
    /** @var list<array{id: string, label: string}>|null */
    private ?array $cached = null;

    private bool $warming = false;

    /** @return list<ExternalAgentModel> */
    public function models(): array
    {
        $out = [];

        foreach ($this->cached ?? [] as $model) {
            $out[] = new ExternalAgentModel($model['id'], $model['label']);
        }

        return $out;
    }

    /** Ask the official CLI once; never throws into a hook, and never blocks the picker. */
    public function warm(): void
    {
        if ($this->cached !== null || $this->warming) {
            return;
        }

        $this->warming = true;

        try {
            [$exit, $stdout, , $truncated] = Process::runAsync([getenv('AGY_BIN') ?: 'agy', 'models'], 20.0, maxBuffer: 1024 * 1024);
            $this->cached = $exit === 0 && !$truncated ? self::parse($stdout) : [];
        } catch (\Throwable) {
            $this->cached = [];
        } finally {
            $this->warming = false;
        }
    }

    /** @return list<array{id: string, label: string}> */
    public static function parse(string $stdout): array
    {
        $models = [];

        foreach (preg_split('/\R/', $stdout) ?: [] as $line) {
            // The CLI prints a "Fetching available models..." line first; only `id<TAB>name` rows count.
            $parts = explode("\t", rtrim($line));

            if (count($parts) !== 2 || preg_match('/\A[a-z0-9][a-z0-9._:\/-]*\z/i', $parts[0]) !== 1 || trim($parts[1]) === '') {
                continue;
            }

            $models[] = ['id' => $parts[0], 'label' => trim($parts[1])];
        }

        return $models;
    }
}
