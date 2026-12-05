<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\CodingAgent;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Extensions\ExtensionUi;
use Pig\CodingAgent\Extensions\LoadedExtension;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\ToolExecutionRenderer;
use Pig\Mcp\Transports\StdioTransport;
use PigAgy\AcpAgent;
use PigAgy\AcpBinding;
use PigAgy\AcpClient;
use PigAgy\AcpTranscript;
use PigAgy\AcpTranscriptRenderer;

/** The migrated Agent does not advertise or execute pig host tools. All subprocesses are fixtures. */
final class NativeAgentTest extends TestCase
{
    public function testMissingNativeRendererRefusesBeforeOpeningAConversation(): void
    {
        $api = new ExtensionApi();
        $agent = new AcpAgent(static fn () => throw new LogicException('Must not connect without a renderer'), $api);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Native ACP display needs the current session renderer');
        $agent->prompt('fixture', new \Pig\CodingAgent\Extensions\ExtensionContext('.'));
    }

    public function testNativeConversationPersistsResumesAndCancelsWithoutHostTools(): void
    {
        Loop::reset();
        $root = sys_get_temp_dir() . '/pig-agy-native-' . bin2hex(random_bytes(8));
        mkdir($root, 0700);
        $path = $root . '/session.jsonl';
        $state = $root . '/state.json';
        $agent = null;
        $session = null;
        $workspace = null;
        $approvals = [];
        $cancelled = false;
        $ui = $this->createStub(ExtensionUi::class);
        $ui->method('select')->willReturnCallback(static function (string $title, array $choices) use (&$approvals): string {
            $approvals[] = $choices;
            if (str_starts_with($title, 'Antigravity tool permission')) {
                self::assertSame(['Reject', 'Allow once'], $choices);
                return 'Reject';
            }
            self::assertStringContainsString('Pig host tools, project context and skills are not shared', $title);
            self::assertSame(['Reject', 'Continue without pig tools'], $choices);
            return 'Continue without pig tools';
        });
        $ui->method('setWidget')->willReturnCallback(static function (string $key, mixed $content) use (&$agent, &$cancelled): void {
            if ($key === 'agy-response' && !$cancelled && is_array($content) && str_contains(implode("\n", $content), 'Partial fixture response')) {
                $cancelled = true;
                Loop::get()->defer(static fn () => $agent->cancel());
            }
        });
        $renderer = $this->createStub(ToolExecutionRenderer::class);
        $open = static function (SessionManager $store) use ($root, $state, $ui, $renderer): array {
            $api = new ExtensionApi($root, 'fixture-native.php');
            $runner = new ExtensionRunner([new LoadedExtension('fixture-native.php', 'fixture-native.php', 'fixture-native', $api)], $root, $store);
            $session = new AgentSession(new Agent(new AgentOptions(streamFn: static fn () => throw new LogicException('No pig model request'))), $root, $store, extensionRunner: $runner);
            $session->setMode('rpc');
            $runner->wire($session, $ui, static fn () => $renderer);
            $agent = new AcpAgent(static fn (string $cwd, Closure $update, Closure $permission): AcpClient => new AcpClient(new StdioTransport(PHP_BINARY, [__DIR__ . '/fixtures/fake-native-acp.php', $state], cwd: $cwd), $update, $permission), $api);
            return [$api, $runner->context(), $agent, $session];
        };
        try {
            [$api, $ctx, $agent, $session] = $open(SessionManager::create($root, $path));
            Async::run(function () use ($agent, $ctx, $api, $session, &$workspace): void {
                self::assertFalse($agent->configure('mode', $ctx)['ok']);
                self::assertNull(AcpBinding::load($ctx), 'permission-mode requests must not open a conversation');
                $model = $agent->configure('model', $ctx, 'fixture-two-high');
                self::assertTrue($model['ok']);
                self::assertSame('agy/fixture-two • high', $agent->modelLabel());
                self::assertSame('fixture-two', $agent->currentModelRow());
                self::assertSame('high', $agent->currentThinkingLevel());
                self::assertSame(['low', 'high'], $agent->thinkingLevels());
                self::assertTrue($agent->configure('thought_level', $ctx, 'low')['ok']);
                self::assertSame('fixture-two', $agent->currentModelRow());
                self::assertSame('low', $agent->currentThinkingLevel());
                self::assertFalse($agent->configure('thought_level', $ctx, 'max')['ok']);
                self::assertTrue($agent->configure('thought_level', $ctx, 'high')['ok']);
                $answer = $agent->prompt('first fixture', $ctx);
                self::assertSame('Turn 1: first fixture', $answer['text']);
                self::assertArrayNotHasKey('tools', $answer['display']);
                $api->sendMessage(['customType' => AcpTranscriptRenderer::TYPE, 'content' => [], 'display' => true, 'details' => AcpTranscript::replyRecord($answer['display'])], ['triggerTurn' => false]);
                self::assertSame('first fixture', $api->getSessionName());
                self::assertSame([], CodingAgent::toLlm($session->messages()));
                $binding = AcpBinding::load($ctx);
                self::assertSame('fixture-native', $binding['sessionId']);
                $workspace = AcpBinding::workspace($binding['workspace']);
                $agent->close();
            });
            self::assertFileExists($path);
            $session->dispose();
            [$api, $ctx, $agent, $session] = $open(SessionManager::open($path));
            Async::run(function () use ($agent, $ctx, $api): void {
                self::assertSame('Turn 2: second fixture', $agent->prompt('second fixture', $ctx)['text']);
                self::assertSame('first fixture', $api->getSessionName());
                self::assertSame('Permission rejected', $agent->prompt('permission fixture', $ctx)['text']);
                $answer = $agent->prompt('cancel fixture', $ctx);
                self::assertSame('cancelled', $answer['stopReason']);
                self::assertSame('Partial fixture response', $answer['text']);
                $agent->close();
            });
            self::assertTrue($cancelled);
            self::assertSame([['Reject', 'Continue without pig tools'], ['Reject', 'Continue without pig tools'], ['Reject', 'Allow once']], $approvals);
        } finally {
            if ($agent !== null) {
                Async::run(static fn () => $agent->close());
            }
            $session?->dispose();
            if ($workspace !== null && is_dir($workspace) && scandir($workspace) === ['.', '..']) {
                rmdir($workspace);
            }
            foreach (glob($root . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($root);
        }
    }
}
