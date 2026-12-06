<?php

declare(strict_types=1);

// A synthetic native conversation. It has no tools and accepts only explicitly expected context.
$statePath = $argv[1];
$logPath = $argv[2] ?? null;
$state = ['id' => 'fixture-native', 'cwd' => null, 'turns' => 0, 'model' => 'fixture-one', 'thinking' => 'low'];
$server = null;
$send = static function (array $message): void {
    fwrite(STDOUT, json_encode(['jsonrpc' => '2.0', ...$message], JSON_THROW_ON_ERROR) . "\n");
    fflush(STDOUT);
};
$config = static function () use (&$state): array {
    return [
        ['id' => 'model', 'name' => 'Model', 'category' => 'model', 'type' => 'select', 'currentValue' => $state['model'], 'options' => [['value' => 'fixture-one', 'name' => 'One'], ['value' => 'fixture-two', 'name' => 'Two']]],
        ['id' => 'thinking', 'name' => 'Thinking', 'category' => 'thought_level', 'type' => 'select', 'currentValue' => $state['thinking'], 'options' => [['value' => 'low', 'name' => 'Low'], ['value' => 'high', 'name' => 'High']]],
    ];
};
$save = static function () use (&$state, $statePath): void {
    file_put_contents($statePath, json_encode($state, JSON_THROW_ON_ERROR));
};
$update = static function (string $text) use ($send, &$state): void {
    $send(['method' => 'session/update', 'params' => ['sessionId' => $state['id'], 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => $text]]]]);
};
$mcp = static function (array $server, string $method, array $params = []): array {
    $headers = "Content-Type: application/json\r\nAuthorization: " . $server['headers'][0]['value'] . "\r\n";
    $context = stream_context_create(['http' => [
        'method' => 'POST', 'header' => $headers, 'timeout' => 5, 'ignore_errors' => true,
        'content' => json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => (object) $params], JSON_THROW_ON_ERROR),
    ]]);
    $stream = fopen($server['url'], 'rb', false, $context);
    if ($stream === false) {
        throw new RuntimeException('Could not connect to the fixture bridge');
    }
    try {
        return json_decode((string) stream_get_contents($stream), true, flags: JSON_THROW_ON_ERROR);
    } finally {
        fclose($stream);
    }
};
while (($line = fgets(STDIN)) !== false) {
    $request = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    $params = $request['params'] ?? [];
    $id = $request['id'] ?? null;
    $method = $request['method'] ?? '';
    try {
        if ($method === 'initialize') {
            if (($params['clientCapabilities'] ?? null) !== []) {
                throw new RuntimeException('Unexpected host capabilities');
            }
            $result = ['protocolVersion' => 1, 'agentCapabilities' => ['mcpCapabilities' => ['http' => true], 'sessionCapabilities' => ['resume' => new stdClass(), 'close' => new stdClass()]]];
        } elseif (in_array($method, ['session/new', 'session/resume'], true)) {
            if (!is_array($params['mcpServers'] ?? null) || count($params['mcpServers']) !== 1
                || ($params['mcpServers'][0]['type'] ?? null) !== 'http' || ($params['mcpServers'][0]['name'] ?? null) !== 'pig-tools'
                || !is_string($params['mcpServers'][0]['url'] ?? null) || isset($params['_meta'])) {
                throw new RuntimeException('Expected exactly the host tool bridge in mcpServers');
            }
            // A synthetic ACP server may only reach the loopback bridge its session was given.
            if (!str_starts_with($params['mcpServers'][0]['url'], 'http://127.0.0.1:')) {
                throw new RuntimeException('Expected a loopback bridge');
            }
            $server = $params['mcpServers'][0];
            if (isset($params['systemPrompt']) || isset($params['_meta'])) {
                throw new RuntimeException('No static project context is allowed');
            }
            if ($method === 'session/resume') {
                if (!is_file($statePath)) {
                    throw new RuntimeException('Fixture conversation not found');
                }
                $state = json_decode((string) file_get_contents($statePath), true, flags: JSON_THROW_ON_ERROR);
                if ($params['sessionId'] !== $state['id'] || $params['cwd'] !== $state['cwd']) {
                    throw new RuntimeException('Wrong conversation or workspace');
                }
            } else {
                $state['cwd'] = $params['cwd'];
                if (!str_starts_with(basename($state['cwd']), 'pig-agy-session-')) {
                    throw new RuntimeException('Expected a separate temporary workspace');
                }
                $save();
            }
            $result = ['sessionId' => $state['id'], 'configOptions' => $config()];
        } elseif ($method === 'session/set_config_option') {
            if (!in_array($params['configId'] ?? null, ['model', 'thinking'], true)) {
                throw new RuntimeException('Unexpected configuration');
            }
            $state[$params['configId']] = $params['value'];
            $save();
            $result = ['configOptions' => $config()];
        } elseif ($method === 'session/prompt') {
            if (($params['sessionId'] ?? null) !== $state['id']) {
                throw new RuntimeException('Wrong conversation');
            }
            $text = $params['prompt'][0]['text'] ?? '';
            $state['turns']++;
            $save();
            if ($logPath !== null) {
                file_put_contents($logPath, $text . "\n", FILE_APPEND);
            }
            // The compact command is advertised on every prompt, as a real Agent may.
            $send(['method' => 'session/update', 'params' => ['sessionId' => $state['id'], 'update' => ['sessionUpdate' => 'available_commands_update', 'availableCommands' => [['name' => 'compact', 'description' => 'Compact the conversation']]]]]);
            if (in_array($text, ['cancel fixture', 'cancel hang fixture'], true)) {
                $update('Partial fixture response');
                $cancel = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
                if (($cancel['method'] ?? null) !== 'session/cancel' || ($cancel['params']['sessionId'] ?? null) !== $state['id']) {
                    throw new RuntimeException('Expected a scoped cancellation');
                }
                if ($text === 'cancel hang fixture') {
                    continue; // deliberately do not acknowledge; the client must close after its grace period
                }
                $result = ['stopReason' => 'cancelled'];
            } elseif ($text === '/compact') {
                $update('Compacted fixture');
                $result = ['stopReason' => 'end_turn'];
            } elseif ($text === 'usage fixture') {
                $send(['method' => 'session/update', 'params' => ['sessionId' => $state['id'], 'update' => ['sessionUpdate' => 'usage_update', 'used' => 90000, 'size' => 100000]]]);
                $update('Turn ' . $state['turns'] . ': ' . $text);
                $result = ['stopReason' => 'end_turn'];
            } elseif ($text === 'permission fixture') {
                // No action is actually executed. This only checks the review response.
                $send(['id' => 'review', 'method' => 'session/request_permission', 'params' => ['sessionId' => $state['id'], 'toolCall' => ['toolCallId' => 'fixture', 'title' => 'Synthetic action', 'rawInput' => ['fixture' => true]], 'options' => [['kind' => 'allow_once', 'optionId' => 'one'], ['kind' => 'allow_always', 'optionId' => 'all'], ['kind' => 'reject_once', 'optionId' => 'no']]]]);
                $reply = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
                $outcome = $reply['result']['outcome']['optionId'] ?? null;
                if ($outcome !== 'no') {
                    throw new RuntimeException('Expected rejection in this fixture');
                }
                $update('Permission rejected');
                $result = ['stopReason' => 'end_turn'];
            } elseif (in_array($text, ['bridge fixture', 'bridge outside fixture', 'bridge skip fixture'], true)) {
                $mode = $text;
                $init = $mcp($server, 'initialize', ['protocolVersion' => '2025-03-26']);
                if (($init['result']['protocolVersion'] ?? null) !== '2025-03-26') {
                    throw new RuntimeException('Bridge did not answer initialize');
                }
                $listed = array_column($mcp($server, 'tools/list')['result']['tools'] ?? [], 'name');
                if (!in_array('read', $listed, true)) {
                    throw new RuntimeException('Bridge did not list the active read tool');
                }
                $path = in_array($mode, ['bridge outside fixture', 'bridge skip fixture'], true) ? '../outside.txt' : 'sample.txt';
                $send(['method' => 'session/update', 'params' => ['sessionId' => $state['id'], 'update' => ['sessionUpdate' => 'tool_call', 'toolCallId' => 'host-call', 'name' => 'mcp_pig-tools_read', 'title' => 'Run mcp_pig-tools_read', 'status' => 'pending', 'rawInput' => ['path' => $path]]]]);
                if ($mode !== 'bridge skip fixture') {
                    $send(['id' => 'host-permission', 'method' => 'session/request_permission', 'params' => ['sessionId' => $state['id'], 'toolCall' => ['toolCallId' => 'host-call', 'title' => 'Run mcp_pig-tools_read', 'kind' => 'other', 'rawInput' => ['path' => $path, 'toolSummary' => 'display only']], 'options' => [['optionId' => 'allow-once', 'kind' => 'allow_once'], ['optionId' => 'allow-always', 'kind' => 'allow_always'], ['optionId' => 'reject-once', 'kind' => 'reject_once']]]]);
                    $decision = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
                    $choice = ($decision['id'] ?? null) === 'host-permission' ? ($decision['result']['outcome']['optionId'] ?? null) : null;
                    if (!in_array($choice, ['allow-once', 'allow-always'], true)) {
                        throw new RuntimeException('Expected an ACP approval for the host call');
                    }
                    if ($mode === 'bridge outside fixture' && $choice !== 'allow-once') {
                        throw new RuntimeException('The outside read must be approved once per call');
                    }
                }
                $text = '';
                foreach ($mode === 'bridge outside fixture' ? [1, 2] : [1] as $attempt) {
                    $call = $mcp($server, 'tools/call', ['name' => 'read', 'arguments' => ['path' => $path]]);
                    if (($call['result']['isError'] ?? false) === true) {
                        throw new RuntimeException('Bridge refused host call ' . $attempt . ': ' . ($call['result']['content'][0]['text'] ?? 'unknown'));
                    }
                    $text .= $call['result']['content'][0]['text'] ?? 'missing tool response';
                    if ($attempt === 1) {
                        $text .= ' / ';
                    }
                }
                $send(['method' => 'session/update', 'params' => ['sessionId' => $state['id'], 'update' => ['sessionUpdate' => 'tool_call_update', 'toolCallId' => 'host-call', 'status' => 'completed']]]);
                $update('Turn ' . $state['turns'] . ': ' . $text);
                $result = ['stopReason' => 'end_turn'];
            } elseif ($text === 'tools fixture') {
                $listed = array_column($mcp($server, 'tools/list')['result']['tools'] ?? [], 'name');
                $update('Turn ' . $state['turns'] . ': ' . implode(',', $listed));
                $result = ['stopReason' => 'end_turn'];
            } else {
                $update('Turn ' . $state['turns'] . ': ' . $text);
                $result = ['stopReason' => 'end_turn'];
            }
        } elseif ($method === 'session/close') {
            $result = new stdClass();
        } elseif ($method === 'fixture/permission') {
            // Protocol-only probe: no action occurs regardless of the synthetic reply.
            $send(['id' => 'review', 'method' => 'session/request_permission', 'params' => ['toolCall' => ['title' => 'Synthetic review'], 'options' => [['kind' => 'allow_once', 'optionId' => 'one'], ['kind' => 'reject_once', 'optionId' => 'no']]]]);
            $reply = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
            $result = $reply['result']['outcome'];
        } elseif ($method === 'fixture/host-boundaries') {
            // Assert the client refuses host operations without performing any file or process I/O.
            $result = [];
            foreach (['fs/read_text_file', 'fs/write_text_file', 'terminal/create'] as $operation) {
                $send(['id' => 'boundary', 'method' => $operation, 'params' => new stdClass()]);
                $reply = json_decode((string) fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
                $result[$operation] = $reply['error']['code'] ?? null;
            }
        } elseif ($method === 'fixture/hang') {
            continue;
        } elseif ($method === 'fixture/exit') {
            exit(0);
        } else {
            throw new RuntimeException('Unexpected fixture method');
        }
        $send(['id' => $id, 'result' => $result]);
    } catch (Throwable $error) {
        $send(['id' => $id, 'error' => ['code' => -32602, 'message' => $error->getMessage()]]);
    }
}
