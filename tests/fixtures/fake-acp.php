<?php

declare(strict_types=1);

// No network access except the ephemeral loopback bridge provided in session/new.
$server = null;
$permissionRequest = null;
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
        reply(['id' => $permissionRequest, 'result' => ['permission' => $msg['result']['outcome']['outcome']]]);
        continue;
    }
    switch ($msg['method'] ?? '') {
        case 'initialize':
            reply(['id' => $msg['id'], 'result' => ['protocolVersion' => 1, 'agentCapabilities' => ['mcpCapabilities' => ['http' => true]]]]);
            break;
        case 'session/new':
            $server = $msg['params']['mcpServers'][0];
            $unauthorized = mcp($server, 'tools/list', authenticated: false);
            $init = mcp($server, 'initialize', ['protocolVersion' => '2025-03-26']);
            $tools = mcp($server, 'tools/list');
            reply(['id' => $msg['id'], 'result' => ['sessionId' => 'fixture-session', 'unauthorized' => $unauthorized['status'], 'init' => $init['body'], 'tools' => $tools['body']['result']['tools']]]);
            break;
        case 'session/prompt':
            $result = mcp($server, 'tools/call', ['name' => 'fixture_echo', 'arguments' => ['text' => '你好']]);
            reply(['method' => 'session/update', 'params' => ['sessionId' => 'fixture-session', 'update' => ['sessionUpdate' => 'agent_message_chunk', 'content' => ['type' => 'text', 'text' => 'done']]]]);
            reply(['id' => $msg['id'], 'result' => ['stopReason' => 'end_turn', 'tool' => $result['body']]]);
            break;
        case 'permission':
            $permissionRequest = $msg['id'];
            reply(['id' => 'permission', 'method' => 'session/request_permission', 'params' => ['sessionId' => 'fixture-session']]);
            break;
        case 'hang':
            break;
        case 'exit':
            exit(0);
        default:
            reply(['id' => $msg['id'], 'error' => ['code' => -32601, 'message' => 'Unknown method']]);
    }
}
