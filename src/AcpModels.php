<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\CodingAgent\Extensions\ExternalAgentModel;
use Pig\Tui\Process;

/**
 * The official CLI's own model catalogue (`agy models`), cached for the picker.
 *
 * The list is fetched on demand once, then cached until an explicit user refresh. A failed
 * lookup is reported once; it never starts a background retry.
 */
final class AcpModels
{
    /** @var list<array{id: string, label: string}>|null */
    private ?array $cached = null;

    /** @param Closure(): string|null $run the CLI's stdout, for a test without the real command */
    public function __construct(private readonly ?Closure $run = null)
    {
    }

    private bool $warming = false;

    /**
     * The catalogue, fetched once. `warm()` awaits the CLI, which yields inside a fiber — a
     * picker opens and an RPC answer waits, and neither freezes the loop.
     *
     * @return list<ExternalAgentModel>
     */
    public function models(): array
    {
        if ($this->cached === null) {
            $this->warm();
        }

        $out = [];

        foreach ($this->cached ?? [] as $model) {
            $out[] = new ExternalAgentModel($model['id'], $model['label']);
        }

        return $out;
    }

    /** Refresh only on a user command; keep a previously successful list if the refresh fails. */
    public function refresh(): array
    {
        if ($this->warming) {
            throw new \RuntimeException('The model catalogue is already loading.');
        }
        $previous = $this->cached;
        $this->cached = null;
        try {
            return $this->models();
        } catch (\Throwable $error) {
            if ($previous !== null && $previous !== []) {
                $this->cached = $previous;
            }
            throw $error;
        }
    }

    /** Ask the official CLI once; report failure without starting an automatic retry. */
    private function warm(): void
    {
        if ($this->cached !== null || $this->warming) {
            return;
        }

        $this->warming = true;

        try {
            $models = self::parse($this->fetch());
            if ($models === []) {
                throw new \RuntimeException('The official model catalogue returned no model rows.');
            }
            $this->cached = $models;
        } catch (\Throwable $error) {
            $this->cached = [];
            throw new \RuntimeException('Could not load the official model catalogue.', 0, $error);
        } finally {
            $this->warming = false;
        }
    }

    private function fetch(): string
    {
        if ($this->run !== null) {
            return ($this->run)();
        }

        [$exit, $stdout, , $truncated] = Process::runAsync([getenv('AGY_BIN') ?: 'agy', 'models'], 20.0, maxBuffer: 1024 * 1024);

        if ($exit !== 0 || $truncated) {
            throw new \RuntimeException('The model catalogue command failed or returned truncated output.');
        }
        return $stdout;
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
