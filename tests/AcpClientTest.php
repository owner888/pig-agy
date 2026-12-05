<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\Async\AbortController;
use Pig\Async\AbortError;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\Mcp\Transports\StdioTransport;
use PigAgy\AcpClient;

/** Protocol-only synthetic tests, with no host tools or native actions. */
final class AcpClientTest extends TestCase
{
    private function transport(): StdioTransport
    {
        return new StdioTransport(PHP_BINARY, [__DIR__ . '/fixtures/fake-native-acp.php', sys_get_temp_dir() . '/unused-' . bin2hex(random_bytes(8))]);
    }

    public function testPermissionReplyUsesOnlyAnOfferedOption(): void
    {
        Loop::reset();
        Async::run(function (): void {
            $selected = 'no';
            $client = new AcpClient($this->transport(), onPermission: static function (array $params) use (&$selected): ?string {
                Async::delay(0.001);
                return $selected;
            });
            try {
                $client->initialize();
                self::assertSame(['outcome' => 'selected', 'optionId' => 'no'], $client->request('fixture/permission', []));
                foreach (['invented', null] as $selected) {
                    self::assertSame(['outcome' => 'cancelled'], $client->request('fixture/permission', []));
                }
            } finally {
                $client->close();
            }
        });
    }

    public function testHostFilesystemAndTerminalRequestsAreNotImplemented(): void
    {
        Loop::reset();
        Async::run(function (): void {
            $client = new AcpClient($this->transport());
            try {
                $client->initialize();
                self::assertSame([
                    'fs/read_text_file' => \Pig\Mcp\Protocol\JsonRpc::METHOD_NOT_FOUND,
                    'fs/write_text_file' => \Pig\Mcp\Protocol\JsonRpc::METHOD_NOT_FOUND,
                    'terminal/create' => \Pig\Mcp\Protocol\JsonRpc::METHOD_NOT_FOUND,
                ], $client->request('fixture/host-boundaries', []));
            } finally {
                $client->close();
            }
        });
    }

    public function testTimeoutAbortAndChildExitSettlePendingRequests(): void
    {
        Loop::reset();
        Async::run(function (): void {
            $client = new AcpClient($this->transport());
            try {
                $client->initialize();
                try {
                    $client->request('fixture/hang', [], 0.05);
                    self::fail('Timeout expected');
                } catch (RuntimeException $error) {
                    self::assertStringContainsString('timed out', $error->getMessage());
                }
                $controller = new AbortController();
                Loop::get()->delay(0.05, static fn () => $controller->abort('Cancelled by test'));
                try {
                    $client->request('fixture/hang', [], signal: $controller->signal);
                    self::fail('Abort expected');
                } catch (AbortError $error) {
                    self::assertStringContainsString('Cancelled by test', $error->getMessage());
                }
                try {
                    $client->request('fixture/exit', [], 2);
                    self::fail('Closed connection expected');
                } catch (RuntimeException $error) {
                    self::assertStringContainsString('closed', $error->getMessage());
                }
            } finally {
                $client->close();
            }
        });
    }
}
