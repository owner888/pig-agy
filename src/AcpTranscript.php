<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\Agent\AgentError;
use Pig\Agent\AgentToolResult;
use Pig\Agent\ToolExecutionStartEvent;
use Pig\Agent\ToolExecutionUpdateEvent;
use Pig\Agent\ToolExecutionEndEvent;
use Pig\CodingAgent\ToolExecutionRenderer;
use Pig\Ai\TextContent;
use Pig\CodingAgent\Session\SessionCodec;
use Throwable;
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
    private bool $closed = false;
    /** @var list<string> */
    private array $renderProblems = [];

    public function __construct(private readonly string $prompt, private readonly ?string $model, private readonly ?string $thinking, private readonly ?string $mode = null, private readonly int $inputImages = 0, private readonly ?ToolExecutionRenderer $renderer = null)
    {
    }

    /** Display failures must not change a completed tool's answer to ACP. */
    private function display(Closure $send): void
    {
        if ($this->renderer === null) {
            return;
        }
        try {
            $send($this->renderer);
        } catch (Throwable $error) {
            $this->renderProblems[] = $error->getMessage();
        }
    }

    public function renderProblems(): array
    {
        return array_values(array_unique($this->renderProblems));
    }

    public function promptRecord(): array
    {
        $prompt = Shell::sanitize($this->prompt);
        $text = $prompt . ($this->inputImages === 0 ? '' : "\n{$this->inputImages} image attachment(s)");
        return ['phase' => 'prompt', 'text' => '', 'model' => $this->model, 'thinking' => $this->thinking, 'mode' => $this->mode, 'inputImages' => $this->inputImages,
            'displayMessage' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => $text]], 'replayOnly' => true]];
    }

    /** Tools are stored by the native lifecycle, not again in the reply. */
    public static function replyRecord(array $snapshot): array
    {
        $snapshot['phase'] = 'reply';
        $snapshot['tools'] = [];
        $content = $snapshot['thought'] === '' ? [] : [['type' => 'thinking', 'thinking' => $snapshot['thought']]];
        $text = $snapshot['text'] !== '' ? $snapshot['text'] : '(no text)';
        if ($snapshot['stopReason'] !== 'end_turn') {
            $text .= "\n\nStopped: " . $snapshot['stopReason'];
        }
        $content[] = ['type' => 'text', 'text' => $text];
        $snapshot['displayMessage'] = ['role' => 'assistant', 'content' => $content];
        // The turn is stored once, in the projection the transcript draws. The legacy fields
        // stay only for records written by older versions, which have no `displayMessage`.
        unset($snapshot['prompt'], $snapshot['text'], $snapshot['thought']);
        return $snapshot;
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
            if (is_string($value) && preg_match('/\A(?:Run )?mcp_pig-tools_(read|find|grep|codemode|read_skill)\z/', $value, $match) === 1) {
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
        $result = new AgentToolResult([new TextContent('ACP permission denied before host execution')]);
        $this->tools[$id]['result'] = self::result($result);
        $this->display(fn (ToolExecutionRenderer $renderer) => $renderer->finish(new ToolExecutionEndEvent($id, $name, $result, true)));
    }

    public function hostStart(string $name, array $args): string
    {
        $id = 'host:' . (++$this->nextHost);
        $this->tools[$id] = ['source' => 'pig', 'name' => $name, 'status' => 'pending', 'arguments' => $args, 'durationMs' => null];
        $this->display(fn (ToolExecutionRenderer $renderer) => $renderer->start(new ToolExecutionStartEvent($id, $name, $args)));
        return $id;
    }

    public function hostRunning(string $id): void
    {
        $this->tools[$id]['status'] = 'in_progress';
    }

    private static function result(AgentToolResult $result): array
    {
        // Same JSON shape as a native pig tool result. Never replace image blocks, nested
        // codemode details or custom renderer data with a separate display format.
        return ['content' => SessionCodec::encodeContent($result->content), 'details' => SessionCodec::plain($result->details)];
    }

    public function hostProgress(string $id, AgentToolResult $result): void
    {
        $this->tools[$id]['result'] = self::result($result);
        $tool = $this->tools[$id];
        $this->display(fn (ToolExecutionRenderer $renderer) => $renderer->update(new ToolExecutionUpdateEvent($id, $tool['name'], $tool['arguments'], $result)));
    }

    public function hostFinished(string $id, AgentToolResult $result, int $durationMs): void
    {
        $this->tools[$id]['status'] = 'completed';
        $this->tools[$id]['durationMs'] = $durationMs;
        $this->tools[$id]['result'] = self::result($result);
        $this->display(fn (ToolExecutionRenderer $renderer) => $renderer->finish(new ToolExecutionEndEvent($id, $this->tools[$id]['name'], $result, false, $durationMs)));
    }

    public function hostFailed(string $id, Throwable $error, int $durationMs): void
    {
        $this->tools[$id]['status'] = 'failed';
        $this->tools[$id]['durationMs'] = $durationMs;
        $result = $error instanceof AgentError
            ? new AgentToolResult([new TextContent($error->getMessage())], $error->details, $error->usage, $error->structuredContent)
            : new AgentToolResult([new TextContent($error->getMessage())]);
        $this->tools[$id]['result'] = self::result($result);
        $this->display(fn (ToolExecutionRenderer $renderer) => $renderer->finish(new ToolExecutionEndEvent($id, $this->tools[$id]['name'], $result, true, $durationMs)));
    }

    /** Bounded live rendering data; stable tool keys allow existing TUI cards to be updated. */
    public function liveSnapshot(): array
    {
        return ['text' => self::preview($this->text, 1800, tail: true), 'thought' => self::preview($this->thought, 800, tail: true), 'tools' => $this->renderer === null ? array_slice($this->tools, -3, preserve_keys: true) : []];
    }

    /** Live widget fallback for RPC/Web is deliberately bounded. */
    public function previewLines(): array
    {
        $lines = [];
        $body = $this->text !== '' ? $this->text : $this->thought;
        foreach (array_slice(explode("\n", self::preview($body, 1800, tail: true)), -8) as $line) {
            $lines[] = mb_strimwidth($line, 0, 240, '…', 'UTF-8');
        }
        return $lines;
    }

    /** Finish observations only after ACP has identified which calls belong to the host. */
    public function finishPending(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        if ($this->renderer === null) {
            return;
        }
        foreach ($this->tools as $id => $tool) {
            $pending = in_array($tool['status'], ['pending', 'in_progress'], true);
            $status = $pending ? 'incomplete' : $tool['status'];
            if ($tool['source'] === 'agy') {
                $name = 'agy/' . $tool['name'];
                $this->display(fn (ToolExecutionRenderer $renderer) => $renderer->start(new ToolExecutionStartEvent($id, $name, [])));
                // A finished native step says nothing of its own; only an unfinished one needs a word.
                $this->display(fn (ToolExecutionRenderer $renderer) => $renderer->finish(new ToolExecutionEndEvent($id, $name, new AgentToolResult($status === 'completed' ? [] : [new TextContent('Status: ' . $status)]), $status !== 'completed')));
            } elseif ($pending) {
                $result = is_array($tool['result']['content'] ?? null)
                    ? new AgentToolResult([...SessionCodec::decodeContent($tool['result']['content']), new TextContent('Status: incomplete')], $tool['result']['details'] ?? null)
                    : new AgentToolResult([new TextContent('Status: incomplete')]);
                $this->display(fn (ToolExecutionRenderer $renderer) => $renderer->finish(new ToolExecutionEndEvent($id, $tool['name'], $result, true)));
            }
        }
    }

    /** @return array<string,mixed> Stored as CustomMessage details, with empty model content. */
    public function snapshot(string $stopReason, ?AcpContextUsage $usage = null): array
    {
        $this->finishPending();
        $tools = [];
        foreach ($this->tools as $tool) {
            if (in_array($tool['status'], ['pending', 'in_progress'], true)) {
                $tool['status'] = 'incomplete';
            }
            $tools[] = $tool;
        }
        return ['prompt' => Shell::sanitize($this->prompt), 'text' => Shell::sanitize($this->text), 'thought' => Shell::sanitize($this->thought), 'model' => $this->model, 'thinking' => $this->thinking, 'mode' => $this->mode, 'inputImages' => $this->inputImages, 'stopReason' => $stopReason, 'tools' => $tools, ...($this->renderer === null || $this->renderProblems !== [] ? [] : ['nativeCards' => true]), ...($usage === null ? [] : ['usage' => $usage->toArray()])];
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
