<?php

declare(strict_types=1);

// Manual, opt-in diagnostic. Never run by PHPUnit or CI.
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Agent\AgentToolResult;
use Pig\Ai\TextContent;
use Pig\Async\Async;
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

$inspect = $argv === [$argv[0], '--inspect-permission'];
if (!$inspect && ($argv !== [$argv[0], '--live'] || !stream_isatty(STDIN))) {
    fwrite(STDERR, "Usage (interactive terminal): php scripts/probe-tool.php --live\nOr: php scripts/probe-tool.php --inspect-permission (one real prompt, cancel all permissions).\nThis submits one real model prompt using the official CLI's existing sign-in. Permission requests require an explicit response.\n");
    exit(2);
}

$pig = getenv('PIG_DIR') ?: dirname(__DIR__, 2) . '/pig';
require $pig . '/vendor/autoload.php';
require_once __DIR__ . '/../src/AcpClient.php';
require_once __DIR__ . '/../src/HostAccess.php';
require_once __DIR__ . '/../src/ToolBridge.php';
require_once __DIR__ . '/../src/BridgeServer.php';
require_once __DIR__ . '/../src/ProbePermission.php';

$workspace = sys_get_temp_dir() . '/pig-agy-probe-' . bin2hex(random_bytes(8));
if (!mkdir($workspace, 0700)) {
    throw new RuntimeException('Could not create disposable workspace');
}

try {
    $success = Async::run(static function () use ($workspace, $inspect): bool {
        $name = 'pig_echo_probe';
        $input = 'hello-pig';
        // The model cannot guess this from its prompt. It is only returned by the host tool.
        $expected = 'pig-probe-' . bin2hex(random_bytes(12));
        $calls = 0;
        $gateCalls = 0;
        $api = new ExtensionApi($workspace, 'probe.php');
        $api->on('tool_call', static function (ToolCallEvent $event) use ($name, $input, $inspect, &$calls, &$gateCalls): ?ToolCallEventResult {
            $gateCalls++;
            if ($inspect || $event->toolName !== $name || $event->input !== ['text' => $input] || $calls !== 0) {
                return new ToolCallEventResult(block: true, reason: 'Only one exact synthetic echo probe is authorized');
            }
            return null;
        });
        $runner = new ExtensionRunner([new LoadedExtension('probe.php', 'probe.php', 'probe', $api)], $workspace);
        // No pig model request is allowed. Antigravity remains the agent and owns the prompt.
        $agent = new Agent(new AgentOptions(streamFn: static fn () => throw new LogicException('Probe must never run a pig model request')));
        $custom = new CustomToolSet([new RegisteredTool('probe.php', 'probe.php', new ToolDefinition(
            $name,
            'Synthetic echo probe',
            'Return a random synthetic verification string for the supplied test text. No files, commands, or external services are accessed by this tool.',
            ['type' => 'object', 'properties' => ['text' => ['type' => 'string', 'enum' => [$input]]], 'required' => ['text'], 'additionalProperties' => false],
            static function (string $id, array $args) use (&$calls, $expected): AgentToolResult {
                $calls++;
                return new AgentToolResult([new TextContent($expected)]);
            },
        ))]);
        $loadout = new ToolLoadout($agent, $workspace, [], $custom, $runner);
        $loadout->apply();
        $session = new AgentSession($agent, $workspace, null, null, $runner, loadout: $loadout);
        $server = new BridgeServer(ToolBridge::forSession(new ExtensionContext($workspace, session: $session), [$name]));
        $text = '';
        $remoteId = null;
        $permissionRequests = 0;
        $permissionGranted = false;
        $client = new AcpClient(new StdioTransport(getenv('AGY_BIN') ?: 'agy', ['acp', '--process-per-session', '--sandbox'], cwd: $workspace), static function (array $params) use (&$text, &$remoteId): void {
            if ($remoteId !== null && ($params['sessionId'] ?? null) === $remoteId && ($params['update']['sessionUpdate'] ?? null) === 'agent_message_chunk' && is_string($params['update']['content']['text'] ?? null)) {
                $text .= $params['update']['content']['text'];
            }
        }, onPermission: static function (array $params) use ($name, $input, $inspect, &$remoteId, &$permissionRequests, &$permissionGranted): ?string {
            $permissionRequests++;
            $optionId = ProbePermission::oneTimeOption($params, $remoteId, $name, $input, $permissionRequests);
            if ($inspect || $permissionGranted || $optionId === null) {
                echo 'Permission metadata: ', json_encode(ProbePermission::summary($params, $remoteId, $name, $input), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
                echo $inspect ? "Inspection only; cancelled.\n" : "Unrecognized or additional ACP action; cancelled.\n";
                return null;
            }
            echo "ACP permission requested for {$name} (only text={$input} is authorized by pig).\nAllow this call once? [y/N] ";
            fflush(STDOUT);
            // Poll the terminal asynchronously, leaving ACP's event loop alive while the user decides.
            $blocking = stream_get_meta_data(STDIN)['blocked'];
            stream_set_blocking(STDIN, false);
            $deadline = microtime(true) + 45;
            try {
                while (microtime(true) < $deadline) {
                    $line = fgets(STDIN);
                    if ($line !== false) {
                        $permissionGranted = strtolower(trim($line)) === 'y';
                        return $permissionGranted ? $optionId : null;
                    }
                    if (feof(STDIN)) {
                        break;
                    }
                    Async::delay(0.1);
                }
                echo "\nPermission confirmation timed out or ended; cancelled.\n";
                return null;
            } finally {
                stream_set_blocking(STDIN, $blocking);
            }
        });
        $server->start();
        try {
            $init = $client->initialize();
            if (($init['agentCapabilities']['mcpCapabilities']['http'] ?? false) !== true) {
                throw new RuntimeException('CLI does not advertise HTTP MCP');
            }
            echo 'ACP initialized: ', $init['agentInfo']['version'] ?? '-', PHP_EOL;
            $remote = $client->request('session/new', ['cwd' => $workspace, 'mcpServers' => [$server->descriptor()]]);
            $remoteId = $remote['sessionId'] ?? null;
            if (!is_string($remoteId) || $remoteId === '') {
                throw new RuntimeException('ACP returned no session ID');
            }
            echo "Session created. Submitting one synthetic tool prompt.\n";
            $result = $client->request('session/prompt', [
                'sessionId' => $remoteId,
                'prompt' => [['type' => 'text', 'text' => "Please call the MCP tool {$name} exactly once with text {$input}. Reply with its returned text only. Do not use any other tools, modify files, or execute commands."]],
            ], 120);
            $matches = trim($text) === $expected;
            echo 'Stop reason: ', $result['stopReason'] ?? '-', PHP_EOL;
            echo 'ACP permission requests: ', $permissionRequests, PHP_EOL;
            echo 'Pig tool gate calls: ', $gateCalls, PHP_EOL;
            echo 'Pig tool executions: ', $calls, PHP_EOL;
            echo 'Model returned the exact synthetic value: ', $matches ? 'yes' : 'no', PHP_EOL;
            if ($calls === 1 && $matches) {
                echo 'Verified value: ', $expected, PHP_EOL;
            }
            if (isset($init['agentCapabilities']['sessionCapabilities']['close'])) {
                $client->request('session/close', ['sessionId' => $remoteId]);
                $remoteId = null;
            }
            return $calls === 1 && $gateCalls === 1 && $matches && ($result['stopReason'] ?? null) === 'end_turn';
        } catch (Throwable $error) {
            fwrite(STDERR, 'Probe stopped: ' . $error->getMessage() . PHP_EOL);
            echo 'Pig tool gate calls: ', $gateCalls, PHP_EOL, 'Pig tool executions: ', $calls, PHP_EOL;
            return false;
        } finally {
            $server->stop();
            if ($remoteId !== null) {
                try {
                    $client->notify('session/cancel', ['sessionId' => $remoteId]);
                } catch (Throwable $error) {
                    fwrite(STDERR, "ACP cancellation could not be sent.\n");
                }
            }
            $client->close();
        }
    });
} finally {
    if (scandir($workspace) === ['.', '..']) {
        rmdir($workspace);
    }
}
exit($success ? 0 : 1);
