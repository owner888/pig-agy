<?php

declare(strict_types=1);

namespace PigAgy;

use Pig\Ai\DoneEvent;
use Pig\Ai\ErrorEvent;
use Pig\Ai\Model;
use Pig\Ai\Providers\AssistantMessageBuilder;
use Pig\Ai\StartEvent;
use Pig\Ai\StopReason;
use Pig\Ai\TextDeltaEvent;
use Pig\Ai\TextEndEvent;
use Pig\Ai\TextStartEvent;
use Pig\Ai\ThinkingDeltaEvent;
use Pig\Ai\ThinkingEndEvent;
use Pig\Ai\ThinkingStartEvent;
use Pig\Ai\ToolCall;
use Pig\Ai\ToolCallDeltaEvent;
use Pig\Ai\ToolCallEndEvent;
use Pig\Ai\ToolCallStartEvent;
use Pig\Ai\Utils\AssistantMessageEventStream;

/** One pig response, which may be only a segment of a longer ACP prompt turn. */
final class AcpSegment
{
    public readonly AssistantMessageEventStream $stream;
    private readonly AssistantMessageBuilder $builder;
    private ?int $index = null;
    private bool $started = false;
    private bool $finished = false;

    public function __construct(Model $model)
    {
        $this->stream = new AssistantMessageEventStream();
        $this->builder = new AssistantMessageBuilder($model);
        $this->builder->setStopReason(StopReason::Pending);
    }

    public function start(): void
    {
        if (!$this->started) {
            $this->started = true;
            $this->stream->push(new StartEvent($this->builder->snapshot()));
        }
    }

    public function delta(string $text, bool $thinking): void
    {
        $this->start();
        $type = $thinking ? 'thinking' : 'text';
        if ($this->index === null || $this->builder->typeOf($this->index) !== $type) {
            $this->endBlock();
            $this->index = $thinking ? $this->builder->startThinking($this->builder->nextWire()) : $this->builder->startText($this->builder->nextWire());
            $this->stream->push($thinking ? new ThinkingStartEvent($this->index, $this->builder->snapshot()) : new TextStartEvent($this->index, $this->builder->snapshot()));
        }
        $this->builder->append($this->index, 'text', $text);
        $this->stream->push($thinking ? new ThinkingDeltaEvent($this->index, $text, $this->builder->snapshot()) : new TextDeltaEvent($this->index, $text, $this->builder->snapshot()));
    }

    private function endBlock(): void
    {
        if ($this->index === null) {
            return;
        }
        $index = $this->index;
        $this->index = null;
        $text = $this->builder->textOf($index);
        $this->stream->push($this->builder->typeOf($index) === 'thinking'
            ? new ThinkingEndEvent($index, $text, $this->builder->snapshot())
            : new TextEndEvent($index, $text, $this->builder->snapshot()));
    }

    public function tool(ToolCall $call): void
    {
        $this->start();
        $this->endBlock();
        $index = $this->builder->startToolCall($this->builder->nextWire(), $call->id, $call->name);
        $this->stream->push(new ToolCallStartEvent($index, $this->builder->snapshot()));
        $json = json_encode((object) $call->arguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->builder->append($index, 'json', $json);
        $this->stream->push(new ToolCallDeltaEvent($index, $json, $this->builder->snapshot()));
        $this->builder->finishToolCall($index);
        $this->stream->push(new ToolCallEndEvent($index, $this->builder->toolCallOf($index), $this->builder->snapshot()));
        $this->finish(StopReason::ToolUse);
    }

    public function finish(StopReason $reason, ?string $raw = null): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        $this->start();
        $this->endBlock();
        $this->builder->setStopReason($reason);
        $this->builder->setRawStopReason($raw);
        $final = $this->builder->snapshot();
        $this->stream->push(new DoneEvent($reason, $final));
        $this->stream->end();
    }

    public function fail(string $message, bool $aborted = false): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        $this->endBlock();
        $this->builder->fail($message, $aborted);
        $final = $this->builder->snapshot();
        $this->stream->push(new ErrorEvent($final->stopReason, $final));
        $this->stream->end();
    }
}
