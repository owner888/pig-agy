<?php

declare(strict_types=1);

// No network access except the ephemeral loopback bridge provided in session/new.
$server = null;
$permissionRequest = null;
$authenticatedProvider = false;
$conversationTurns = 0;
$model = 'fixture-fast';
$thinking = 'low';
function configOptions(string $model, string $thinking): array
{
    return [
        ['id' => 'fixture-model-slot', 'name' => 'Model', 'category' => 'model', 'type' => 'select', 'currentValue' => $model, 'options' => [
            ['value' => 'fixture-fast', 'name' => 'Fixture Fast'], ['value' => 'fixture-deep', 'name' => 'Fixture Deep'],
        ]],
        ['id' => 'fixture-effort-slot', 'name' => 'Thinking Level', 'category' => 'thought_level', 'type' => 'select', 'currentValue' => $thinking, 'options' => $model === 'fixture-deep' ? [
            ['value' => 'medium', 'name' => 'Medium'], ['value' => 'high', 'name' => 'High'],
        ] : [['value' => 'low', 'name' => 'Low'], ['value' => 'medium', 'name' => 'Medium']]],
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
            reply(['id' => $msg['id'], 'result' => ['protocolVersion' => 1, 'agentCapabilities' => ['mcpCapabilities' => ['http' => true], 'sessionCapabilities' => ['systemPrompt' => new stdClass(), 'close' => new stdClass()], 'promptCapabilities' => ['image' => true]], 'authMethods' => [['id' => 'gemini-api-key'], ['id' => 'oauth-personal']]]]);
            break;
        case 'authenticate':
            $authenticatedProvider = ($msg['params']['methodId'] ?? null) === 'gemini-api-key';
            reply($authenticatedProvider ? ['id' => $msg['id'], 'result' => new stdClass()] : ['id' => $msg['id'], 'error' => ['code' => -32000, 'message' => 'Fixture authentication refused']]);
            break;
        case 'session/new':
            $conversationTurns = 0;
            $model = 'fixture-fast';
            $thinking = 'low';
            if (isset($msg['params']['systemPrompt']) && !$authenticatedProvider) {
                reply(['id' => $msg['id'], 'error' => ['code' => -32000, 'message' => 'Fixture requires explicit API authentication']]);
                break;
            }
            $server = $msg['params']['mcpServers'][0];
            $unauthorized = mcp($server, 'tools/list', authenticated: false);
            $init = mcp($server, 'initialize', ['protocolVersion' => '2025-03-26']);
            $tools = mcp($server, 'tools/list');
            reply(['id' => $msg['id'], 'result' => ['sessionId' => 'fixture-session', 'unauthorized' => $unauthorized['status'], 'init' => $init['body'], 'tools' => $tools['body']['result']['tools'], 'configOptions' => configOptions($model, $thinking)]]);
            break;
        case 'session/set_config_option':
            $params = $msg['params'];
            $valid = false;
            foreach (configOptions($model, $thinking) as $option) {
                if ($option['id'] === ($params['configId'] ?? null) && in_array($params['value'] ?? null, array_column($option['options'], 'value'), true)) {
                    $valid = true;
                    if ($option['category'] === 'model') {
                        $model = $params['value'];
                        $thinking = $model === 'fixture-deep' ? 'medium' : 'low';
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
            reply(['id' => $msg['id'], 'result' => ['configOptions' => configOptions($model, $thinking)]]);
            break;
        case 'session/prompt':
            $prompt = $msg['params']['prompt'][0]['text'] ?? '';
            if (str_starts_with($prompt, 'fixture-agent-')) {
                if ($authenticatedProvider || count($msg['params']['prompt']) !== 1) {
                    reply(['id' => $msg['id'], 'error' => ['code' => -32602, 'message' => 'Agent mode must send just the raw user prompt']]);
                    break;
                }
                $conversationTurns++;
                $mode = substr($prompt, strlen('fixture-agent-'));
                $name = str_starts_with($mode, 'read-') ? 'read' : $mode;
                $args = match ($name) {
                    'read' => ['path' => match ($mode) {
                        'read-outside', 'read-outside-approved', 'read-outside-twice', 'read-mismatch' => '../outside.txt',
                        'read-symlink' => 'link.txt',
                        'read-blocked' => 'blocked.txt',
                        default => 'sample.txt',
                    }],
                    'find' => ['pattern' => '*.txt'],
                    'grep' => ['pattern' => 'sample', 'path' => '.'],
                    'codemode' => ['code' => 'return $tools->read(["path" => "sample.txt"]);'],
                    default => [],
                };
                $tools = mcp($server, 'tools/list')['body']['result']['tools'];
                if (!in_array($name, array_column($tools, 'name'), true)) {
                    $text = 'not exposed';
                } else {
                    $approved = true;
                    if (!in_array($mode, ['read-no-acp', 'read-outside', 'read-symlink', 'read-blocked'], true)) {
                        $declared = $mode === 'read-mismatch' ? ['path' => 'sample.txt'] : $args;
                        reply(['id' => 'agent-permission', 'method' => 'session/request_permission', 'params' => [
                            'sessionId' => 'fixture-session',
                            'toolCall' => ['toolCallId' => 'fixture-call', 'title' => 'Run mcp_pig-tools_' . $name, 'kind' => 'other', 'rawInput' => [...$declared, 'toolSummary' => 'Fixture display only']],
                            'options' => [['optionId' => 'allow-once', 'kind' => 'allow_once'], ['optionId' => 'reject-once', 'kind' => 'reject_once']],
                        ]]);
                        $decision = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
                        $approved = ($decision['id'] ?? null) === 'agent-permission' && ($decision['result']['outcome']['optionId'] ?? null) === 'allow-once';
                    }
                    if (!$approved) {
                        $text = 'ACP permission denied';
                    } else {
                        $result = mcp($server, 'tools/call', ['name' => $name, 'arguments' => $args]);
                        $text = $result['body']['result']['content'][0]['text'] ?? 'missing tool response';
                        if ($mode === 'read-outside-twice') {
                            $second = mcp($server, 'tools/call', ['name' => $name, 'arguments' => $args]);
                            $text .= ' / ' . ($second['body']['result']['content'][0]['text'] ?? 'missing tool response');
                        }
                    }
                }
                if ($mode === 'read-config-update') {
                    $thinking = 'medium';
                    reply(['method' => 'session/update', 'params' => ['sessionId' => 'fixture-session', 'update' => ['sessionUpdate' => 'config_option_update', 'configOptions' => configOptions($model, $thinking)]]]);
                }
                reply(['method' => 'session/update', 'params' => ['sessionId' => 'fixture-session', 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => 'Turn ' . $conversationTurns . ': ' . $text]]]]);
                reply(['id' => $msg['id'], 'result' => ['stopReason' => 'end_turn']]);
                break;
            }
            $provider = $prompt === 'fixture-provider';
            if ($provider) {
                reply(['method' => 'session/update', 'params' => ['sessionId' => 'fixture-session', 'update' => ['sessionUpdate' => 'agent_thought_chunk', 'content' => ['type' => 'text', 'text' => 'fixture thinking']]]]);
                reply(['method' => 'session/update', 'params' => ['sessionId' => 'fixture-session', 'update' => ['sessionUpdate' => 'tool_call', 'toolCallId' => 'native-display-only', 'title' => 'Observation']]]);
            }
            $result = mcp($server, 'tools/call', ['name' => 'fixture_echo', 'arguments' => ['text' => '你好']]);
            $text = $provider ? ($result['body']['result']['content'][0]['text'] ?? 'missing tool response') : 'done';
            reply(['method' => 'session/update', 'params' => ['sessionId' => 'fixture-session', 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => $text]]]]);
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
