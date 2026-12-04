<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\CodingAgent\Extensions\ExternalAgentModel;
use Pig\Tui\Process;
use RuntimeException;
use Throwable;

/** The official CLI catalogue, persisted across processes. Picker callbacks never run the CLI. */
final class AcpModels
{
    private const int MAX_BYTES = 1024 * 1024;
    private const array EFFORTS = ['off', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'];

    /** @var list<array{id: string, label: string, thinkingLevels: list<string>}>|null */
    private ?array $cached = null;
    private bool $attempted = false;
    private bool $warming = false;
    private bool $invalidCache = false;

    /** @param Closure(): string|null $run the CLI's stdout, for a test without the real command */
    public function __construct(private readonly ?Closure $run = null, private readonly ?string $cachePath = null)
    {
    }

    /** @return list<ExternalAgentModel> */
    public function models(): array
    {
        if ($this->cached === null && !$this->invalidCache) {
            $this->loadLocal();
        }
        return array_map(static fn (array $row): ExternalAgentModel => new ExternalAgentModel($row['id'], $row['label'], thinkingLevels: $row['thinkingLevels']), $this->cached ?? []);
    }

    /** First interactive startup only. A cache hit or another process warming it needs no CLI. */
    public function warmOnce(): void
    {
        if ($this->attempted) {
            return;
        }
        $this->attempted = true;
        if ($this->invalidCache || $this->loadLocal()) {
            return;
        }
        $this->fetchAndSave(initial: true);
    }

    /** Explicit user refresh. Keep the last successful list, including on disk, on failure. */
    public function refresh(): array
    {
        $this->attempted = true;
        $this->fetchAndSave(initial: false);

        return $this->models();
    }

    /** A small local read; an invalid file is reported once and needs explicit refresh. */
    private function loadLocal(): bool
    {
        if ($this->cachePath === null || !file_exists($this->cachePath)) {
            return $this->cached !== null;
        }
        try {
            if (!is_file($this->cachePath) || !is_readable($this->cachePath)) {
                throw new RuntimeException('The local model catalogue is not readable.');
            }
            $json = file_get_contents($this->cachePath, length: self::MAX_BYTES + 1);
            if ($json === false || strlen($json) > self::MAX_BYTES) {
                throw new RuntimeException('The local model catalogue could not be read.');
            }
            $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($data) || !in_array($data['version'] ?? null, [1, 2], true) || !is_array($data['models'] ?? null)
                || !array_is_list($data['models']) || $data['models'] === []) {
                throw new RuntimeException('Invalid local model catalogue.');
            }
            $ids = [];
            foreach ($data['models'] as $row) {
                if (!is_array($row) || !self::validRow($row['id'] ?? null, $row['label'] ?? null) || isset($ids[$row['id']])) {
                    throw new RuntimeException('Invalid model row in the local catalogue.');
                }
                $ids[$row['id']] = true;
                if ($data['version'] === 2) {
                    $levels = $row['thinkingLevels'] ?? null;
                    if (!is_array($levels) || !array_is_list($levels) || array_filter($levels, static fn (mixed $level): bool => !in_array($level, self::EFFORTS, true)) !== []
                        || count(array_unique($levels)) !== count($levels)) {
                        throw new RuntimeException('Invalid thinking levels in the local catalogue.');
                    }
                }
            }
            // The earlier cache stored one raw CLI row per effort; normalize it locally, without
            // asking the CLI again. The next explicit refresh writes the structured format.
            $this->cached = $data['version'] === 1 ? self::groupRows($data['models']) : $data['models'];

            return true;
        } catch (Throwable $error) {
            $this->invalidCache = true;
            throw new RuntimeException('Could not read the saved model catalogue. Use /agy models refresh.', 0, $error);
        }
    }

    private function fetchAndSave(bool $initial): void
    {
        if ($this->warming) {
            if ($initial) {
                return;
            }
            throw new RuntimeException('The model catalogue is already loading.');
        }
        $this->warming = true;
        $lock = null;
        try {
            if ($this->cachePath !== null) {
                $directory = dirname($this->cachePath);
                if (!is_dir($directory) && !mkdir($directory, 0o700, true) && !is_dir($directory)) {
                    throw new RuntimeException('Could not create the model catalogue directory.');
                }
                $lock = fopen($this->cachePath . '.lock', 'c');
                if ($lock === false) {
                    throw new RuntimeException('Could not open the model catalogue lock.');
                }
                if (!chmod($this->cachePath . '.lock', 0o600)) {
                    throw new RuntimeException('Could not protect the model catalogue lock.');
                }
                if (!flock($lock, LOCK_EX | LOCK_NB)) {
                    if ($initial) {
                        return;
                    }
                    throw new RuntimeException('Another pig is loading the model catalogue.');
                }
                if ($initial && $this->loadLocal()) {
                    return;
                }
            }
            $models = self::parse($this->fetch());
            if ($models === []) {
                throw new RuntimeException('The official model catalogue returned no model rows.');
            }
            if ($this->cachePath !== null) {
                $this->save($models);
            }
            $this->cached = $models;
            $this->invalidCache = false;
        } catch (Throwable $error) {
            throw new RuntimeException('Could not load the official model catalogue: ' . $error->getMessage(), 0, $error);
        } finally {
            if (is_resource($lock)) {
                // Closing releases the lock; keep the lock file so other processes use the same inode.
                fclose($lock);
            }
            $this->warming = false;
        }
    }

    /** Publish only a complete successful catalogue, atomically. */
    private function save(array $models): void
    {
        $json = json_encode(['version' => 2, 'models' => $models], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        if (strlen($json) > self::MAX_BYTES) {
            throw new RuntimeException('The model catalogue is too large.');
        }
        $path = $this->cachePath ?? throw new RuntimeException('No model catalogue path.');
        $temporary = tempnam(dirname($path), '.agy-models-');
        if ($temporary === false) {
            throw new RuntimeException('Could not create a temporary model catalogue.');
        }
        try {
            if (realpath(dirname($temporary)) !== realpath(dirname($path)) || !chmod($temporary, 0o600)
                || file_put_contents($temporary, $json) !== strlen($json) || !rename($temporary, $path)) {
                throw new RuntimeException('Could not save the model catalogue.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function fetch(): string
    {
        if ($this->run !== null) {
            return ($this->run)();
        }
        [$exit, $stdout, , $truncated] = Process::runAsync([getenv('AGY_BIN') ?: 'agy', 'models'], 20.0, maxBuffer: self::MAX_BYTES);
        if ($exit !== 0 || $truncated) {
            throw new RuntimeException('The model catalogue command failed or returned truncated output.');
        }
        return $stdout;
    }

    private static function validRow(mixed $id, mixed $label): bool
    {
        return is_string($id) && preg_match('/\A[a-z0-9][a-z0-9._:\/-]*\z/i', $id) === 1
            && is_string($label) && trim($label) !== '' && preg_match('/[\x00-\x1f\x7f]/', $label) !== 1;
    }

    /** @return array{0:string,1:string}|null the official CLI's combined model/effort id */
    public static function splitEffort(string $id): ?array
    {
        foreach (self::EFFORTS as $level) {
            $suffix = '-' . $level;
            if (str_ends_with($id, $suffix) && strlen($id) > strlen($suffix)) {
                return [substr($id, 0, -strlen($suffix)), $level];
            }
        }
        return null;
    }

    /** @return list<array{id: string, label: string, thinkingLevels: list<string>}> */
    private static function groupRows(array $rows): array
    {
        $models = [];
        foreach ($rows as $row) {
            [$id, $level] = self::splitEffort($row['id']) ?? [$row['id'], null];
            $label = $level === null ? $row['label'] : trim((string) preg_replace('/\s*\((?:off|minimal|low|medium|high|xhigh|extra[ -]high|max|maximum)\)$/i', '', $row['label']));
            $models[$id] ??= ['id' => $id, 'label' => $label === '' ? $id : $label, 'thinkingLevels' => []];
            if ($level !== null && !in_array($level, $models[$id]['thinkingLevels'], true)) {
                $models[$id]['thinkingLevels'][] = $level;
            }
        }
        foreach ($models as &$model) {
            $model['thinkingLevels'] = array_values(array_intersect(self::EFFORTS, $model['thinkingLevels']));
        }
        unset($model);
        return array_values($models);
    }

    /** @return list<array{id: string, label: string, thinkingLevels: list<string>}> */
    public static function parse(string $stdout): array
    {
        $models = [];
        foreach (preg_split('/\R/', $stdout) ?: [] as $line) {
            // The CLI prints a "Fetching available models..." line first; only id<TAB>name rows count.
            $parts = explode("\t", rtrim($line));
            if (count($parts) !== 2 || !self::validRow($parts[0], trim($parts[1]))) {
                continue;
            }
            $models[$parts[0]] = ['id' => $parts[0], 'label' => trim($parts[1])];
        }
        return self::groupRows(array_values($models));
    }
}
