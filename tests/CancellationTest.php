<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Async\Async;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\LoadedExtension;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Extensions\ExtensionUi;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Test\GlobalThemeFixture;
use Pig\CodingAgent\Theme\Themes;
use Pig\Mcp\Transports\StdioTransport;
use Pig\Tui\TUI;
use PigAgy\AcpAgent;
use PigAgy\AcpClient;

final class CancellationTest extends TestCase
{
    use GlobalThemeFixture;

    public function testEscapeCancelsOfficialTurnAndKeepsPartialReplyAndConversation(): void
    {
        $this->exercise(false);
    }

    public function testUnacknowledgedCancellationClosesInsteadOfWaitingIndefinitely(): void
    {
        $this->exercise(true);
    }

    private function exercise(bool $hang): void
    {
        $this->setUpGlobalTheme();
        $root = sys_get_temp_dir() . '/pig-agy-cancel-test-' . bin2hex(random_bytes(8));
        mkdir($root, 0700);
        $api = new ExtensionApi($root, 'fixture.php');
        $agent = new AcpAgent(static fn (string $cwd, Closure $update, Closure $permission): AcpClient => new AcpClient(
            new StdioTransport(PHP_BINARY, [__DIR__ . '/fixtures/fake-native-acp.php', $root . '/state.json'], cwd: $cwd), $update, $permission,
        ), $api);
        try {
            $listener = null;
            $escapes = 0;
            $ui = $this->createStub(ExtensionUi::class);
            $tui = $this->createStub(TUI::class);
            $ui->method('select')->willReturnCallback(static fn ($title, array $choices): string => $choices[1]);
            $ui->method('onTerminalInput')->willReturnCallback(static function (callable $handler) use (&$listener): Closure {
                $listener = $handler;
                return static function () use (&$listener): void { $listener = null; };
            });
            $mounted = null;
            $check = static function () use (&$mounted, &$listener, &$escapes): void {
                if ($mounted === null) {
                    return;
                }
                $lines = implode("\n", $mounted->render(100));
                if (str_contains($lines, 'Partial fixture response') && $listener !== null && $escapes === 0) {
                    $escapes++;
                    self::assertSame(['consume' => true], $listener("\x1b"));
                }
            };
            $ui->method('setWidget')->willReturnCallback(static function (string $key, mixed $content) use ($tui, &$mounted, $check): void {
                if ($key !== 'agy-response' || !$content instanceof Closure) {
                    return;
                }
                // The live view is mounted once; later chunks update it and ask the TUI to render.
                $mounted = $content($tui, Themes::theme());
                $check();
            });
            $tui->method('requestRender')->willReturnCallback($check);
            $pig = new Agent(new AgentOptions(streamFn: static fn () => throw new LogicException('No pig model request')));
            $store = SessionManager::create($root, $root . '/session.jsonl');
            $runner = new ExtensionRunner([new LoadedExtension('fixture.php', 'fixture.php', 'fixture', $api)], $root, $store);
            $session = new AgentSession($pig, $root, $store, extensionRunner: $runner);
            $session->setMode('tui');
            $renderer = $this->createStub(\Pig\CodingAgent\ToolExecutionRenderer::class);
            $runner->wire($session, $ui, static fn () => $renderer);
            $ctx = $runner->context();
            Async::run(function () use ($agent, $ctx, $hang, &$listener, &$escapes): void {
                try {
                    if ($hang) {
                        try {
                            $agent->prompt('cancel hang fixture', $ctx);
                            self::fail('Cancellation timeout expected');
                        } catch (RuntimeException $error) {
                            self::assertStringContainsString('not acknowledged within 5 seconds', $error->getMessage());
                        }
                    } else {
                        $answer = $agent->prompt('cancel fixture', $ctx);
                        self::assertSame('cancelled', $answer['stopReason']);
                        self::assertSame('Partial fixture response', $answer['text']);
                        self::assertStringStartsWith('Turn 2:', $agent->prompt('second fixture', $ctx)['text']);
                    }
                    self::assertSame(1, $escapes);
                    self::assertNull($listener);
                    self::assertFalse($agent->cancel());
                } finally {
                    $agent->close();
                }
            });
        } finally {
            foreach (glob($root . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($root);
            $this->tearDownGlobalTheme();
        }
    }
}
