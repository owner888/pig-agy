<?php

declare(strict_types=1);

// A synthetic native conversation. It has no tools and accepts only explicitly expected context.
$statePath = $argv[1];
$expectedContext = $argv[2] ?? null;
$state = ['id' => 'fixture-native', 'cwd' => null, 'turns' => 0, 'model' => 'fixture-one', 'thinking' => 'low'];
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
            $result = ['protocolVersion' => 1, 'agentCapabilities' => ['sessionCapabilities' => ['resume' => new stdClass(), 'close' => new stdClass(), ...($expectedContext === null ? [] : ['systemPrompt' => new stdClass()])]]];
        } elseif (in_array($method, ['session/new', 'session/resume'], true)) {
            if (($params['mcpServers'] ?? null) !== [] || isset($params['_meta'])) {
                throw new RuntimeException('Host tools or extra context are not allowed in this fixture');
            }
            $expectedAppend = $expectedContext === null ? null : ['mode' => 'append', 'content' => [['type' => 'text', 'text' => $expectedContext]]];
            if (($params['systemPrompt'] ?? null) !== $expectedAppend) {
                throw new RuntimeException('Unexpected reviewed context');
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
