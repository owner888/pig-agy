<?php

declare(strict_types=1);

namespace PigAgy;

use Pig\Async\AbortSignal;
use RuntimeException;

/** The official ACP session options are the only model/effort/mode catalog. */
final class AcpSessionConfig
{
    public static function find(array $options, string $category): ?array
    {
        foreach ($options as $config) {
            if (is_array($config) && ($config['category'] ?? null) === $category && ($config['type'] ?? null) === 'select'
                && is_string($config['id'] ?? null) && is_string($config['name'] ?? null) && is_string($config['currentValue'] ?? null)
                && is_array($config['options'] ?? null)) {
                return $config;
            }
        }
        return null;
    }

    public static function set(AcpClient $client, string $sessionId, array $options, string $category, string $value, ?AbortSignal $signal = null): array
    {
        $signal?->throwIfAborted();
        $config = self::find($options, $category);
        if ($config === null || !in_array($value, array_column($config['options'], 'value'), true)) {
            throw new RuntimeException('ACP does not offer ' . $category . ' value ' . $value);
        }
        if ($config['currentValue'] === $value) {
            return $options;
        }
        $reply = $client->request('session/set_config_option', ['sessionId' => $sessionId, 'configId' => $config['id'], 'value' => $value], signal: $signal);
        if (!is_array($reply['configOptions'] ?? null)) {
            throw new RuntimeException('ACP did not return updated session configuration');
        }
        $updated = self::find($reply['configOptions'], $category);
        if ($updated === null || $updated['currentValue'] !== $value) {
            throw new RuntimeException('ACP did not confirm the selected value');
        }
        return $reply['configOptions'];
    }
}
