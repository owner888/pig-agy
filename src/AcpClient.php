<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\Async\AbortSignal;
use Pig\Async\Async;
use Pig\Async\Deferred;
use Pig\Async\Loop;
use Pig\Mcp\Protocol\JsonRpc;
use Pig\Mcp\Transports\McpTransport;
use RuntimeException;
use Throwable;

/** ACP uses the same newline-separated JSON-RPC wire as pig's MCP stdio transport. */
final class AcpClient
{
    private int $nextId = 1;
    private bool $closed = false;
    /** @var array<int, Deferred> */
    private array $pending = [];
    /** @var list<Closure> */
    private array $disposers = [];

    public function __construct(
        private readonly McpTransport $transport,
        private readonly ?Closure $onUpdate = null,
        private readonly ?Closure $onPermission = null,
    ) {
    }

    public function initialize(?AbortSignal $signal = null): array
    {
        $signal?->throwIfAborted();
        $this->disposers = [
            $this->transport->onMessage($this->receive(...)),
            $this->transport->onError($this->fail(...)),
            $this->transport->onClose(fn () => $this->fail(new RuntimeException('ACP connection closed'))),
        ];
        $this->transport->start();
        $result = $this->request('initialize', [
            'protocolVersion' => 1,
            'clientCapabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'pig-agy', 'version' => '0.1.16'],
        ], signal: $signal);
        if (($result['protocolVersion'] ?? null) !== 1) {
            throw new RuntimeException('Unsupported ACP protocol version');
        }
        return $result;
    }

    public function request(string $method, array $params, float $timeout = 30.0, ?AbortSignal $signal = null): array
    {
        $signal?->throwIfAborted();
        if ($this->closed) {
            throw new RuntimeException('ACP connection closed');
        }
        $id = $this->nextId++;
        $deferred = $this->pending[$id] = new Deferred();
        $timer = Loop::get()->delay($timeout, static function () use ($deferred, $method, $timeout): void {
            if (!$deferred->isComplete()) {
                $deferred->error(new RuntimeException("ACP {$method} timed out after {$timeout}s"));
            }
        });
        $listener = $signal?->onAbort(static function (string $reason) use ($deferred): void {
            if (!$deferred->isComplete()) {
                $deferred->error(new \Pig\Async\AbortError($reason));
            }
        });
        try {
            $this->transport->send(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => (object) $params], $signal);
            $reply = $deferred->future->await();
            if (!JsonRpc::isObject($reply)) {
                throw new RuntimeException("Invalid ACP {$method} result");
            }
            return $reply;
        } finally {
            unset($this->pending[$id]);
            Loop::get()->cancel($timer);
            if ($listener !== null) {
                $signal?->removeListener($listener);
            }
        }
    }

    public function notify(string $method, array $params): void
    {
        $this->transport->send(['jsonrpc' => '2.0', 'method' => $method, 'params' => (object) $params]);
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    public function close(): void
    {
        $this->fail(new RuntimeException('ACP connection closed'));
        foreach ($this->disposers as $dispose) {
            $dispose();
        }
        $this->disposers = [];
        $this->transport->close();
    }

    private function fail(Throwable $error): void
    {
        $this->closed = true;
        foreach ($this->pending as $deferred) {
            if (!$deferred->isComplete()) {
                $deferred->error($error);
            }
        }
    }

    private function receive(array $message): void
    {
        try {
            $this->dispatch($message);
        } catch (Throwable $error) {
            $this->fail($error);
        }
    }

    /** The callback returns an option the server offered and the person selected, or null. */
    private function answerPermission(array $message): void
    {
        try {
            $params = $message['params'] ?? [];
            $selected = ($this->onPermission)($params);
            $outcome = ['outcome' => 'cancelled'];
            foreach ($params['options'] ?? [] as $option) {
                if (is_string($selected) && ($option['optionId'] ?? null) === $selected
                    && in_array($option['kind'] ?? null, ['allow_once', 'allow_always', 'reject_once', 'reject_always'], true)) {
                    $outcome = ['outcome' => 'selected', 'optionId' => $selected];
                    break;
                }
            }
            if (!$this->closed) {
                $this->transport->send(['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => ['outcome' => $outcome]]);
            }
        } catch (Throwable $error) {
            $this->fail($error);
        }
    }

    private function dispatch(array $message): void
    {
        if (JsonRpc::isResponse($message)) {
            $id = $message['id'];
            $deferred = is_int($id) ? ($this->pending[$id] ?? null) : null;
            if ($deferred === null || $deferred->isComplete()) {
                return;
            }
            if (isset($message['error'])) {
                $deferred->error(new RuntimeException('ACP: ' . $message['error']['message']));
            } else {
                $deferred->complete($message['result']);
            }
            return;
        }
        if (JsonRpc::isRequest($message)) {
            if ($message['method'] === 'session/request_permission' && $this->onPermission !== null) {
                // Permission UI may suspend. Never wait for it in the stdio reader callback.
                Async::spawn(fn () => $this->answerPermission($message));
                return;
            }
            // Without an explicit permission UI, every permission request is cancelled.
            $reply = $message['method'] === 'session/request_permission'
                ? ['result' => ['outcome' => ['outcome' => 'cancelled']]]
                : ['error' => ['code' => JsonRpc::METHOD_NOT_FOUND, 'message' => 'Client operation not supported']];
            $this->transport->send(['jsonrpc' => '2.0', 'id' => $message['id'], ...$reply]);
            return;
        }
        if (JsonRpc::isNotification($message) && $message['method'] === 'session/update' && $this->onUpdate !== null) {
            ($this->onUpdate)($message['params'] ?? []);
        }
    }
}
