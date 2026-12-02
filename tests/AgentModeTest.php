<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\Async\Async;
use Pig\CodingAgent\Auth;
use Pig\CodingAgent\CodingAgent;
use Pig\CodingAgent\Extensions\Events\SessionShutdownEvent;
use Pig\CodingAgent\Extensions\Events\SessionStartEvent;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\ExtensionUi;
use Pig\CodingAgent\Settings;
use Pig\CodingAgent\Tools\ExternalTool;
use Pig\Mcp\Transports\StdioTransport;
use PigAgy\AcpAgent;
use PigAgy\AcpClient;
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
            $ui = $this->createStub(ExtensionUi::class);
            $ui->method('select')->willReturnCallback(static function (string $heading, array $choices) use (&$confirmations, &$approveHost, &$approveAcp, &$menuValue, &$configMenus): ?string {
                if (in_array($heading, ['Antigravity Model', 'Antigravity Thinking Level'], true)) {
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
            $started->extensionRunner->initialize(static fn () => $started->model, ui: $ui);
            $agent = $this->agent();
            Async::run(function () use ($agent, $started, &$confirmations, &$approveHost, &$approveAcp, &$menuValue, &$configMenus): void {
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
                    $first = $agent->prompt('fixture-agent-read', $context);
                    self::assertStringStartsWith('Turn 1:', $first['text']);
                    self::assertStringContainsString('sample payload for ACP', $first['text']);
                    self::assertSame('Antigravity Model: Fixture Fast [fixture-fast]', $agent->configure('model', $context, 'fixture-fast')['message']);
                    self::assertFalse($agent->configure('thought_level', $context, 'high')['ok']);
                    $second = $agent->prompt('fixture-agent-read-config-update', $context);
                    self::assertStringStartsWith('Turn 2:', $second['text']);
                    self::assertSame('Selection cancelled.', $agent->configure('thought_level', $context)['message']);
                    self::assertContains('Medium [medium] (current)', $configMenus[2][1]);
                    self::assertStringContainsString('sample payload for ACP', $second['text']);
                    self::assertSame('end_turn', $second['stopReason']);
                    self::assertSame(3, count($confirmations)); // startup and one ACP request per call, no host duplicate
                    self::assertStringContainsString('sample.txt', $confirmations[2][1]);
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
                    $started->session->setActiveTools(['find']);
                    self::assertStringStartsWith('Turn 1:', $agent->prompt('fixture-agent-bash', $context)['text']);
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
