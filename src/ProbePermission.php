<?php

declare(strict_types=1);

namespace PigAgy;

/** Recognition of the single synthetic echo action in the manual live diagnostic. */
final class ProbePermission
{
    public static function oneTimeOption(array $params, ?string $sessionId, string $tool, string $input, int $requestCount): ?string
    {
        if ($requestCount !== 1 || $sessionId === null || ($params['sessionId'] ?? null) !== $sessionId) {
            return null;
        }
        $call = $params['toolCall'] ?? null;
        if (!is_array($call) || !is_array($call['rawInput'] ?? null) || !is_array($params['options'] ?? null)) {
            return null;
        }
        $canonical = 'mcp_pig-tools_' . $tool;
        // Real agy 1.5.22 reports title "Run mcp_pig-tools_pig_echo_probe", kind "other",
        // and the synthetic argument in rawInput.text. The title is a display label, not an ID.
        if (($call['kind'] ?? null) !== 'other'
            || !in_array($call['title'] ?? null, [$canonical, 'Run ' . $canonical], true)
            || ($call['rawInput']['text'] ?? null) !== $input) {
            return null;
        }
        foreach ($params['options'] ?? [] as $option) {
            if (is_array($option) && ($option['kind'] ?? null) === 'allow_once' && is_string($option['optionId'] ?? null) && $option['optionId'] !== '') {
                return $option['optionId'];
            }
        }
        return null;
    }

    /** Only protocol shape and the synthetic value; never dump arbitrary arguments or credentials. */
    public static function summary(array $params, ?string $sessionId, string $tool, string $input): array
    {
        $call = is_array($params['toolCall'] ?? null) ? $params['toolCall'] : [];
        $raw = $call['rawInput'] ?? null;
        $known = [];
        if (is_array($raw)) {
            array_walk_recursive($raw, static function (mixed $value, mixed $key) use ($tool, $input, &$known): void {
                if (is_string($value) && in_array($value, [$tool, 'mcp_pig-tools_' . $tool, $input, 'pig-tools'], true)) {
                    $known[(string) $key] = $value;
                }
            });
        }
        $title = $call['title'] ?? null;
        return [
            'sameSession' => $sessionId !== null && ($params['sessionId'] ?? null) === $sessionId,
            'title' => is_string($title) && str_contains($title, $tool) ? substr($title, 0, 200) : '[unrecognized]',
            'kind' => $call['kind'] ?? '-',
            'toolCallKeys' => array_keys($call),
            'rawInputKeys' => is_array($raw) ? array_keys($raw) : [],
            'rawInputKnownValues' => $known,
            'optionKinds' => is_array($params['options'] ?? null) ? array_column($params['options'], 'kind') : [],
        ];
    }
}
