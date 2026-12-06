<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Async\Async;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Extensions\ExtensionUi;
use Pig\CodingAgent\Extensions\LoadedExtension;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\SessionManager;
use Pig\Mcp\Transports\StdioTransport;
use PigAgy\AcpAgent;
use PigAgy\AcpBinding;
use PigAgy\AcpClient;

final class ResumeTest extends TestCase
{
    /** @return array{ExtensionApi, ExtensionContext, AgentSession} */
    private function context(string $cwd, SessionManager $store, ExtensionUi $ui): array
    {
        $api = new ExtensionApi($cwd, 'fixture.php');
        $agent = new Agent(new AgentOptions(streamFn: static fn () => throw new LogicException('Pig must not call a model')));
        $runner = new ExtensionRunner([new LoadedExtension('fixture.php', 'fixture.php', 'fixture', $api)], $cwd, $store);
        $session = new AgentSession($agent, $cwd, $store, extensionRunner: $runner);
        $renderer = $this->createStub(\Pig\CodingAgent\ToolExecutionRenderer::class);
        $runner->wire($session, $ui, static fn () => $renderer);
        return [$api, $runner->context(), $session];
    }

    private function acp(string $statePath, ExtensionApi $api): AcpAgent
    {
        return new AcpAgent(static fn (string $cwd, Closure $update, Closure $permission): AcpClient => new AcpClient(
            new StdioTransport(PHP_BINARY, [__DIR__ . '/fixtures/fake-native-acp.php', $statePath], cwd: $cwd),
            $update,
            $permission,
        ), $api);
    }

    public function testReopenPigSessionRestoresOnlyItsOwnNativeConversation(): void
    {
        $root = sys_get_temp_dir() . '/pig-agy-resume-test-' . bin2hex(random_bytes(8));
        mkdir($root, 0700);
        mkdir($root . '/home', 0700);
        $environment = [];
        foreach (['PIG_CODING_AGENT_DIR', 'PI_HOME'] as $key) {
            $environment[$key] = getenv($key);
            putenv($key . '=' . $root . '/home');
        }
        $path = $root . '/session.jsonl';
        $stateFile = $root . '/fixture-state.json';
        $ui = $this->createStub(ExtensionUi::class);
        $headings = [];
        $ui->method('select')->willReturnCallback(static function (string $heading, array $choices) use (&$headings): string {
            $headings[] = $heading;
            self::assertSame(['Reject', 'Start with per-call review'], $choices);
            return 'Start with per-call review';
        });
        try {
            [$api, $ctx, $session] = $this->context($root, SessionManager::create($root, $path), $ui);
            $agent = $this->acp($stateFile, $api);
            Async::run(function () use ($ctx, $agent): void {
                try {
                    self::assertTrue($agent->configure('model', $ctx, 'fixture-two-high')['ok']);
                    self::assertSame('Turn 1: first', $agent->prompt('first', $ctx)['text']);
                } finally {
                    $agent->close();
                }
            });
            $binding = AcpBinding::load($ctx);
            self::assertNotNull($binding);
            self::assertFileExists($path);
            $session->dispose();

            [$api, $resumed, $session] = $this->context($root, SessionManager::open($path), $ui);
            self::assertSame($binding, AcpBinding::load($resumed));
            $agent = $this->acp($stateFile, $api);
            Async::run(function () use ($resumed, $agent): void {
                try {
                    self::assertSame('Turn 2: second', $agent->prompt('second', $resumed)['text']);
                    self::assertSame('agy/fixture-two • high', $agent->modelLabel());
                } finally {
                    $agent->close();
                }
            });
            self::assertTrue((bool) array_filter($headings, static fn (string $title): bool => str_starts_with($title, 'Resume Antigravity ACP?')));

            // A refusal to resume must not silently create a different conversation.
            unlink($stateFile);
            $agent = $this->acp($stateFile, $api);
            Async::run(function () use ($agent, $resumed): void {
                try {
                    $agent->prompt('never sent', $resumed);
                    self::fail('Resume should be rejected');
                } catch (RuntimeException $error) {
                    self::assertStringContainsString('Fixture conversation not found', $error->getMessage());
                }
            });
            self::assertSame($binding, AcpBinding::load($resumed));
            self::assertFileDoesNotExist($stateFile);
            Async::run(fn () => $agent->forget($resumed));
            self::assertNull(AcpBinding::load($resumed));
            self::assertTrue(AcpBinding::isOwned($resumed));

            // Copying a record to another pig session cannot grant it the remote binding.
            [$forkApi, $fork, $forkSession] = $this->context($root, SessionManager::create($root, $root . '/fork.jsonl'), $ui);
            $forkApi->appendEntry(AcpBinding::TYPE, ['pigSessionId' => $resumed->sessionManager->getSessionId(), ...$binding]);
            self::assertNull(AcpBinding::load($fork));
            self::assertFalse(AcpBinding::isOwned($fork));
            $forkSession->dispose();
            $agent = $this->acp($stateFile, $api);
            Async::run(function () use ($agent, $resumed): void {
                try {
                    self::assertSame('Turn 1: fresh', $agent->prompt('fresh', $resumed)['text']);
                } finally {
                    $agent->forget($resumed);
                }
            });
            $session->dispose();
        } finally {
            foreach (glob($root . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            foreach ($environment as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
            rmdir($root . '/home');
            rmdir($root);
        }
    }

    public function testWorkspacePathMustBeAGeneratedLocalName(): void
    {
        $this->expectException(RuntimeException::class);
        AcpBinding::workspace('../outside');
    }
}
