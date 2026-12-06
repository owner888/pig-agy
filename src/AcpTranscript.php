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
use Throwable;
use Pig\CodingAgent\Tools\Shell;

/** Display-only data for one official ACP prompt. No record can execute a tool. */
final class AcpTranscript
{
    private string $text = '';
    private string $thought = '';
    /** @var array<string, array{name:string,status:string,finished:bool}> native observations only */
    private array $tools = [];
    /** @var array<string, true> ACP observations of host MCP calls, recorded by the actual host execution instead. */
    private array $hostObservations = [];
    private int $nextHost = 0;
    private bool $closed = false;
    /** @var list<string> */
    private array $renderProblems = [];

    public function __construct(
        private readonly string $prompt,
        private readonly ?string $model,
        private readonly ?string $thinking,
        private readonly ToolExecutionRenderer $renderer,
        private readonly ?string $mode = null,
        private readonly int $inputImages = 0,
    ) {
    }

    /** Display failures must not change the native Agent's reply. */
    private function display(Closure $send): void
    {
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

    /** The native lifecycle stores its own cards; the reply contains no second tool list. */
    public static function replyRecord(array $snapshot): array
    {
        $snapshot['phase'] = 'reply';
        $content = $snapshot['thought'] === '' ? [] : [['type' => 'thinking', 'thinking' => $snapshot['thought']]];
        $text = $snapshot['text'] !== '' ? $snapshot['text'] : '(no text)';
        if ($snapshot['stopReason'] !== 'end_turn') {
            $text .= "\n\nStopped: " . $snapshot['stopReason'];
        }
        $content[] = ['type' => 'text', 'text' => $text];
        $snapshot['displayMessage'] = ['role' => 'assistant', 'content' => $content];
        unset($snapshot['prompt'], $snapshot['text'], $snapshot['thought'], $snapshot['tools']);
        return $snapshot;
    }

    public function text(): string
    {
        return $this->text;
    }

    /** Native tool notifications are status-only observations, never pig tool calls. */
    public function update(array $update): bool
    {
        if ($this->closed) {
            return false;
        }
        $kind = $update['sessionUpdate'] ?? null;
        if (in_array($kind, ['agent_message_chunk', 'agent_thought_chunk'], true) && is_string($update['content']['text'] ?? null)) {
            if ($kind === 'agent_message_chunk') {
                $this->text .= $update['content']['text'];
            } else {
                $this->thought .= $update['content']['text'];
            }
            return true;
        }
        if (!in_array($kind, ['tool_call', 'tool_call_update'], true)) {
            return false;
        }
        $status = $update['status'] ?? null;
        if ($status !== null && !in_array($status, ['pending', 'in_progress', 'completed', 'failed', 'cancelled'], true)) {
            return false;
        }
        return $this->observe($update, $status);
    }

    public function permissionRejected(array $call): void
    {
        if ($this->closed) {
            return;
        }
        $name = self::hostName($call);
        if ($name !== null) {
            $args = is_array($call['rawInput'] ?? null) ? $call['rawInput'] : [];
            unset($args['toolSummary']);
            $id = $this->hostStart($name, $args);
            $this->tools[$id]['status'] = 'denied';
            $result = new AgentToolResult([new TextContent('ACP permission denied before host execution')]);
            $this->display(fn (ToolExecutionRenderer $renderer) => $renderer->finish(new ToolExecutionEndEvent($id, $name, $result, true)));
            $this->tools[$id]['finished'] = true;
            return;
        }
        $this->observe($call, 'denied');
    }

    /** The pig tool an ACP observation names, when the bridge is the real executor of that call. */
    private static function hostName(array $call): ?string
    {
        foreach (['name', 'title'] as $field) {
            $value = $call[$field] ?? null;
            if (is_string($value) && preg_match('/\A(?:Run )?mcp_pig-tools_(read|find|grep|fffind|ffgrep|edit|write|bash|codemode|read_skill)\z/', $value, $match) === 1) {
                return $match[1];
            }
        }
        return null;
    }

    /** The bridge's own card for a pig host call, with its actual arguments and results. */
    public function hostStart(string $name, array $args): string
    {
        $id = 'host:' . (++$this->nextHost);
        $this->tools[$id] = ['name' => $name, 'status' => 'pending', 'finished' => false, 'arguments' => $args];
        $this->display(fn (ToolExecutionRenderer $renderer) => $renderer->start(new ToolExecutionStartEvent($id, $name, $args)));
        return $id;
    }

    public function hostRunning(string $id): void
    {
        if (isset($this->tools[$id])) {
            $this->tools[$id]['status'] = 'in_progress';
        }
    }

    public function hostProgress(string $id, AgentToolResult $result): void
    {
        if (!isset($this->tools[$id]) || $this->tools[$id]['finished']) {
            return;
        }
        $name = $this->tools[$id]['name'];
        $arguments = is_array($this->tools[$id]['arguments'] ?? null) ? $this->tools[$id]['arguments'] : [];
        $this->display(fn (ToolExecutionRenderer $renderer) => $renderer->update(new ToolExecutionUpdateEvent($id, $name, $arguments, $result)));
    }

    public function hostFinished(string $id, AgentToolResult $result, int $durationMs): void
    {
        if (!isset($this->tools[$id]) || $this->tools[$id]['finished']) {
            return;
        }
        $this->tools[$id]['status'] = 'completed';
        $this->tools[$id]['finished'] = true;
        $name = $this->tools[$id]['name'];
        $this->display(fn (ToolExecutionRenderer $renderer) => $renderer->finish(new ToolExecutionEndEvent($id, $name, $result, false, $durationMs)));
    }

    public function hostFailed(string $id, Throwable $error, int $durationMs): void
    {
        if (!isset($this->tools[$id]) || $this->tools[$id]['finished']) {
            return;
        }
        $this->tools[$id]['status'] = 'failed';
        $this->tools[$id]['finished'] = true;
        $result = $error instanceof AgentError
            ? new AgentToolResult([new TextContent($error->getMessage())], $error->details, $error->usage, $error->structuredContent)
            : new AgentToolResult([new TextContent($error->getMessage())]);
        $name = $this->tools[$id]['name'];
        $this->display(fn (ToolExecutionRenderer $renderer) => $renderer->finish(new ToolExecutionEndEvent($id, $name, $result, true, $durationMs)));
    }

    private function observe(array $call, ?string $status): bool
    {
        if (!is_string($call['toolCallId'] ?? null)) {
            return false;
        }
        $id = 'acp:' . $call['toolCallId'];
        // A call the host bridge actually ran is drawn once, with its real arguments and result.
        if (self::hostName($call) !== null) {
            $this->hostObservations[$id] = true;
            unset($this->tools[$id]);
            return false;
        }
        if (isset($this->hostObservations[$id])) {
            return false;
        }
        $new = !isset($this->tools[$id]);
        if ($new) {
            $title = $call['title'] ?? null;
            if (!is_string($title) || $title === '') {
                return false;
            }
            $name = 'agy/' . self::preview($title, 200);
            $this->tools[$id] = ['name' => $name, 'status' => 'pending', 'finished' => false];
            // Never copy raw inputs or results, even if the advertised name resembles a host tool.
            $this->display(fn (ToolExecutionRenderer $renderer) => $renderer->start(new ToolExecutionStartEvent($id, $name, [])));
        }
        if ($this->tools[$id]['finished'] || (!$new && ($status === null || $status === $this->tools[$id]['status']))) {
            return false;
        }
        $status ??= 'pending';
        $this->tools[$id]['status'] = $status;
        $name = $this->tools[$id]['name'];
        if (in_array($status, ['completed', 'failed', 'cancelled', 'denied'], true)) {
            $this->finish($id, $status);
        } else {
            $result = new AgentToolResult([new TextContent('Status: ' . $status)]);
            $this->display(fn (ToolExecutionRenderer $renderer) => $renderer->update(new ToolExecutionUpdateEvent($id, $name, [], $result)));
        }
        return true;
    }

    private function finish(string $id, string $status): void
    {
        $this->tools[$id]['finished'] = true;
        $this->tools[$id]['status'] = $status;
        $name = $this->tools[$id]['name'];
        $result = new AgentToolResult($status === 'completed' ? [] : [new TextContent('Status: ' . $status)]);
        $this->display(fn (ToolExecutionRenderer $renderer) => $renderer->finish(new ToolExecutionEndEvent($id, $name, $result, $status !== 'completed')));
    }

    /** Bounded live prose; the renderer owns tool cards. */
    public function liveSnapshot(): array
    {
        return ['text' => self::preview($this->text, 1800, tail: true), 'thought' => self::preview($this->thought, 800, tail: true)];
    }

    public function previewLines(): array
    {
        $body = $this->text !== '' ? $this->text : $this->thought;
        if (trim($body) === '') {
            return ['Waiting for Antigravity…'];
        }
        $lines = [];
        foreach (array_slice(explode("\n", self::preview($body, 1800, tail: true)), -8) as $line) {
            $lines[] = mb_strimwidth($line, 0, 240, '…', 'UTF-8');
        }
        return $lines;
    }

    public function finishPending(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        foreach ($this->tools as $id => $tool) {
            if (!$tool['finished']) {
                $this->finish($id, 'incomplete');
            }
        }
    }

    /** @return array<string,mixed> Stored as CustomMessage details, with empty model content. */
    public function snapshot(string $stopReason, ?AcpContextUsage $usage = null): array
    {
        $this->finishPending();
        return ['prompt' => Shell::sanitize($this->prompt), 'text' => Shell::sanitize($this->text), 'thought' => Shell::sanitize($this->thought), 'model' => $this->model, 'thinking' => $this->thinking, 'mode' => $this->mode, 'inputImages' => $this->inputImages, 'stopReason' => $stopReason, ...($usage === null ? [] : ['usage' => $usage->toArray()])];
    }

    private static function preview(string $text, int $limit = 2400, bool $tail = false): string
    {
        $text = Shell::sanitize($text);
        if (mb_strlen($text) <= $limit) {
            return $text;
        }
        return $tail ? '…' . mb_substr($text, -$limit) : mb_substr($text, 0, $limit) . '…';
    }
}
