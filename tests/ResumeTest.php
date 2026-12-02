<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Async\Async;
use Pig\CodingAgent\Extensions\CustomToolSet;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Extensions\ExtensionUi;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Tools\ToolLoadout;
use Pig\Mcp\Transports\StdioTransport;
use PigAgy\AcpAgent;
use PigAgy\AcpBinding;
use PigAgy\AcpClient;

final class ResumeTest extends TestCase
{
    private function context(string $cwd, SessionManager $store, ExtensionUi $ui): ExtensionContext
    {
        $agent = new Agent(new AgentOptions(streamFn: static fn () => throw new LogicException('Pig must not call a model')));
        $runner = new ExtensionRunner([]);
        $loadout = new ToolLoadout($agent, $cwd, ['read'], new CustomToolSet([]), $runner);
        $loadout->apply();
        $session = new AgentSession($agent, $cwd, $store, null, $runner, loadout: $loadout);
        return new ExtensionContext($cwd, store: $store, ui: $ui, hasUi: true, session: $session);
    }

    private function acp(string $statePath): AcpAgent
    {
        return new AcpAgent(static fn (string $cwd, Closure $update, Closure $permission): AcpClient => new AcpClient(
            new StdioTransport(PHP_BINARY, [__DIR__ . '/fixtures/fake-acp.php', $statePath], cwd: $cwd),
            $update,
            $permission,
        ));
    }

    public function testReopenPigSessionRestoresOfficialConversationAndRefreshesToolBridge(): void
    {
        $root = sys_get_temp_dir() . '/pig-agy-resume-test-' . bin2hex(random_bytes(8));
        mkdir($root, 0700);
        file_put_contents($root . '/sample.txt', 'sample resume payload');
        $path = $root . '/session.jsonl';
        $stateFile = $root . '/fixture-state.json';
        $ui = $this->createStub(ExtensionUi::class);
        $headings = [];
        $ui->method('select')->willReturnCallback(static function (string $heading, array $choices) use (&$headings): string {
            $headings[] = $heading;
            return $choices[1];
        });
        try {
            $ctx = $this->context($root, SessionManager::create($root, $path), $ui);
            $agent = $this->acp($stateFile);
            Async::run(function () use ($ctx, $agent): void {
                try {
                    self::assertTrue($agent->configure('mode', $ctx, 'plan')['ok']);
                    $first = $agent->prompt('fixture-agent-read', $ctx);
                    self::assertStringStartsWith('Turn 1:', $first['text']);
                    self::assertStringContainsString('sample resume payload', $first['text']);
                    self::assertSame('plan', $first['display']['mode']);
                } finally {
                    $agent->close(); // lifecycle close, not explicit forget
                }
            });
            $binding = AcpBinding::load($ctx);
            self::assertNotNull($binding);
            self::assertFileExists($path);

            // A new AgentSession reads the binding from disk, not from an old PHP object.
            $resumed = $this->context($root, SessionManager::open($path), $ui);
            self::assertSame($binding, AcpBinding::load($resumed));
            $agent = $this->acp($stateFile);
            Async::run(function () use ($resumed, $agent): void {
                try {
                    $second = $agent->prompt('fixture-agent-read', $resumed);
                    self::assertStringStartsWith('Turn 2:', $second['text']);
                    self::assertStringContainsString('sample resume payload', $second['text']);
                    self::assertSame('plan', $second['display']['mode']); // not reset to the new-session default auto
                } finally {
                    $agent->close();
                }
            });
            self::assertTrue((bool) array_filter($headings, static fn (string $title): bool => str_starts_with($title, 'Resume Antigravity ACP?')));

            // A server refusing a resume does not trigger session/new or a model prompt.
            unlink($stateFile);
            $agent = $this->acp($stateFile);
            Async::run(function () use ($agent, $resumed): void {
                try {
                    $agent->prompt('fixture-agent-read', $resumed);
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

            // Copying a custom entry to a different pig session is not an ACP fork.
            $fork = $this->context($root, SessionManager::create($root, $root . '/fork.jsonl'), $ui);
            $fork->session->appendHookEntry(AcpBinding::TYPE, ['pigSessionId' => $resumed->session->sessionId(), ...$binding]);
            self::assertNull(AcpBinding::load($fork));
            self::assertFalse(AcpBinding::isOwned($fork));
            $agent = $this->acp($stateFile);
            Async::run(function () use ($agent, $resumed): void {
                try {
                    $fresh = $agent->prompt('fixture-agent-read', $resumed);
                    self::assertStringStartsWith('Turn 1:', $fresh['text']);
                    self::assertSame('auto', $fresh['display']['mode']);
                } finally {
                    $agent->forget($resumed);
                }
            });
        } finally {
            foreach (glob($root . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($root);
        }
    }

    public function testWorkspacePathMustBeAGeneratedLocalName(): void
    {
        $this->expectException(RuntimeException::class);
        AcpBinding::workspace('../outside');
    }
}
