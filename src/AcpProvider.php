<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\Ai\Extension\StreamApi;
use Pig\Ai\Model;
use Pig\Ai\SimpleStreamOptions;
use Pig\Ai\StreamOptions;
use Pig\Ai\TranscriptContext;
use Pig\Ai\Utils\AssistantMessageEventStream;
use InvalidArgumentException;

/** Provider adapter, kept out of the live registry until native CLI tool policy is verified. */
final class AcpProvider implements StreamApi
{
    /** @var array<string, AcpTurn> */
    private array $turns = [];

    /** @param Closure(Closure): AcpClient $connect */
    public function __construct(private readonly string $cwd, private readonly Closure $connect, private readonly string $authMethod)
    {
        // A framework-managed provider is not a permitted use of consumer OAuth. A cached
        // personal login must never become a fallback when pay-as-you-go auth fails.
        if (!in_array($authMethod, ['gemini-api-key', 'agent-platform'], true)) {
            throw new InvalidArgumentException('ACP provider requires explicit Gemini API or Agent Platform authentication');
        }
    }

    #[\Override]
    public function translate(Model $model, ?SimpleStreamOptions $options, string $apiKey): StreamOptions
    {
        return $options ?? new SimpleStreamOptions();
    }

    #[\Override]
    public function stream(Model $model, TranscriptContext $context, StreamOptions $options): AssistantMessageEventStream
    {
        $id = $options->sessionId;
        if ($id === null || $id === '' || $model->provider !== 'agy' || $model->id !== 'default' || $options->disableContinuation) {
            $segment = new AcpSegment($model);
            $segment->fail('ACP prototype requires agy/default, a pig session ID and continuation');
            return $segment->stream;
        }
        if (isset($this->turns[$id])) {
            return $this->turns[$id]->resume($context, $options)->stream;
        }
        $turn = new AcpTurn($model, $this->cwd, $this->connect, $this->authMethod, function () use ($id, &$turn): void {
            if (($this->turns[$id] ?? null) === $turn) {
                unset($this->turns[$id]);
            }
        });
        $this->turns[$id] = $turn;
        return $turn->begin($context, $options)->stream;
    }

    public function cancel(string $sessionId): void
    {
        if (isset($this->turns[$sessionId])) {
            $turn = $this->turns[$sessionId];
            unset($this->turns[$sessionId]);
            $turn->cancel('Pig session closed');
        }
    }
}
