<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\Ai\ImageContent;
use Pig\Async\Async;
use Pig\CodingAgent\Auth;
use Pig\CodingAgent\CodingAgent;
use Pig\CodingAgent\Extensions\Events\InputEvent;
use Pig\CodingAgent\Extensions\Events\SessionShutdownEvent;
use Pig\CodingAgent\Extensions\Events\SessionStartEvent;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\ExtensionUi;
use Pig\CodingAgent\Settings;
use Pig\CodingAgent\Tools\ExternalTool;
use Pig\Mcp\Transports\StdioTransport;
use PigAgy\AcpAgent;
use PigAgy\AcpClient;
use PigAgy\AcpInputRouter;
use PigAgy\ToolBridge;

final class AgentModeTest extends TestCase
{
    private function agent(): AcpAgent
    {
        return new AcpAgent(static fn (string $cwd, Closure $update, Closure $permission): AcpClient => new AcpClient(
            new StdioTransport(PHP_BINARY, [__DIR__ . '/fixtures/fake-acp.php'], cwd: $cwd),
            $update,
            $permission,
        ));
    }

    public function testInteractiveAgentKeepsNativeConversationAndUsesActualHostSearchTools(): void
    {
        $root = sys_get_temp_dir() . '/pig-agy-agent-test-' . bin2hex(random_bytes(8));
        mkdir($root, 0700);
        mkdir($root . '/project', 0700);
        mkdir($root . '/home', 0700);
        file_put_contents($root . '/project/sample.txt', 'sample payload for ACP');
        file_put_contents($root . '/outside.txt', 'synthetic outside payload');
        file_put_contents($root . '/project/blocked.txt', 'must not be disclosed');
        if (PHP_OS_FAMILY !== 'Windows') {
            symlink($root . '/outside.txt', $root . '/project/link.txt');
        }
        file_put_contents($root . '/gate.php', <<<'PHP'
<?php
return static function (\Pig\CodingAgent\Extensions\ExtensionApi $api): void {
    $api->on('tool_call', static function ($event) {
        return $event->toolName === 'read' && ($event->input['path'] ?? null) === 'blocked.txt'
            ? new \Pig\CodingAgent\Extensions\Results\ToolCallEventResult(block: true, reason: 'fixture hook denied')
            : null;
    });
};
PHP);
        $environment = [];
        foreach (['HOME' => $root . '/home', 'PIG_CODING_AGENT_DIR' => $root . '/home', 'PI_HOME' => $root . '/home', 'PIG_OFFLINE' => '1'] as $key => $value) {
            $environment[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        ExternalTool::forget();
        try {
            $confirmations = [];
            $approveHost = true;
            $approveAcp = true;
            $menuValue = 'fixture-deep';
            $configMenus = [];
            $displayEvents = [];
            $ui = $this->createStub(ExtensionUi::class);
            $ui->method('select')->willReturnCallback(static function (string $heading, array $choices) use (&$confirmations, &$approveHost, &$approveAcp, &$menuValue, &$configMenus): ?string {
                if (in_array($heading, ['Antigravity Model', 'Antigravity Thinking Level', 'Antigravity Mode'], true)) {
                    $configMenus[] = [$heading, $choices];
                    if ($menuValue !== null) {
                        foreach ($choices as $choice) {
                            if (str_contains($choice, '[' . $menuValue . ']')) {
                                return $choice;
                            }
                        }
                    }
                    return null;
                }
                [$title, $message] = explode("\n", $heading, 2);
                self::assertSame(['Reject', $title === 'Start Antigravity ACP?' ? 'Allow project reads for this session' : 'Allow once'], $choices);
                $confirmations[] = [$title, $message];
                $approved = str_starts_with($title, 'Antigravity requests pig tool:') ? $approveHost : ($title === 'Antigravity tool permission (once)' ? $approveAcp : true);
                return $approved ? $choices[1] : 'Reject';
            });
            $pig = getenv('PIG_DIR') ?: dirname(__DIR__, 2) . '/pig';
            $startHost = static function () use ($root, $pig, $ui, &$displayEvents) {
                $settings = Settings::load($root . '/project', $root . '/home');
                $started = Async::run(static fn () => CodingAgent::session(
                    $root . '/project',
                    $settings,
                    Auth::inMemory($settings),
                    model: 'claude-sonnet-4-6',
                    provider: 'anthropic',
                    apiKey: 'fixture-only',
                    save: false,
                    withSkills: false,
                    withPromptTemplates: false,
                    withContextFiles: false,
                    tools: ['read', 'find', 'grep', 'bash', 'codemode'],
                    extensionPaths: [$pig . '/extensions/pig-codemode/index.php', $root . '/gate.php'],
                ));
                $started->extensionRunner->wire($started->session, $ui, static function () use (&$displayEvents) {
                    return new \Pig\CodingAgent\Rpc\RpcToolExecutionRenderer(static function (array $event) use (&$displayEvents): void {
                        $displayEvents[] = $event;
                    });
                });
                return $started;
            };
            $started = $startHost();
            $agent = $this->agent();
            Async::run(function () use ($agent, $started, &$confirmations, &$approveHost, &$approveAcp, &$menuValue, &$configMenus, &$displayEvents): void {
                $runner = $started->extensionRunner;
                $runner->emit(new SessionStartEvent());
                try {
                    $context = $runner->context();
                    self::assertTrue($context->hasUi);
                    $tools = array_column($started->session->allTools(), null, 'name');
                    self::assertSame('model-only', $tools['codemode']['exposure']);
                    self::assertTrue($tools['codemode']['active']);
                    $directBridge = ToolBridge::forSession($context, ['codemode']);
                    self::assertSame([], $directBridge->dispatch(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['result']['tools']);
                    // Selecting a model starts an authorized ACP session but never submits a prompt.
                    self::assertSame(['ok' => true, 'message' => 'Antigravity Model: Fixture Deep [fixture-deep]'], $agent->configure('model', $context));
                    self::assertContains('Fixture Fast [fixture-fast] (current)', $configMenus[0][1]);
                    self::assertSame(['ok' => true, 'message' => 'Antigravity Thinking Level: High [high]'], $agent->configure('thought_level', $context, 'high'));
                    self::assertFalse($agent->configure('thought_level', $context, 'low')['ok']); // no longer offered after switching model
                    self::assertFalse($agent->configure('model', $context, 'not-offered')['ok']);
                    $menuValue = null;
                    self::assertSame('Selection cancelled.', $agent->configure('thought_level', $context)['message']);
                    self::assertContains('High [high] (current)', $configMenus[1][1]);
                    self::assertCount(1, $confirmations); // configuration never executes a host tool
                    $router = new AcpInputRouter();
                    $router->enable($context);
                    $first = null;
                    $routed = $router->handle(new InputEvent('fixture-agent-read'), $context, static function (string $text, ExtensionContext $ctx, array $images) use ($agent, &$first): void {
                        $first = $agent->prompt($text, $ctx, $images);
                    });
                    self::assertSame('handled', $routed->action);
                    $router->disable($context);
                    self::assertStringStartsWith('Turn 1:', $first['text']);
                    self::assertStringContainsString('sample payload for ACP', $first['text']);
                    self::assertSame('fixture-agent-read', $first['display']['prompt']);
                    self::assertSame('fixture-deep', $first['display']['model']);
                    self::assertSame('high', $first['display']['thinking']);
                    self::assertSame('auto', $first['display']['mode']);
                    self::assertSame('(agy) fixture-deep • high · auto', $agent->modelLabel());
                    self::assertSame(['used' => 1200, 'size' => 200000], $first['display']['usage']);
                    self::assertSame('ACP context: 1,200/200,000 (0.6%)', $agent->usageLine());
                    self::assertSame('Fixture reasoning', $first['display']['thought']);
                    self::assertCount(2, $first['display']['tools']); // native observation + one actual pig execution, no duplicate MCP card
                    self::assertSame(['agy', 'pig'], array_column($first['display']['tools'], 'source'));
                    self::assertSame(['Fixture native action', 'read'], array_column($first['display']['tools'], 'name'));
                    self::assertSame(['completed', 'completed'], array_column($first['display']['tools'], 'status'));
                    self::assertStringContainsString('sample payload for ACP', $first['display']['tools'][1]['result']['content'][0]['text']);
                    self::assertStringNotContainsString('native raw data', json_encode($first['display'], JSON_THROW_ON_ERROR));
                    self::assertTrue($first['display']['nativeCards']);
                    $starts = array_values(array_filter($displayEvents, static fn (array $event): bool => $event['type'] === 'tool_execution_start'));
                    $ends = array_values(array_filter($displayEvents, static fn (array $event): bool => $event['type'] === 'tool_execution_end'));
                    self::assertSame(['read', 'agy/Fixture native action'], array_column($starts, 'toolName'));
                    self::assertSame(array_column($starts, 'toolCallId'), array_column($ends, 'toolCallId'));
                    self::assertStringContainsString('sample payload for ACP', $ends[0]['result']['content'][0]['text']);
                    self::assertSame('Status: completed', $ends[1]['result']['content'][0]['text']);
                    self::assertSame([], CodingAgent::toLlm($started->session->messages()));
                    self::assertCount(3, $started->session->messages()); // prompt and exactly two display-only tool records
                    self::assertSame('Antigravity Model: Fixture Fast [fixture-fast]', $agent->configure('model', $context, 'fixture-fast')['message']);
                    self::assertFalse($agent->configure('thought_level', $context, 'high')['ok']);
                    self::assertSame('Antigravity Mode: Plan [plan]', $agent->configure('mode', $context, 'plan')['message']);
                    self::assertFalse($agent->configure('mode', $context, 'not-offered')['ok']);
                    $second = $agent->prompt('fixture-agent-read-config-update', $context);
                    self::assertSame('plan', $second['display']['mode']);
                    self::assertStringStartsWith('Turn 2:', $second['text']);
                    self::assertSame('Selection cancelled.', $agent->configure('thought_level', $context)['message']);
                    self::assertContains('Medium [medium] (current)', $configMenus[2][1]);
                    self::assertSame('Selection cancelled.', $agent->configure('mode', $context)['message']);
                    self::assertContains('Plan [plan] (current) — Plan carefully.', $configMenus[3][1]);
                    self::assertStringContainsString('sample payload for ACP', $second['text']);
                    self::assertSame('end_turn', $second['stopReason']);
                    self::assertSame(3, count($confirmations)); // startup and one ACP request per call, no host duplicate
                    self::assertStringContainsString('sample.txt', $confirmations[2][1]);
                    $image = $agent->prompt('fixture-agent-image', $context, [new ImageContent('aW1hZ2UtZml4dHVyZQ==', 'image/png')]);
                    self::assertStringEndsWith('image received', $image['text']);
                    self::assertSame(1, $image['display']['inputImages']);
                    self::assertStringNotContainsString('aW1hZ2UtZml4dHVyZQ==', json_encode($image['display'], JSON_THROW_ON_ERROR));
                    $approveHost = false;
                    self::assertStringContainsString('sample payload for ACP', $agent->prompt('fixture-agent-read-no-acp', $context)['text']);
                    self::assertCount(3, $confirmations); // official ACP did not ask; explicit project grant covers it
                    self::assertStringContainsString('fixture hook denied', $agent->prompt('fixture-agent-read-blocked', $context)['text']);
                    self::assertCount(3, $confirmations); // original pig hook was not skipped
                    self::assertStringContainsString('Pig tool permission denied', $agent->prompt('fixture-agent-read-outside', $context)['text']);
                    if (PHP_OS_FAMILY !== 'Windows') {
                        self::assertStringContainsString('Pig tool permission denied', $agent->prompt('fixture-agent-read-symlink', $context)['text']);
                    }
                    self::assertStringContainsString('Pig tool permission denied', $agent->prompt('fixture-agent-read-mismatch', $context)['text']);
                    $before = count($confirmations);
                    self::assertStringContainsString('synthetic outside payload', $agent->prompt('fixture-agent-read-outside-approved', $context)['text']);
                    self::assertCount($before + 1, $confirmations); // exact ACP approval also covers a one-time outside read
                    $again = $agent->prompt('fixture-agent-read-outside-twice', $context)['text'];
                    self::assertStringContainsString('synthetic outside payload', $again);
                    self::assertStringContainsString('Pig tool permission denied', $again); // receipt consumed, cannot replay it
                    $approveHost = true;
                    $grep = $agent->prompt('fixture-agent-grep', $context)['text'];
                    self::assertStringContainsString(ExternalTool::has('rg') ? 'sample payload for ACP' : 'not installed', $grep);
                    $find = $agent->prompt('fixture-agent-find', $context)['text'];
                    self::assertStringContainsString(ExternalTool::has('fd') ? 'sample.txt' : 'not installed', $find);

                    // Even if enabled in pig, neither bash nor model-only codemode is published.
                    self::assertStringEndsWith('not exposed', $agent->prompt('fixture-agent-bash', $context)['text']);
                    self::assertStringEndsWith('not exposed', $agent->prompt('fixture-agent-codemode', $context)['text']);
                    $approveAcp = false;
                    self::assertStringEndsWith('ACP permission denied', $agent->prompt('fixture-agent-read', $context)['text']);
                    $approveAcp = true;
                    $started->session->setActiveTools(['codemode']);
                    self::assertStringEndsWith('not exposed', $agent->prompt('fixture-agent-read', $context)['text']);
                    self::assertFalse($agent->isBusy());
                    $agent->close();
                    self::assertNull($agent->usageLine());
                    $started->session->setActiveTools(['find']);
                    $fresh = $agent->prompt('fixture-agent-bash', $context);
                    self::assertStringStartsWith('Turn 1:', $fresh['text']);
                    self::assertSame('auto', $fresh['display']['mode']);
                    $started->session->setActiveTools(['read']);
                    $approveHost = false;
                    self::assertStringContainsString('Pig tool permission denied', $agent->prompt('fixture-agent-read-no-acp', $context)['text']);
                    // Starting a new session and activating a tool afterwards cannot inherit an old grant.
                    self::assertSame('Antigravity requests pig tool: read', $confirmations[array_key_last($confirmations)][0]);
                } finally {
                    $agent->close();
                    $runner->emit(new SessionShutdownEvent());
                }
            });

            // The existing exposure setting is the explicit opt-in, not an extension bypass.
            mkdir($root . '/project/.pig', 0700);
            foreach (['*', 'codemode'] as $exposureName) {
                file_put_contents($root . '/project/.pig/settings.json', json_encode(['toolExposure' => [$exposureName => 'direct']], JSON_THROW_ON_ERROR));
                $started = $startHost();
                $agent = $this->agent();
                $approveHost = false;
                $approveAcp = true;
                Async::run(function () use ($agent, $started, $exposureName, &$approveHost, &$approveAcp, &$confirmations): void {
                    $runner = $started->extensionRunner;
                    $runner->emit(new SessionStartEvent());
                    try {
                        $context = $runner->context();
                        $tools = array_column($started->session->allTools(), null, 'name');
                        self::assertSame('direct', $tools['codemode']['exposure']);
                        if ($exposureName === '*') {
                            self::assertStringEndsWith('not exposed', $agent->prompt('fixture-agent-codemode', $context)['text']);
                            return;
                        }
                        // The real MCP description includes common PHP signatures, so a separate
                        // script is not needed just to discover how to invoke a read tool.
                        $description = $agent->prompt('fixture-agent-codemode-catalog', $context)['text'];
                        self::assertStringContainsString('Available project read signatures:', $description);
                        self::assertStringContainsString('$tools->read(array{', $description);
                        self::assertStringContainsString('batch related calls into one script', $description);
                        // No startup read grant can preauthorize a script, even a read-only one.
                        self::assertStringContainsString('Pig tool permission denied', $agent->prompt('fixture-agent-codemode-no-acp', $context)['text']);
                        self::assertSame('Antigravity requests pig tool: codemode', $confirmations[array_key_last($confirmations)][0]);
                        self::assertStringContainsString('$tools->read', $confirmations[array_key_last($confirmations)][1]);

                        // Exact ACP approval avoids only the duplicate dialog, not the actual sandbox.
                        $before = count($confirmations);
                        $answer = $agent->prompt('fixture-agent-codemode', $context);
                        self::assertStringContainsString('sample payload for ACP', $answer['text']);
                        self::assertCount(1, $answer['display']['tools']);
                        self::assertSame('codemode', $answer['display']['tools'][0]['name']);
                        self::assertSame(['read'], array_column($answer['display']['tools'][0]['result']['details']['calls'], 'name'));
                        self::assertSame(['ok'], array_column($answer['display']['tools'][0]['result']['details']['calls'], 'status'));
                        self::assertCount($before + 1, $confirmations);

                        $approveHost = true;
                        $answer = $agent->prompt('fixture-agent-codemode-blocked', $context)['text'];
                        self::assertStringContainsString('fixture hook denied', $answer);
                        self::assertStringNotContainsString('must not be disclosed', $answer);
                        $approveAcp = false;
                        self::assertStringEndsWith('ACP permission denied', $agent->prompt('fixture-agent-codemode', $context)['text']);
                        $started->session->setActiveTools(['read']);
                        self::assertStringEndsWith('not exposed', $agent->prompt('fixture-agent-codemode', $context)['text']);
                    } finally {
                        $agent->close();
                        $runner->emit(new SessionShutdownEvent());
                    }
                });
            }
        } finally {
            ExternalTool::forget();
            foreach ($environment as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
            $iter = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($iter as $entry) {
                if ($entry->isDir() && !$entry->isLink()) {
                    rmdir($entry->getPathname());
                } else {
                    unlink($entry->getPathname());
                }
            }
            rmdir($root);
        }
    }

    public function testHeadlessContextCannotStartAConsumerAgent(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('trusted interactive pig session');
        $this->agent()->prompt('fixture-agent-read', new ExtensionContext(sys_get_temp_dir()));
    }
}
