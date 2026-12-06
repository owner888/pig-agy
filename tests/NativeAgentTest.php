<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Agent\AgentToolResult;
use Pig\Agent\ToolExecutionEndEvent;
use Pig\Agent\ToolExecutionStartEvent;
use Pig\Agent\ToolExecutionUpdateEvent;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\CodingAgent;
use Pig\CodingAgent\Extensions\CustomToolSet;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Extensions\ExtensionUi;
use Pig\CodingAgent\Extensions\LoadedExtension;
use Pig\CodingAgent\Extensions\RegisteredTool;
use Pig\CodingAgent\Extensions\ToolDefinition;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\ToolExecutionRenderer;
use Pig\CodingAgent\Tools\ToolLoadout;
use Pig\Mcp\Transports\StdioTransport;
use PigAgy\AcpAgent;
use PigAgy\AcpBinding;
use PigAgy\AcpClient;
use PigAgy\AcpTranscript;
use PigAgy\AcpTranscriptRenderer;

/** The host bridge and every confirmation dialog of the migrated native Agent. All subprocesses are fixtures. */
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

    public function testNativeConversationBridgesHostToolsAndPersistsWithoutReplayingThem(): void
    {
        Loop::reset();
        $root = sys_get_temp_dir() . '/pig-agy-native-' . bin2hex(random_bytes(8));
        mkdir($root, 0700);
        mkdir($root . '/project', 0700);
        mkdir($root . '/home', 0700);
        $environment = [];
        foreach (['HOME', 'PIG_CODING_AGENT_DIR', 'PI_HOME'] as $key) {
            $environment[$key] = getenv($key);
            putenv($key . '=' . $root . '/home');
        }
        file_put_contents($root . '/project/sample.txt', 'sample payload for ACP');
        file_put_contents($root . '/outside.txt', 'synthetic outside payload');
        $cwd = $root . '/project';
        $path = $root . '/session.jsonl';
        $state = $root . '/state.json';
        $agent = null;
        $session = null;
        $workspace = null;
        $approvals = [];
        $hostDialogs = [];
        $events = [];
        $cancelled = false;
        $ui = $this->createStub(ExtensionUi::class);
        $ui->method('getToolsExpanded')->willReturn(true);
        $ui->method('select')->willReturnCallback(static function (string $title, array $choices) use (&$approvals, &$hostDialogs): string {
            $approvals[] = $choices;
            [$heading] = explode("\n", $title, 2);
            if ($heading === 'Antigravity tool permission') {
                self::assertSame(['Always allow (this conversation)', 'Allow once', 'Reject'], $choices);
                return str_contains($title, 'Synthetic action') ? 'Reject' : 'Allow once';
            }
            if (str_starts_with($heading, 'Antigravity requests pig tool:')) {
                $hostDialogs[] = [$heading, $title];
                self::assertSame(['Always allow (this conversation)', 'Allow once', 'Reject'], $choices);
                return 'Always allow (this conversation)';
            }
            self::assertStringContainsString('Grant project reads inside:', $title);
            self::assertStringContainsString(str_starts_with($heading, 'Resume') ? 'Resume the saved native mode' : 'Default native mode: auto', $title);
            self::assertStringContainsString('Pig permission hooks still apply', $title);
            self::assertSame(['Reject', 'Allow project reads for this session'], $choices);
            return 'Allow project reads for this session';
        });
        $ui->method('setWidget')->willReturnCallback(static function (string $key, mixed $content) use (&$agent, &$cancelled): void {
            if ($key === 'agy-response' && !$cancelled && is_array($content) && str_contains(implode("\n", $content), 'Partial fixture response')) {
                $cancelled = true;
                Loop::get()->defer(static fn () => $agent->cancel());
            }
        });
        $renderer = $this->createStub(ToolExecutionRenderer::class);
        $renderer->method('start')->willReturnCallback(static function (ToolExecutionStartEvent $event) use (&$events): void {
            $events[] = ['start', $event->toolName, $event->arguments];
        });
        $renderer->method('update')->willReturnCallback(static function (ToolExecutionUpdateEvent $event) use (&$events): void {
            $events[] = ['update', $event->toolName];
        });
        $renderer->method('finish')->willReturnCallback(static function (ToolExecutionEndEvent $event) use (&$events): void {
            $events[] = ['finish', $event->toolName, $event->isError];
        });
        $open = static function (SessionManager $store, ?bool $skipPermissions = null, ?bool $skipHostReview = null, ?bool $skipStartupApproval = null, ?Closure $onConnect = null) use ($root, $cwd, $state, $ui, $renderer): array {
            $api = new ExtensionApi($root, 'fixture-native.php');
            $runner = new ExtensionRunner([new LoadedExtension('fixture-native.php', 'fixture-native.php', 'fixture-native', $api)], $root, $store);
            $agent = new Agent(new AgentOptions(streamFn: static fn () => throw new LogicException('No pig model request')));
            $loadout = new ToolLoadout($agent, $cwd, ['read', 'find', 'grep'], new CustomToolSet(), $runner);
            $loadout->apply();
            $session = new AgentSession($agent, $cwd, $store, extensionRunner: $runner, loadout: $loadout);
            $session->setMode('rpc');
            $runner->wire($session, $ui, static fn () => $renderer);
            $connect = static function (string $workspace, Closure $update, Closure $permission, bool $skip) use ($state, $onConnect): AcpClient {
                $onConnect?->__invoke($skip);
                return new AcpClient(new StdioTransport(PHP_BINARY, [__DIR__ . '/fixtures/fake-native-acp.php', $state], cwd: $workspace), $update, $permission);
            };
            $agent = new AcpAgent($connect, $api, null, $skipPermissions, $skipHostReview, $skipStartupApproval);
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
            Async::run(function () use ($agent, $ctx, $api, &$events, &$approvals, &$hostDialogs): void {
                $bridge = $agent->prompt('bridge fixture', $ctx);
                self::assertStringContainsString('sample payload for ACP', $bridge['text']);
                self::assertArrayNotHasKey('tools', $bridge['display']);

                $outside = $agent->prompt('bridge outside fixture', $ctx);
                self::assertSame(2, substr_count($outside['text'], 'synthetic outside payload'));
                // The first outside read asks pig; the second is covered by "always" for this conversation.
                self::assertCount(1, array_filter($hostDialogs, static fn (array $dialog): bool => str_starts_with($dialog[0], 'Antigravity requests pig tool:')));

                self::assertSame('Turn 4: second fixture', $agent->prompt('second fixture', $ctx)['text']);
                self::assertSame('first fixture', $api->getSessionName());
                self::assertSame('Permission rejected', $agent->prompt('permission fixture', $ctx)['text']);
                $answer = $agent->prompt('cancel fixture', $ctx);
                self::assertSame('cancelled', $answer['stopReason']);
                self::assertSame('Partial fixture response', $answer['text']);

                // Host cards carry the real pig tool name, arguments and results, once.
                $starts = array_values(array_filter($events, static fn (array $event): bool => $event[0] === 'start' && !str_starts_with($event[1], 'agy/')));
                self::assertSame(['read', 'read', 'read'], array_column($starts, 1));
                self::assertSame([['path' => 'sample.txt'], ['path' => '../outside.txt'], ['path' => '../outside.txt']], array_column($starts, 2));
                self::assertSame(3, count(array_filter($events, static fn (array $event): bool => $event[0] === 'finish' && $event[1] === 'read')));
                self::assertSame([], array_values(array_filter($events, static fn (array $event): bool => str_starts_with($event[1], 'agy/mcp_pig-tools'))));

                $agent->close();
            });
            self::assertTrue($cancelled);
            // Start, resume, one ACP review per host call, one host review, the synthetic review.
            self::assertSame([
                ['Reject', 'Allow project reads for this session'],
                ['Reject', 'Allow project reads for this session'],
                ['Always allow (this conversation)', 'Allow once', 'Reject'],
                ['Always allow (this conversation)', 'Allow once', 'Reject'],
                ['Always allow (this conversation)', 'Allow once', 'Reject'],
                ['Always allow (this conversation)', 'Allow once', 'Reject'],
            ], $approvals);
        } finally {
            if ($agent !== null) {
                Async::run(static fn () => $agent->close());
            }
            $session?->dispose();
            foreach ($environment as $key => $value) {
                $value === false ? putenv($key) : putenv($key . '=' . $value);
            }
            if ($workspace !== null && is_dir($workspace) && scandir($workspace) === ['.', '..']) {
                rmdir($workspace);
            }
            foreach (glob($root . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            foreach (glob($root . '/project/*') ?: [] as $file) {
                unlink($file);
            }
            rmdir($root . '/project');
            rmdir($root . '/home');
            rmdir($root);
        }
    }

    public function testThePersonSettingsAnswerEveryConfirmation(): void
    {
        Loop::reset();
        $root = sys_get_temp_dir() . '/pig-agy-skip-' . bin2hex(random_bytes(8));
        mkdir($root, 0700);
        mkdir($root . '/project', 0700);
        mkdir($root . '/home', 0700);
        $environment = [];
        foreach (['HOME', 'PIG_CODING_AGENT_DIR', 'PI_HOME'] as $key) {
            $environment[$key] = getenv($key);
            putenv($key . '=' . $root . '/home');
        }
        file_put_contents($root . '/project/sample.txt', 'sample payload for ACP');
        file_put_contents($root . '/outside.txt', 'synthetic outside payload');
        $path = $root . '/session.jsonl';
        $state = $root . '/state.json';
        $agent = null;
        $session = null;
        $approvals = [];
        $skip = [];
        $ui = $this->createStub(ExtensionUi::class);
        $ui->method('select')->willReturnCallback(static function (string $title, array $choices) use (&$approvals): string {
            $approvals[] = [$title, $choices];
            throw new LogicException('A skipped confirmation must not open a dialog');
        });
        $renderer = $this->createStub(ToolExecutionRenderer::class);
        $api = new ExtensionApi($root, 'fixture-native.php');
        $store = SessionManager::create($root, $path);
        $runner = new ExtensionRunner([new LoadedExtension('fixture-native.php', 'fixture-native.php', 'fixture-native', $api)], $root, $store);
        $pigAgent = new Agent(new AgentOptions(streamFn: static fn () => throw new LogicException('No pig model request')));
        $loadout = new ToolLoadout($pigAgent, $root . '/project', ['read', 'find', 'grep'], new CustomToolSet(), $runner);
        $loadout->apply();
        $session = new AgentSession($pigAgent, $root . '/project', $store, extensionRunner: $runner, loadout: $loadout);
        $session->setMode('rpc');
        $runner->wire($session, $ui, static fn () => $renderer);
        try {
            $agent = new AcpAgent(static function (string $workspace, Closure $update, Closure $permission, bool $skipPermissions) use ($state, &$skip): AcpClient {
                $skip[] = $skipPermissions;
                return new AcpClient(new StdioTransport(PHP_BINARY, [__DIR__ . '/fixtures/fake-native-acp.php', $state], cwd: $workspace), $update, $permission);
            }, $api, null, true, true, true);
            Async::run(function () use ($agent, $runner): void {
                $answer = $agent->prompt('bridge skip fixture', $runner->context());
                self::assertStringContainsString('synthetic outside payload', $answer['text']);
                $agent->close();
            });
            self::assertSame([true], $skip);
            self::assertSame([], $approvals);
        } finally {
            Async::run(static fn () => $agent?->close());
            $session->dispose();
            foreach (glob($root . '/*') ?: [] as $file) {
                is_file($file) ? unlink($file) : null;
            }
            unlink($root . '/project/sample.txt');
            rmdir($root . '/project');
            foreach ($environment as $key => $value) {
                $value === false ? putenv($key) : putenv($key . '=' . $value);
            }
            rmdir($root . '/home');
            rmdir($root);
        }
    }

    public function testTheBridgeExposesTheFullHostToolsetAndCodemodeByDefault(): void
    {
        Loop::reset();
        $root = sys_get_temp_dir() . '/pig-agy-tools-' . bin2hex(random_bytes(8));
        mkdir($root, 0700);
        mkdir($root . '/project', 0700);
        mkdir($root . '/home', 0700);
        $environment = [];
        foreach (['HOME', 'PIG_CODING_AGENT_DIR', 'PI_HOME'] as $key) {
            $environment[$key] = getenv($key);
            putenv($key . '=' . $root . '/home');
        }
        $session = null;
        $acp = null;
        try {
            $project = $root . '/project';
            $api = new ExtensionApi($root, 'fixture-native.php');
            $store = SessionManager::create($root, $root . '/session.jsonl');
            $runner = new ExtensionRunner([new LoadedExtension('fixture-native.php', 'fixture-native.php', 'fixture-native', $api)], $root, $store);
            $pig = new Agent(new AgentOptions(streamFn: static fn () => throw new LogicException('No pig model request')));
            // Registered like the real codemode tool: model-only and not active by default.
            $fixtureTool = static fn (string $name, string $description): RegisteredTool => new RegisteredTool('fixture.php', 'fixture.php', new ToolDefinition(
                $name,
                ucfirst($name),
                $description,
                ['type' => 'object', 'properties' => ['pattern' => ['type' => 'string']], 'required' => ['pattern']],
                static fn (): AgentToolResult => new AgentToolResult([]),
            ));
            $custom = new CustomToolSet([
                new RegisteredTool('fixture.php', 'fixture.php', new ToolDefinition(
                    'codemode',
                    'Codemode',
                    'Run a synthetic script.',
                    ['type' => 'object', 'properties' => ['code' => ['type' => 'string']], 'required' => ['code']],
                    static fn (): AgentToolResult => new AgentToolResult([]),
                    exposure: 'model-only',
                    defaultActive: false,
                )),
                $fixtureTool('ffgrep', 'Fast grep'),
                $fixtureTool('fffind', 'Fast find'),
            ]);
            $loadout = new ToolLoadout($pig, $project, ['read', 'edit', 'write', 'bash'], $custom, $runner);
            $loadout->apply();
            $session = new AgentSession($pig, $project, $store, extensionRunner: $runner, loadout: $loadout);
            $session->setMode('rpc');
            $renderer = $this->createStub(ToolExecutionRenderer::class);
            $runner->wire($session, $this->createStub(ExtensionUi::class), static fn () => $renderer);
            $before = $session->activeTools();
            self::assertNotContains('codemode', $before);
            $state = $root . '/state.json';
            $acp = new AcpAgent(static fn (string $cwd, Closure $update, Closure $permission): AcpClient => new AcpClient(
                new StdioTransport(PHP_BINARY, [__DIR__ . '/fixtures/fake-native-acp.php', $state], cwd: $cwd),
                $update,
                $permission,
            ), $api, null, false, false, true);
            $answer = Async::run(fn (): array => $acp->prompt('tools fixture', $runner->context()));
            $names = explode(',', substr($answer['text'], strlen('Turn 1: ')));
            foreach (['read', 'fffind', 'ffgrep', 'edit', 'write', 'bash', 'codemode'] as $name) {
                self::assertContains($name, $names);
            }
            // The plugin's tools replace the built-in find/grep for the bridge.
            self::assertNotContains('find', $names);
            self::assertNotContains('grep', $names);
            Async::run(static fn () => $acp->close());
            // The pig model's own loadout is put back when the ACP connection closes.
            $after = $session->activeTools();
            sort($before);
            sort($after);
            self::assertSame($before, $after);
            self::assertSame('model-only', array_column($session->allTools(), 'exposure', 'name')['codemode']);
        } finally {
            if ($acp !== null) {
                Async::run(static fn () => $acp->close());
            }
            $session?->dispose();
            foreach (glob($root . '/*') ?: [] as $file) {
                is_file($file) ? unlink($file) : null;
            }
            foreach ($environment as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
            rmdir($root . '/project');
            rmdir($root . '/home');
            rmdir($root);
        }
    }

    public function testAutomaticAndManualCompactionUseTheAdvertisedCommand(): void
    {
        Loop::reset();
        $root = sys_get_temp_dir() . '/pig-agy-compact-' . bin2hex(random_bytes(8));
        mkdir($root, 0700);
        mkdir($root . '/project', 0700);
        mkdir($root . '/home', 0700);
        $environment = [];
        foreach (['HOME', 'PIG_CODING_AGENT_DIR', 'PI_HOME'] as $key) {
            $environment[$key] = getenv($key);
            putenv($key . '=' . $root . '/home');
        }
        $session = null;
        $acp = null;
        try {
            $project = $root . '/project';
            $state = $root . '/state.json';
            $log = $root . '/prompts.log';
            $api = new ExtensionApi($root, 'fixture-native.php');
            $store = SessionManager::create($root, $root . '/session.jsonl');
            $runner = new ExtensionRunner([new LoadedExtension('fixture-native.php', 'fixture-native.php', 'fixture-native', $api)], $root, $store);
            $pig = new Agent(new AgentOptions(streamFn: static fn () => throw new LogicException('No pig model request')));
            $loadout = new ToolLoadout($pig, $project, ['read'], new CustomToolSet(), $runner);
            $loadout->apply();
            $session = new AgentSession($pig, $project, $store, extensionRunner: $runner, loadout: $loadout);
            $session->setMode('rpc');
            $renderer = $this->createStub(ToolExecutionRenderer::class);
            $runner->wire($session, $this->createStub(ExtensionUi::class), static fn () => $renderer);
            $acp = new AcpAgent(static fn (string $cwd, Closure $update, Closure $permission): AcpClient => new AcpClient(
                new StdioTransport(PHP_BINARY, [__DIR__ . '/fixtures/fake-native-acp.php', $state, $log], cwd: $cwd),
                $update,
                $permission,
            ), $api, null, false, false, true);
            Async::run(function () use ($acp, $runner, &$log): void {
                try {
                    $ctx = $runner->context();
                    // 90% usage and an advertised `compact` command: the turn triggers a second
                    // prompt with that command, not a model turn.
                    self::assertSame('Turn 1: usage fixture', $acp->prompt('usage fixture', $ctx)['text']);
                    self::assertSame("usage fixture\n/compact", trim((string) file_get_contents($log)));
                    $manual = $acp->compact($ctx);
                    self::assertTrue($manual['ok']);
                    self::assertSame('Antigravity compaction requested.', $manual['message']);
                    self::assertSame("usage fixture\n/compact\n/compact", trim((string) file_get_contents($log)));
                } finally {
                    $acp->close();
                }
            });
        } finally {
            if ($acp !== null) {
                Async::run(static fn () => $acp->close());
            }
            $session?->dispose();
            foreach (glob($root . '/*') ?: [] as $file) {
                is_file($file) ? unlink($file) : null;
            }
            foreach ($environment as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
            rmdir($root . '/project');
            rmdir($root . '/home');
            rmdir($root);
        }
    }
}