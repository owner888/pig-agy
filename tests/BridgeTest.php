<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Agent\AgentToolResult;
use Pig\Ai\TextContent;
use Pig\Async\AbortController;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Extensions\CustomToolSet;
use Pig\CodingAgent\Extensions\Events\ToolCallEvent;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Extensions\LoadedExtension;
use Pig\CodingAgent\Extensions\RegisteredTool;
use Pig\CodingAgent\Extensions\Results\ToolCallEventResult;
use Pig\CodingAgent\Extensions\ToolDefinition;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Tools\ToolLoadout;
use Pig\Mcp\Transports\StdioTransport;
use PigAgy\AcpClient;
use PigAgy\BridgeServer;
use PigAgy\ProbePermission;
use PigAgy\ToolBridge;

final class BridgeTest extends TestCase
{
    private static function catalog(): array
    {
        return [
            ['name' => 'fixture_echo', 'description' => 'Echo fixture text', 'parameters' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text']], 'active' => true],
            ['name' => 'not_allowed', 'description' => 'Not exposed', 'parameters' => ['type' => 'object'], 'active' => true],
        ];
    }

    public function testAcpProcessDiscoversAndCallsAHostToolOverAuthenticatedMcp(): void
    {
        Async::run(function (): void {
            $calls = [];
            $updates = [];
            $bridge = new ToolBridge(self::catalog(...), static function (string $name, array $args) use (&$calls): AgentToolResult {
                $calls[] = [$name, $args];
                return new AgentToolResult([new TextContent($args['text'])], ['private' => 'not sent']);
            }, ['fixture_echo']);
            $server = new BridgeServer($bridge);
            $client = new AcpClient(new StdioTransport(PHP_BINARY, [__DIR__ . '/fixtures/fake-acp.php']), static function (array $update) use (&$updates): void {
                $updates[] = $update;
            });
            $server->start();
            try {
                $init = $client->initialize();
                self::assertTrue($init['agentCapabilities']['mcpCapabilities']['http']);
                $session = $client->request('session/new', ['cwd' => sys_get_temp_dir(), 'mcpServers' => [$server->descriptor()]]);
                self::assertStringContainsString('403', $session['unauthorized']);
                self::assertSame('2025-03-26', $session['init']['result']['protocolVersion']);
                self::assertSame(['fixture_echo'], array_column($session['tools'], 'name'));
                $result = $client->request('session/prompt', ['sessionId' => $session['sessionId'], 'prompt' => [['type' => 'text', 'text' => 'fixture']]]);
                self::assertSame([['fixture_echo', ['text' => '你好']]], $calls);
                self::assertSame(['content' => [['type' => 'text', 'text' => '你好']]], $result['tool']['result']);
                self::assertSame('done', $updates[0]['update']['content']['text']);
                self::assertSame('end_turn', $result['stopReason']);
                self::assertSame('cancelled', $client->request('permission', [])['permission']);
            } finally {
                $client->close();
                $server->stop();
            }
        });
    }

    public function testCachedCatalogDoesNotAuthorizeDisabledToolsAndInvalidArguments(): void
    {
        $catalog = self::catalog();
        $calls = 0;
        $bridge = new ToolBridge(static function () use (&$catalog): array {
            return $catalog;
        }, static function () use (&$calls): AgentToolResult {
            $calls++;
            throw new RuntimeException('Host permission denied');
        }, ['fixture_echo']);
        $request = static fn (string $method, array $params = []): array => ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params];
        self::assertCount(1, $bridge->dispatch($request('tools/list'))['result']['tools']);
        $call = static fn (string $name, array $args): array => $request('tools/call', ['name' => $name, 'arguments' => $args]);
        self::assertTrue($bridge->dispatch($call('fixture_echo', []))['result']['isError']);
        self::assertArrayHasKey('error', $bridge->dispatch($call('not_allowed', [])));
        self::assertSame(0, $calls);
        self::assertTrue($bridge->dispatch($call('fixture_echo', ['text' => 'x']))['result']['isError']);
        self::assertSame(1, $calls);
        $catalog[0]['active'] = false;
        self::assertArrayHasKey('error', $bridge->dispatch($call('fixture_echo', ['text' => 'x'])));
        self::assertSame(1, $calls);
    }


    public function testBridgeUsesTheRealSessionToolCallGate(): void
    {
        $api = new ExtensionApi('.', 'test.php');
        $calls = 0;
        $api->on('tool_call', static function (ToolCallEvent $event): ?ToolCallEventResult {
            return ($event->input['text'] ?? null) === 'blocked' ? new ToolCallEventResult(block: true, reason: 'blocked by test gate') : null;
        });
        $runner = new ExtensionRunner([new LoadedExtension('test.php', 'test.php', 'test', $api)]);
        $agent = new Agent(new AgentOptions(streamFn: static fn () => throw new LogicException('No model request')));
        $tool = self::catalog()[0];
        $custom = new CustomToolSet([new RegisteredTool('fixture.php', 'fixture.php', new ToolDefinition(
            $tool['name'], 'Echo', $tool['description'], $tool['parameters'],
            static function (string $id, array $args) use (&$calls): AgentToolResult {
                $calls++;
                return new AgentToolResult([new TextContent($args['text'])]);
            },
        ))]);
        $loadout = new ToolLoadout($agent, sys_get_temp_dir(), [], $custom, $runner);
        $loadout->apply();
        $session = new AgentSession($agent, sys_get_temp_dir(), null, null, $runner, loadout: $loadout);
        $bridge = ToolBridge::forSession(new ExtensionContext(sys_get_temp_dir(), session: $session), ['fixture_echo']);
        $call = static fn (string $text): array => ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'fixture_echo', 'arguments' => ['text' => $text]]];
        Async::run(function () use ($bridge, $call, &$calls, $session): void {
            self::assertSame('ok', $bridge->dispatch($call('ok'))['result']['content'][0]['text']);
            $blocked = $bridge->dispatch($call('blocked'))['result'];
            self::assertTrue($blocked['isError']);
            self::assertStringContainsString('blocked by test gate', $blocked['content'][0]['text']);
            self::assertSame(1, $calls);
            $session->setActiveTools([]);
            self::assertArrayHasKey('error', $bridge->dispatch($call('ok')));
            self::assertSame(1, $calls);
        });
    }

    public function testProbeRecognizesTheLiveAgyPermissionTitleAndExactInput(): void
    {
        $params = [
            'sessionId' => 'fixture-session',
            'toolCall' => [
                'title' => 'Run mcp_pig-tools_pig_echo_probe',
                'kind' => 'other',
                'rawInput' => ['text' => 'hello-pig', 'toolSummary' => 'Synthetic probe'],
            ],
            'options' => [
                ['optionId' => 'allow-once', 'kind' => 'allow_once'],
                ['optionId' => 'reject-once', 'kind' => 'reject_once'],
            ],
        ];
        $option = static fn (array $p, ?string $session = 'fixture-session', int $count = 1): ?string => ProbePermission::oneTimeOption($p, $session, 'pig_echo_probe', 'hello-pig', $count);
        self::assertSame('allow-once', $option($params));
        self::assertNull($option($params, 'another-session'));
        self::assertNull($option($params, count: 2));
        $wrong = $params;
        $wrong['toolCall']['title'] = 'Run unrelated command';
        self::assertNull($option($wrong));
        $wrong = $params;
        $wrong['toolCall']['kind'] = 'execute';
        self::assertNull($option($wrong));
        $wrong = $params;
        $wrong['toolCall']['rawInput']['text'] = 'different';
        self::assertNull($option($wrong));
        $wrong = $params;
        $wrong['options'][0]['kind'] = 'allow_always';
        self::assertNull($option($wrong));

        $summary = ProbePermission::summary($params, 'fixture-session', 'pig_echo_probe', 'hello-pig');
        self::assertTrue($summary['sameSession']);
        self::assertSame('Run mcp_pig-tools_pig_echo_probe', $summary['title']);
        self::assertSame(['text', 'toolSummary'], $summary['rawInputKeys']);
        self::assertSame(['text' => 'hello-pig'], $summary['rawInputKnownValues']);
        self::assertSame(['allow_once', 'reject_once'], $summary['optionKinds']);
    }

    public function testPermissionCallbackCanSelectOnlyAnOptionTheServerOffered(): void
    {
        Async::run(function (): void {
            $selected = 'allow-once';
            $seen = [];
            $client = new AcpClient(new StdioTransport(PHP_BINARY, [__DIR__ . '/fixtures/fake-acp.php']), onPermission: static function (array $params) use (&$selected, &$seen): ?string {
                // An actual UI may suspend while the person reads its choices.
                Async::delay(0.01);
                $seen[] = $params['toolCall']['title'];
                return $selected;
            });
            try {
                $client->initialize();
                self::assertSame(['permission' => 'selected', 'optionId' => 'allow-once'], $client->request('permission', []));
                $selected = 'reject-once';
                self::assertSame(['permission' => 'selected', 'optionId' => 'reject-once'], $client->request('permission', []));
                // The server offers allow_always too, and an explicit choice of it is its own option.
                $selected = 'allow-always';
                self::assertSame(['permission' => 'selected', 'optionId' => 'allow-always'], $client->request('permission', []));
                foreach (['invented', null] as $selected) {
                    self::assertSame(['permission' => 'cancelled', 'optionId' => null], $client->request('permission', []));
                }
                self::assertSame(array_fill(0, 5, 'fixture_echo'), $seen);
            } finally {
                $client->close();
            }
        });
    }

    public function testTimeoutAbortAndChildExitSettlePendingRequest(): void
    {
        Async::run(function (): void {
            $client = new AcpClient(new StdioTransport(PHP_BINARY, [__DIR__ . '/fixtures/fake-acp.php']));
            try {
                $client->initialize();
                try {
                    $client->request('hang', [], 0.05);
                    self::fail('Timeout expected');
                } catch (RuntimeException $error) {
                    self::assertStringContainsString('timed out', $error->getMessage());
                }
                $controller = new AbortController();
                Loop::get()->delay(0.05, static fn () => $controller->abort('Cancelled by test'));
                try {
                    $client->request('hang', [], signal: $controller->signal);
                    self::fail('Abort expected');
                } catch (\Pig\Async\AbortError $error) {
                    self::assertStringContainsString('Cancelled by test', $error->getMessage());
                }
                try {
                    $client->request('exit', [], 2);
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
