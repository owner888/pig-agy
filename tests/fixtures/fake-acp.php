<?php

declare(strict_types=1);

// No network access except the ephemeral loopback bridge provided in session/new.
$server = null;
$permissionRequest = null;
$conversationTurns = 0;
$model = 'fixture-fast';
$thinking = 'low';
$executionMode = 'default';
$statePath = $argv[1] ?? null;
$fixtureCwd = null;
$fixtureContext = '';
/** @var array<string, true> tools this fixture server was told to always allow */
$persistentAllow = [];
function appendedContext(array $params): string
{
    if (isset($params['systemPrompt'])) {
        if (($params['systemPrompt']['mode'] ?? null) !== 'append') {
            throw new RuntimeException('Fixture rejects system identity replacement');
        }
        return implode("\n", array_column($params['systemPrompt']['content'], 'text'));
    }
    $append = $params['_meta']['antigravity']['systemPrompt']['append'] ?? '';
    return is_string($append) ? $append : '';
}
function persistFixture(?string $path, ?string $cwd, int $turns, string $model, string $thinking, string $mode): void
{
    if ($path !== null) {
        file_put_contents($path, json_encode(['cwd' => $cwd, 'turns' => $turns, 'model' => $model, 'thinking' => $thinking, 'mode' => $mode], JSON_THROW_ON_ERROR));
    }
}
function configOptions(string $model, string $thinking, string $executionMode): array
{
    return [
        ['id' => 'fixture-model-slot', 'name' => 'Model', 'category' => 'model', 'type' => 'select', 'currentValue' => $model, 'options' => [
            ['value' => 'fixture-fast', 'name' => 'Fixture Fast'], ['value' => 'fixture-deep', 'name' => 'Fixture Deep'],
        ]],
        ['id' => 'fixture-effort-slot', 'name' => 'Thinking Level', 'category' => 'thought_level', 'type' => 'select', 'currentValue' => $thinking, 'options' => $model === 'fixture-deep' ? [
            ['value' => 'medium', 'name' => 'Medium'], ['value' => 'high', 'name' => 'High'],
        ] : [['value' => 'low', 'name' => 'Low'], ['value' => 'medium', 'name' => 'Medium']]],
        ['id' => 'fixture-mode-slot', 'name' => 'Mode', 'category' => 'mode', 'type' => 'select', 'currentValue' => $executionMode, 'options' => [
            ['value' => 'default', 'name' => 'Default', 'description' => 'Ask before edits.'],
            ['value' => 'auto', 'name' => 'Auto', 'description' => 'Approve routine actions.'],
            ['value' => 'plan', 'name' => 'Plan', 'description' => 'Plan carefully.'],
        ]],
    ];
}
function reply(array $message): void
{
    echo json_encode(['jsonrpc' => '2.0', ...$message], JSON_THROW_ON_ERROR) . "\n";
    flush();
}
function mcp(array $server, string $method, array $params = [], bool $authenticated = true): array
{
    $headers = "Content-Type: application/json\r\n";
    if ($authenticated) {
        $headers .= 'Authorization: ' . $server['headers'][0]['value'] . "\r\n";
    }
    $context = stream_context_create(['http' => [
        'method' => 'POST', 'header' => $headers, 'timeout' => 5, 'ignore_errors' => true,
        'content' => json_encode(['jsonrpc' => '2.0', 'id' => 7, 'method' => $method, 'params' => (object) $params], JSON_THROW_ON_ERROR),
    ]]);
    $stream = fopen($server['url'], 'rb', false, $context);
    if ($stream === false) {
        throw new RuntimeException('Could not connect to fixture MCP server');
    }
    try {
        $status = stream_get_meta_data($stream)['wrapper_data'][0];
        $body = stream_get_contents($stream);
        return ['status' => $status, 'body' => json_decode($body, true)];
    } finally {
        fclose($stream);
    }
}
while (($line = fgets(STDIN)) !== false) {
    $msg = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    if (($msg['id'] ?? null) === 'permission') {
        reply(['id' => $permissionRequest, 'result' => ['permission' => $msg['result']['outcome']['outcome'], 'optionId' => $msg['result']['outcome']['optionId'] ?? null]]);
        continue;
    }
    switch ($msg['method'] ?? '') {
        case 'initialize':
            reply(['id' => $msg['id'], 'result' => ['protocolVersion' => 1, 'agentCapabilities' => ['mcpCapabilities' => ['http' => true], 'sessionCapabilities' => ['systemPrompt' => new stdClass(), 'close' => new stdClass(), 'resume' => new stdClass()], 'promptCapabilities' => ['image' => true]], 'authMethods' => [['id' => 'gemini-api-key'], ['id' => 'oauth-personal']]]]);
            break;
        case 'session/new':
            $conversationTurns = 0;
            $model = 'fixture-fast';
            $thinking = 'low';
            $executionMode = 'default';
            $fixtureCwd = $msg['params']['cwd'];
            $fixtureContext = appendedContext($msg['params']);
            $server = $msg['params']['mcpServers'][0] ?? null;
            if ($server === null) {
                reply(['id' => $msg['id'], 'result' => ['sessionId' => 'fixture-session', 'configOptions' => configOptions($model, $thinking, $executionMode)]]);
                break;
            }
            $unauthorized = mcp($server, 'tools/list', authenticated: false);
            $init = mcp($server, 'initialize', ['protocolVersion' => '2025-03-26']);
            $tools = mcp($server, 'tools/list');
            persistFixture($statePath, $fixtureCwd, $conversationTurns, $model, $thinking, $executionMode);
            reply(['id' => $msg['id'], 'result' => ['sessionId' => 'fixture-session', 'unauthorized' => $unauthorized['status'], 'init' => $init['body'], 'tools' => $tools['body']['result']['tools'], 'configOptions' => configOptions($model, $thinking, $executionMode)]]);
            break;
        case 'session/resume':
            if ($statePath === null || !is_file($statePath) || ($msg['params']['sessionId'] ?? null) !== 'fixture-session') {
                reply(['id' => $msg['id'], 'error' => ['code' => -32002, 'message' => 'Fixture conversation not found']]);
                break;
            }
            $state = json_decode(file_get_contents($statePath), true, flags: JSON_THROW_ON_ERROR);
            if (($msg['params']['cwd'] ?? null) !== $state['cwd']) {
                reply(['id' => $msg['id'], 'error' => ['code' => -32602, 'message' => 'Fixture workspace changed']]);
                break;
            }
            $fixtureCwd = $state['cwd'];
            $conversationTurns = $state['turns'];
            $model = $state['model'];
            $thinking = $state['thinking'];
            $executionMode = $state['mode'];
            $fixtureContext = appendedContext($msg['params']);
            $server = $msg['params']['mcpServers'][0];
            reply(['id' => $msg['id'], 'result' => ['sessionId' => 'fixture-session', 'configOptions' => configOptions($model, $thinking, $executionMode)]]);
            break;
        case 'session/set_config_option':
            if (($argv[2] ?? null) === '--close-on-config') {
                exit(0);
            }
            $params = $msg['params'];
            $valid = false;
            foreach (configOptions($model, $thinking, $executionMode) as $option) {
                if ($option['id'] === ($params['configId'] ?? null) && in_array($params['value'] ?? null, array_column($option['options'], 'value'), true)) {
                    $valid = true;
                    if ($option['category'] === 'model') {
                        $model = $params['value'];
                        $thinking = $model === 'fixture-deep' ? 'medium' : 'low';
                    } elseif ($option['category'] === 'mode') {
                        $executionMode = $params['value'];
                    } else {
                        $thinking = $params['value'];
                    }
                    break;
                }
            }
            if (!$valid) {
                reply(['id' => $msg['id'], 'error' => ['code' => -32602, 'message' => 'Unknown fixture configuration']]);
                break;
            }
            // Configuration is not a user prompt. Even a previously granted tool must not execute here.
            $tool = mcp($server, 'tools/call', ['name' => 'read', 'arguments' => ['path' => 'sample.txt']]);
            if (($tool['body']['result']['isError'] ?? false) !== true && !isset($tool['body']['error'])) {
                reply(['id' => $msg['id'], 'error' => ['code' => -32603, 'message' => 'Host executed a tool during configuration']]);
                break;
            }
            persistFixture($statePath, $fixtureCwd, $conversationTurns, $model, $thinking, $executionMode);
            reply(['id' => $msg['id'], 'result' => ['configOptions' => configOptions($model, $thinking, $executionMode)]]);
            break;
        case 'session/prompt':
            $prompt = $msg['params']['prompt'][0]['text'] ?? '';
            if (in_array($prompt, ['fixture-agent-cancel', 'fixture-agent-cancel-hang'], true)) {
                $conversationTurns++;
                reply(['method' => 'session/update', 'params' => ['sessionId' => 'fixture-session', 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => 'Partial before cancellation']]]]);
                $cancel = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
                if (($cancel['method'] ?? null) !== 'session/cancel' || ($cancel['params']['sessionId'] ?? null) !== 'fixture-session') {
                    reply(['id' => $msg['id'], 'error' => ['code' => -32602, 'message' => 'Expected ACP cancellation']]);
                    break;
                }
                if ($prompt === 'fixture-agent-cancel') {
                    reply(['id' => $msg['id'], 'result' => ['stopReason' => 'cancelled']]);
                }
                break;
            }
            if ($prompt === 'fixture-agent-context') {
                reply(['method' => 'session/update', 'params' => ['sessionId' => 'fixture-session', 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => $fixtureContext]]]]);
                reply(['id' => $msg['id'], 'result' => ['stopReason' => 'end_turn']]);
                break;
            }
            if ($prompt === 'fixture-agent-image') {
                $blocks = $msg['params']['prompt'];
                if (count($blocks) !== 2 || ($blocks[1]['type'] ?? null) !== 'image' || ($blocks[1]['mimeType'] ?? null) !== 'image/png' || ($blocks[1]['data'] ?? null) !== 'aW1hZ2UtZml4dHVyZQ==') {
                    reply(['id' => $msg['id'], 'error' => ['code' => -32602, 'message' => 'Image fixture not forwarded unchanged']]);
                    break;
                }
                $conversationTurns++;
                persistFixture($statePath, $fixtureCwd, $conversationTurns, $model, $thinking, $executionMode);
                reply(['method' => 'session/update', 'params' => ['sessionId' => 'fixture-session', 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => 'Turn ' . $conversationTurns . ': image received']]]]);
                reply(['id' => $msg['id'], 'result' => ['stopReason' => 'end_turn']]);
                break;
            }
            if (str_starts_with($prompt, 'fixture-agent-')) {
                if (count($msg['params']['prompt']) !== 1) {
                    reply(['id' => $msg['id'], 'error' => ['code' => -32602, 'message' => 'Agent mode must send just the raw user prompt']]);
                    break;
                }
                $conversationTurns++;
                $mode = substr($prompt, strlen('fixture-agent-'));
                $name = match (true) {
                    str_starts_with($mode, 'read-') => 'read',
                    str_starts_with($mode, 'codemode-') => 'codemode',
                    str_starts_with($mode, 'skill') => 'read_skill',
                    default => $mode,
                };
                $args = match ($name) {
                    'read' => ['path' => match ($mode) {
                        'read-outside', 'read-outside-approved', 'read-outside-twice', 'read-mismatch' => '../outside.txt',
                        'read-symlink' => 'link.txt',
                        'read-blocked' => 'blocked.txt',
                        default => 'sample.txt',
                    }],
                    'find' => ['pattern' => '*.txt'],
                    'grep' => ['pattern' => 'sample', 'path' => '.'],
                    'codemode' => ['code' => $mode === 'codemode-blocked' ? 'return $tools->read(["path" => "blocked.txt"]);' : 'return $tools->read(["path" => "sample.txt"]);'],
                    'read_skill' => ['name' => $mode === 'skill-disabled' ? 'fixture-disabled' : 'fixture-skill'],
                    default => [],
                };
                $tools = mcp($server, 'tools/list')['body']['result']['tools'];
                if (!in_array($name, array_column($tools, 'name'), true)) {
                    $text = 'not exposed';
                } elseif (in_array($mode, ['codemode-catalog', 'skill-catalog'], true)) {
                    $text = array_column($tools, 'description', 'name')[$name];
                } else {
                    if ($mode === 'read') {
                        reply(['method' => 'session/update', 'params' => ['sessionId' => 'fixture-session', 'update' => ['sessionUpdate' => 'agent_thought_chunk', 'content' => ['type' => 'text', 'text' => 'Fixture reasoning']]]]);
                        reply(['method' => 'session/update', 'params' => ['sessionId' => 'fixture-session', 'update' => ['sessionUpdate' => 'tool_call', 'toolCallId' => 'native-observation', 'title' => 'Fixture native action', 'status' => 'pending', 'rawInput' => ['private' => 'native raw data not persisted']]]]);
                        reply(['method' => 'session/update', 'params' => ['sessionId' => 'fixture-session', 'update' => ['sessionUpdate' => 'tool_call_update', 'toolCallId' => 'native-observation', 'status' => 'completed']]]);
                    }
                    reply(['method' => 'session/update', 'params' => ['sessionId' => 'fixture-session', 'update' => ['sessionUpdate' => 'tool_call', 'toolCallId' => 'mcp-observation', 'name' => 'mcp_pig-tools_' . $name, 'title' => 'Run mcp_pig-tools_' . $name, 'status' => 'pending']]]);
                    $approved = true;
                    if (!in_array($mode, ['read-no-acp', 'read-outside', 'read-symlink', 'read-blocked', 'codemode-no-acp', 'codemode-blocked', 'skill-no-acp'], true)) {
                        $declared = $mode === 'read-mismatch' ? ['path' => 'sample.txt'] : $args;
                        if (isset($persistentAllow[$name])) {
                            // The server itself remembers "always": no second request.
                            $approved = true;
                        } else {
                            reply(['id' => 'agent-permission', 'method' => 'session/request_permission', 'params' => [
                                'sessionId' => 'fixture-session',
                                'toolCall' => ['toolCallId' => 'fixture-call', 'title' => 'Run mcp_pig-tools_' . $name, 'kind' => 'other', 'rawInput' => [...$declared, 'toolSummary' => 'Fixture display only']],
                                'options' => [
                                    ['optionId' => 'allow-once', 'kind' => 'allow_once'],
                                    ['optionId' => 'allow-always', 'kind' => 'allow_always'],
                                    ['optionId' => 'reject-once', 'kind' => 'reject_once'],
                                ],
                            ]]);
                            $decision = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
                            $choice = ($decision['id'] ?? null) === 'agent-permission' ? ($decision['result']['outcome']['optionId'] ?? null) : null;
                            $approved = in_array($choice, ['allow-once', 'allow-always'], true);
                            if ($choice === 'allow-always') {
                                $persistentAllow[$name] = true;
                            }
                        }
                    }
                    if (!$approved) {
                        $text = 'ACP permission denied';
                    } else {
                        $result = mcp($server, 'tools/call', ['name' => $name, 'arguments' => $args]);
                        $content = $result['body']['result']['content'] ?? [];
                        $text = $content === [] ? 'missing tool response' : implode("\n", array_column($content, 'text'));
                        if ($mode === 'read-outside-twice') {
                            $second = mcp($server, 'tools/call', ['name' => $name, 'arguments' => $args]);
                            $text .= ' / ' . ($second['body']['result']['content'][0]['text'] ?? 'missing tool response');
                        }
                    }
                    reply(['method' => 'session/update', 'params' => ['sessionId' => 'fixture-session', 'update' => ['sessionUpdate' => 'tool_call_update', 'toolCallId' => 'mcp-observation', 'status' => $approved ? 'completed' : 'failed']]]);
                }
                if ($mode === 'read') {
                    reply(['method' => 'session/update', 'params' => ['sessionId' => 'fixture-session', 'update' => ['sessionUpdate' => 'usage_update', 'used' => 1200, 'size' => 200000]]]);
                }
                if ($mode === 'read-config-update') {
                    $thinking = 'medium';
                    reply(['method' => 'session/update', 'params' => ['sessionId' => 'fixture-session', 'update' => ['sessionUpdate' => 'config_option_update', 'configOptions' => configOptions($model, $thinking, $executionMode)]]]);
                }
                persistFixture($statePath, $fixtureCwd, $conversationTurns, $model, $thinking, $executionMode);
                reply(['method' => 'session/update', 'params' => ['sessionId' => 'fixture-session', 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => 'Turn ' . $conversationTurns . ': ' . $text]]]]);
                reply(['id' => $msg['id'], 'result' => ['stopReason' => 'end_turn']]);
                break;
            }
            $result = mcp($server, 'tools/call', ['name' => 'fixture_echo', 'arguments' => ['text' => '你好']]);
            reply(['method' => 'session/update', 'params' => ['sessionId' => 'fixture-session', 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => 'done']]]]);
            reply(['id' => $msg['id'], 'result' => ['stopReason' => 'end_turn', 'tool' => $result['body']]]);
            break;
        case 'permission':
            $permissionRequest = $msg['id'];
            reply(['id' => 'permission', 'method' => 'session/request_permission', 'params' => [
                'sessionId' => 'fixture-session',
                'toolCall' => ['toolCallId' => 'fixture-call', 'title' => 'fixture_echo', 'kind' => 'other'],
                'options' => [
                    ['optionId' => 'allow-once', 'name' => 'Allow once', 'kind' => 'allow_once'],
                    ['optionId' => 'allow-always', 'name' => 'Allow always', 'kind' => 'allow_always'],
                    ['optionId' => 'reject-once', 'name' => 'Reject once', 'kind' => 'reject_once'],
                ],
            ]]);
            break;
        case 'session/close':
            reply(['id' => $msg['id'], 'result' => new stdClass()]);
            break;
        case 'session/cancel':
        case 'hang':
            break;
        case 'exit':
            exit(0);
        default:
            reply(['id' => $msg['id'], 'error' => ['code' => -32601, 'message' => 'Unknown method']]);
    }
}
