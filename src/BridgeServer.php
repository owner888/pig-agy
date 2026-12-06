<?php

declare(strict_types=1);

namespace PigAgy;

use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Web\Connection;
use RuntimeException;
use Throwable;

/** A short-lived MCP HTTP endpoint, restricted to the owning ACP session. */
final class BridgeServer
{
    /** @var resource|null */
    private $socket = null;
    private ?string $watcher = null;
    /** @var array<int, Connection> */
    private array $connections = [];
    private ?string $token = null;
    private ?string $url = null;

    public function __construct(private readonly ToolBridge $bridge)
    {
    }

    public function start(): void
    {
        if ($this->socket !== null) {
            throw new RuntimeException('Tool bridge is already listening');
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if ($socket === false) {
            throw new RuntimeException('Could not start local tool bridge: ' . $error);
        }
        $address = stream_socket_get_name($socket, false);
        if ($address === false) {
            fclose($socket);
            throw new RuntimeException('Could not resolve local tool bridge address');
        }
        stream_set_blocking($socket, false);
        $this->socket = $socket;
        $this->token = bin2hex(random_bytes(32));
        $this->url = 'http://' . $address . '/mcp';
        $this->watcher = Loop::get()->onReadable($socket, function (): void {
            if (!is_resource($this->socket)) {
                return;
            }
            set_error_handler(static fn (): bool => true);
            try {
                $client = stream_socket_accept($this->socket, 0);
            } finally {
                restore_error_handler();
            }
            if ($client !== false) {
                $this->accept($client);
            }
        });
    }

    /** The standard ACP session/new mcpServers HTTP entry. */
    public function descriptor(): array
    {
        if ($this->url === null) {
            throw new RuntimeException('Tool bridge is not listening');
        }
        return ['type' => 'http', 'name' => 'pig-tools', 'url' => $this->url, 'headers' => [
            ['name' => 'Authorization', 'value' => 'Bearer ' . $this->token],
        ]];
    }

    private function accept($client): void
    {
        $conn = new Connection(
            $client,
            onMessage: function (Connection $conn, mixed $request): void {
                if (is_array($request)) {
                    $this->handle($conn, $request);
                }
            },
            onClose: function (Connection $conn): void {
                unset($this->connections[spl_object_id($conn)]);
            },
            onError: static function (Connection $conn, Throwable $error): void {
                $conn->close();
            },
        );
        $this->connections[spl_object_id($conn)] = $conn;
        $conn->setReadableWatcher(Loop::get()->onReadable($client, $conn->onReadable(...)));
    }

    private function handle(Connection $conn, array $request): void
    {
        $headers = $request['headers'];
        // Do not trust loopback alone: browsers and other local processes can reach it.
        $expected = 'Bearer ' . $this->token;
        if (!hash_equals($expected, (string) ($headers['authorization'] ?? '')) || isset($headers['origin'])) {
            self::respond($conn, 403, [], 'Forbidden');
            return;
        }
        if ($request['path'] !== '/mcp') {
            self::respond($conn, 404, [], 'Not found');
            return;
        }
        if ($request['method'] !== 'POST') {
            self::respond($conn, 405, ['Allow' => 'POST'], 'Method not allowed');
            return;
        }
        $body = $request['body'];
        if (strlen($body) > 1024 * 1024) {
            self::respond($conn, 413, [], 'Request too large');
            return;
        }
        $message = json_decode($body, true);
        if (!is_array($message)) {
            self::respond($conn, 400, [], 'Invalid JSON');
            return;
        }
        Async::spawn(function () use ($conn, $message): void {
            try {
                if ($this->socket === null || $conn->isClosed()) {
                    return;
                }
                $answer = $this->bridge->dispatch($message);
                if (!$conn->isClosed()) {
                    if ($answer === null) {
                        self::respond($conn, 202, [], '');
                    } else {
                        self::respond($conn, 200, ['Content-Type' => 'application/json'], json_encode($answer, JSON_THROW_ON_ERROR));
                    }
                }
            } catch (Throwable $error) {
                if (!$conn->isClosed()) {
                    self::respond($conn, 500, [], 'Tool bridge request failed');
                }
            }
        });
    }

    private static function respond(Connection $conn, int $status, array $headers, string $body): void
    {
        $conn->sendResponse($status, ['Connection' => 'close', ...$headers], $body);
        $conn->closeAfterSend();
    }

    public function stop(): void
    {
        if ($this->watcher !== null) {
            Loop::get()->cancel($this->watcher);
            $this->watcher = null;
        }
        foreach ($this->connections as $conn) {
            $conn->close();
        }
        $this->connections = [];
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
        $this->socket = null;
        $this->url = null;
        $this->token = null;
    }
}
