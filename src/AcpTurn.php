<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\Ai\Model;
use Pig\Ai\StopReason;
use Pig\Ai\StreamOptions;
use Pig\Ai\ToolCall;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\TranscriptContext;
use Pig\Ai\Utils\Transcript;
use Pig\Async\AbortController;
use Pig\Async\Async;
use Pig\Async\Deferred;
use RuntimeException;
use Throwable;

/** One ACP prompt; its MCP calls suspend it across pig's ordinary tool-use responses. */
final class AcpTurn
{
    private readonly AbortController $abort;
    private ?AcpSegment $segment = null;
    private ?AcpClient $client = null;
    private ?BridgeServer $server = null;
    private ?string $remoteId = null;
    private ?ToolCall $pending = null;
    private ?Deferred $answer = null;
    private ?Throwable $failure = null;
    private bool $finished = false;
    private array $catalog = [];
    private array $buffered = [];

    /** @param Closure(Closure): AcpClient $connect */
    public function __construct(
        private readonly Model $model,
        private readonly string $cwd,
        private readonly Closure $connect,
        private readonly string $authMethod,
        private readonly Closure $settled,
    ) {
        $this->abort = new AbortController();
    }

    public function begin(TranscriptContext $context, StreamOptions $options): AcpSegment
    {
        $segment = $this->segment = new AcpSegment($this->model);
        $this->refreshCatalog($context);
        Async::spawn(fn () => $this->run($context, $options));
        return $segment;
    }

    public function resume(TranscriptContext $context, StreamOptions $options): AcpSegment
    {
        $segment = new AcpSegment($this->model);
        $pending = $this->pending;
        $answer = $this->answer;
        if ($this->segment !== null || $pending === null || $answer === null) {
            $segment->fail('ACP turn has no pending pig tool result');
            return $segment;
        }
        // Only the matching result at the transcript tail can complete the parked HTTP request.
        $messages = array_values(array_filter($context->messages, static fn (mixed $m): bool => !$m instanceof \Pig\Ai\SystemMessage));
        $last = $messages[array_key_last($messages)] ?? null;
        if (!$last instanceof ToolResultMessage || $last->toolCallId !== $pending->id || $last->toolName !== $pending->name) {
            $this->cancel('ACP tool result does not match the parked request');
            ($this->settled)();
            $segment->fail('ACP tool result does not match the parked request');
            return $segment;
        }
        if ($this->finished || $options->signal?->aborted()) {
            $segment->fail($this->failure?->getMessage() ?? 'ACP turn was cancelled', $options->signal?->aborted() ?? $this->abort->signal->aborted());
            ($this->settled)();
            return $segment;
        }
        $this->refreshCatalog($context);
        $this->segment = $segment;
        $segment->start();
        foreach ($this->buffered as [$text, $thinking]) {
            $segment->delta($text, $thinking);
        }
        $this->buffered = [];
        $this->pending = null;
        $this->answer = null;
        $answer->complete($last);
        return $segment;
    }

    public function cancel(string $reason): void
    {
        $this->abort->abort($reason);
    }

    private function refreshCatalog(TranscriptContext $context): void
    {
        $this->catalog = array_map(static fn ($tool): array => [
            'name' => $tool->name,
            'description' => $tool->description,
            'parameters' => $tool->parameters,
            'active' => true,
        ], Transcript::getCurrentTools($context->messages));
    }

    private function park(string $name, array $args): ToolResultMessage
    {
        $this->abort->signal->throwIfAborted();
        if ($this->segment === null || $this->pending !== null || $this->finished) {
            throw new RuntimeException('Another ACP tool request is pending or the turn is closed');
        }
        $call = $this->pending = new ToolCall('agy_' . bin2hex(random_bytes(12)), $name, $args);
        $answer = $this->answer = new Deferred();
        $segment = $this->segment;
        $this->segment = null;
        $segment->tool($call);
        return $answer->future->await();
    }

    private function run(TranscriptContext $context, StreamOptions $options): void
    {
        $signal = $this->abort->signal;
        $listener = $options->signal?->onAbort(fn (string $reason) => $this->cancel($reason));
        $reason = null;
        $raw = null;
        try {
            $options->signal?->throwIfAborted();
            $bridge = new ToolBridge(fn () => $this->catalog, $this->park(...), fn () => array_column($this->catalog, 'name'));
            $this->server = new BridgeServer($bridge);
            $this->server->start();
            $this->client = ($this->connect)(fn (array $update) => $this->update($update, $options));
            $init = $this->client->initialize($signal);
            $caps = $init['agentCapabilities'] ?? [];
            if (!in_array($this->authMethod, array_column($init['authMethods'] ?? [], 'id'), true)) {
                throw new RuntimeException('ACP server does not advertise the requested API authentication method');
            }
            // Merely providing an API key environment variable does not supersede cached OAuth.
            $this->client->request('authenticate', ['methodId' => $this->authMethod], signal: $signal);
            if (($caps['mcpCapabilities']['http'] ?? false) !== true) {
                throw new RuntimeException('ACP server does not advertise HTTP MCP support');
            }
            $params = ['cwd' => $this->cwd, 'mcpServers' => [$this->server->descriptor()]];
            $system = Transcript::getCurrentSystemPrompt($context->messages);
            if ($system !== '') {
                if (isset($caps['sessionCapabilities']['systemPrompt'])) {
                    $params['systemPrompt'] = ['mode' => 'append', 'content' => [['type' => 'text', 'text' => $system]]];
                } elseif (($caps['_meta']['antigravity']['systemPrompt']['append'] ?? false) === true) {
                    // Antigravity advertises this append-only extension on CLI 1.5.22.
                    // Google documents its use in google-antigravity/antigravity-cli#1505.
                    $params['_meta'] = ['antigravity' => ['systemPrompt' => ['append' => $system]]];
                } else {
                    throw new RuntimeException('ACP server does not advertise system prompt append support');
                }
            }
            $session = $this->client->request('session/new', $params, signal: $signal);
            $id = $session['sessionId'] ?? null;
            if (!is_string($id) || $id === '') {
                throw new RuntimeException('ACP session/new returned no session ID');
            }
            $this->remoteId = $id;
            $prompt = ['sessionId' => $id, 'prompt' => AcpPrompt::blocks($context, ($caps['promptCapabilities']['image'] ?? false) === true)];
            if ($options->onPayload !== null) {
                $edited = ($options->onPayload)($prompt, $this->model);
                if ($edited !== null) {
                    if (!is_array($edited) || ($edited['sessionId'] ?? null) !== $id || !is_array($edited['prompt'] ?? null)) {
                        throw new RuntimeException('Invalid ACP prompt replacement');
                    }
                    $prompt = ['sessionId' => $id, 'prompt' => $edited['prompt']];
                }
            }
            $this->segment?->start();
            $result = $this->client->request('session/prompt', $prompt, 600, $signal);
            if ($this->pending !== null) {
                throw new RuntimeException('ACP prompt terminated before its pig tool result');
            }
            $raw = $result['stopReason'] ?? null;
            $reason = match ($raw) {
                'end_turn' => StopReason::Stop,
                'max_tokens', 'max_turn_requests' => StopReason::Length,
                'cancelled' => throw new \Pig\Async\AbortError('ACP turn cancelled'),
                'refusal' => throw new RuntimeException('ACP refused to continue'),
                default => throw new RuntimeException('ACP prompt returned an unknown stop reason'),
            };
        } catch (Throwable $error) {
            $this->failure = $error;
            if ($this->remoteId !== null && $this->client !== null) {
                try {
                    $this->client->notify('session/cancel', ['sessionId' => $this->remoteId]);
                } catch (Throwable $cancelError) {
                    // A dead process cannot acknowledge cancellation; keep the original failure.
                    $this->failure = new RuntimeException($error->getMessage() . ' (ACP cancellation could not be sent: ' . $cancelError->getMessage() . ')', 0, $error);
                }
            }
        } finally {
            $this->finished = true;
            $this->server?->stop();
            if ($this->answer !== null && !$this->answer->isComplete()) {
                $this->answer->error($this->failure ?? new RuntimeException('ACP turn closed'));
            }
            try {
                $this->client?->close();
            } catch (Throwable $error) {
                $this->failure ??= $error;
            }
            if ($listener !== null) {
                $options->signal?->removeListener($listener);
            }
            if ($this->segment !== null) {
                $segment = $this->segment;
                $this->segment = null;
                ($this->settled)();
                if ($this->failure !== null) {
                    $segment->fail($this->failure->getMessage(), $signal->aborted() || $this->failure instanceof \Pig\Async\AbortError);
                } else {
                    $segment->finish($reason ?? throw new RuntimeException('Missing ACP stop reason'), $raw);
                }
            }
            // When a tool result is outstanding, retain the failure until the next provider segment.
        }
    }

    private function update(array $params, StreamOptions $options): void
    {
        if ($options->onProviderStreamEvent !== null) {
            ($options->onProviderStreamEvent)($params, $this->model);
        }
        if ($this->remoteId === null || ($params['sessionId'] ?? null) !== $this->remoteId || $this->finished) {
            return;
        }
        $update = $params['update'] ?? [];
        $kind = $update['sessionUpdate'] ?? null;
        if ($kind !== 'agent_message_chunk' && $kind !== 'agent_thought_chunk') {
            // Native ACP tool notifications are observations, not requests to execute a pig tool.
            return;
        }
        if (($update['content']['type'] ?? null) !== 'text' || !is_string($update['content']['text'] ?? null)) {
            throw new RuntimeException('Unsupported ACP assistant content');
        }
        $text = $update['content']['text'];
        $thinking = $kind === 'agent_thought_chunk';
        if ($this->segment === null) {
            $this->buffered[] = [$text, $thinking];
        } else {
            $this->segment->delta($text, $thinking);
        }
    }
}
