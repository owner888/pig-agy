<?php

declare(strict_types=1);

namespace PigAgy;

use Pig\Agent\AgentToolResult;
use Pig\Ai\ImageContent;
use Pig\Ai\Utils\Text;
use Pig\CodingAgent\Tools\Shell;

/** Display-only data for one official ACP prompt. No record can execute a tool. */
final class AcpTranscript
{
    private string $text = '';
    private string $thought = '';
    /** @var array<string,array> */
    private array $tools = [];
    /** @var array<string,true> ACP observations of host MCP calls, recorded by the actual host execution instead. */
    private array $hostObservations = [];
    private int $nextHost = 0;

    public function __construct(private readonly string $prompt, private readonly ?string $model, private readonly ?string $thinking, private readonly ?string $mode = null, private readonly int $inputImages = 0)
    {
    }

    public function text(): string
    {
        return $this->text;
    }

    /** ACP's native tool events are observations, never pig tool calls. */
    public function update(array $update): bool
    {
        $kind = $update['sessionUpdate'] ?? null;
        if (in_array($kind, ['agent_message_chunk', 'agent_thought_chunk'], true) && is_string($update['content']['text'] ?? null)) {
            if ($kind === 'agent_message_chunk') {
                $this->text .= $update['content']['text'];
            } else {
                $this->thought .= $update['content']['text'];
            }
            return true;
        }
        if (!in_array($kind, ['tool_call', 'tool_call_update'], true) || !is_string($update['toolCallId'] ?? null)) {
            return false;
        }
        $id = 'acp:' . $update['toolCallId'];
        if (self::hostName($update) !== null) {
            $this->hostObservations[$id] = true;
            unset($this->tools[$id]);
        }
        if (isset($this->hostObservations[$id])) {
            return false;
        }
        if (!isset($this->tools[$id])) {
            $title = $update['title'] ?? null;
            if (!is_string($title) || $title === '') {
                // An update without a known call or title cannot identify a tool.
                return false;
            }
            $this->tools[$id] = ['source' => 'agy', 'name' => self::preview($title, 200), 'status' => 'pending', 'input' => '', 'output' => '', 'durationMs' => null];
        }
        if (is_string($update['status'] ?? null) && in_array($update['status'], ['pending', 'in_progress', 'completed', 'failed', 'cancelled'], true)) {
            $this->tools[$id]['status'] = $update['status'];
        }
        // Native raw inputs/results may contain sensitive or huge data; only status is kept.
        return true;
    }

    private static function hostName(array $update): ?string
    {
        foreach (['name', 'title'] as $field) {
            $value = $update[$field] ?? null;
            if (is_string($value) && preg_match('/\A(?:Run )?mcp_pig-tools_(read|find|grep|codemode)\z/', $value, $match) === 1) {
                return $match[1];
            }
        }
        return null;
    }

    public function permissionRejected(array $call): void
    {
        $name = self::hostName($call);
        if ($name === null) {
            return;
        }
        $args = is_array($call['rawInput'] ?? null) ? $call['rawInput'] : [];
        unset($args['toolSummary']);
        $id = $this->hostStart($name, $args);
        $this->tools[$id]['status'] = 'denied';
        $this->tools[$id]['output'] = 'ACP permission denied before host execution';
    }

    public function hostStart(string $name, array $args): string
    {
        $id = 'host:' . (++$this->nextHost);
        $input = json_encode((object) $args, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->tools[$id] = ['source' => 'pig', 'name' => $name, 'status' => 'pending', 'input' => self::preview($input), 'output' => '', 'durationMs' => null];
        return $id;
    }

    public function hostRunning(string $id): void
    {
        $this->tools[$id]['status'] = 'in_progress';
    }

    public function hostFinished(string $id, AgentToolResult $result, int $durationMs): void
    {
        $record = &$this->tools[$id];
        $record['status'] = 'completed';
        $record['durationMs'] = $durationMs;
        $record['output'] = self::preview(Text::contentText($result->content));
        $images = count(array_filter($result->content, static fn ($block): bool => $block instanceof ImageContent));
        if ($images > 0) {
            $record['output'] .= "\n{$images} image(s) returned";
        }
        $nested = is_array($result->details) ? ($result->details['calls'] ?? null) : null;
        if (is_array($nested)) {
            $record['nested'] = [];
            foreach ($nested as $call) {
                if (is_array($call) && is_string($call['name'] ?? null) && is_string($call['status'] ?? null)) {
                    $record['nested'][] = ['name' => self::preview($call['name'], 120), 'status' => self::preview($call['status'], 32)];
                }
            }
        }
    }

    public function hostFailed(string $id, string $message, int $durationMs): void
    {
        $this->tools[$id]['status'] = 'failed';
        $this->tools[$id]['output'] = self::preview($message);
        $this->tools[$id]['durationMs'] = $durationMs;
    }

    /** Bounded live rendering data; stable tool keys allow existing TUI cards to be updated. */
    public function liveSnapshot(): array
    {
        $tools = array_slice($this->tools, -3, preserve_keys: true);
        foreach ($tools as &$tool) {
            $tool['input'] = self::preview($tool['input'], 240);
            $tool['output'] = self::preview($tool['output'], 300);
            if (isset($tool['nested'])) {
                $tool['nested'] = array_slice($tool['nested'], -4);
            }
        }
        unset($tool);
        return ['text' => self::preview($this->text, 1800, tail: true), 'thought' => self::preview($this->thought, 800, tail: true), 'tools' => $tools];
    }

    /** Live widget fallback for RPC/Web is deliberately bounded. */
    public function previewLines(): array
    {
        $lines = [];
        foreach (array_slice($this->tools, -4) as $tool) {
            $lines[] = '[' . $tool['status'] . '] ' . $tool['source'] . ': ' . $tool['name'];
        }
        $body = $this->text !== '' ? $this->text : $this->thought;
        foreach (array_slice(explode("\n", self::preview($body, 1800, tail: true)), -8) as $line) {
            $lines[] = mb_strimwidth($line, 0, 240, '…', 'UTF-8');
        }
        return $lines;
    }

    /** @return array<string,mixed> Stored as CustomMessage details, with empty model content. */
    public function snapshot(string $stopReason, ?AcpContextUsage $usage = null): array
    {
        $tools = [];
        foreach ($this->tools as $tool) {
            if (in_array($tool['status'], ['pending', 'in_progress'], true)) {
                $tool['status'] = 'incomplete';
            }
            $tools[] = $tool;
        }
        return ['prompt' => Shell::sanitize($this->prompt), 'text' => Shell::sanitize($this->text), 'thought' => Shell::sanitize($this->thought), 'model' => $this->model, 'thinking' => $this->thinking, 'mode' => $this->mode, 'inputImages' => $this->inputImages, 'stopReason' => $stopReason, 'tools' => $tools, ...($usage === null ? [] : ['usage' => $usage->toArray()])];
    }

    private static function preview(string $text, int $limit = 2400, bool $tail = false): string
    {
        $text = Shell::sanitize($text);
        if (mb_strlen($text, 'UTF-8') <= $limit) {
            return $text;
        }
        return $tail ? '…' . mb_substr($text, -$limit, null, 'UTF-8') : mb_substr($text, 0, $limit, 'UTF-8') . '…';
    }
}
