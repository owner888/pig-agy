<?php

declare(strict_types=1);

use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\Mcp\Transports\StdioTransport;
use PigAgy\AcpAgent;
use PigAgy\AcpClient;

require_once __DIR__ . '/../src/AcpClient.php';
require_once __DIR__ . '/../src/ToolBridge.php';
require_once __DIR__ . '/../src/BridgeServer.php';
require_once __DIR__ . '/../src/AcpAgent.php';

return static function (ExtensionApi $pig): void {
    // Interactive Agent mode is separate from the still-gated model Provider prototype.
    $agent = new AcpAgent(static fn (string $workspace, Closure $update, Closure $permission): AcpClient => new AcpClient(
        new StdioTransport(getenv('AGY_BIN') ?: 'agy', ['acp', '--process-per-session', '--sandbox'], cwd: $workspace),
        $update,
        $permission,
    ));
    $pig->on('session_shutdown', static function ($event, ExtensionContext $ctx) use ($agent): void {
        $agent->close();
    });
    $pig->on('before_agent_start', static function ($event, ExtensionContext $ctx) use ($agent): void {
        if ($agent->isBusy()) {
            $agent->close();
            $ctx->ui->notify('Antigravity turn cancelled before starting pig.');
        }
    });
    $pig->registerCommand('agy', static function (string $args, ExtensionContext $ctx) use ($agent): void {
        $args = trim($args);
        if ($args === 'close') {
            try {
                $agent->close();
                $ctx->ui->notify('Antigravity session closed.');
            } catch (Throwable $error) {
                $ctx->ui->notify('ACP close failed: ' . $error->getMessage(), 'error');
            }
            return;
        }
        foreach (['model' => 'model', 'thinking' => 'thought_level'] as $command => $category) {
            if ($args === $command || str_starts_with($args, $command . ' ')) {
                $value = $args === $command ? null : trim(substr($args, strlen($command) + 1));
                try {
                    $result = $agent->configure($category, $ctx, $value);
                    $ctx->ui->notify($result['message'], $result['ok'] ? 'info' : 'warning');
                } catch (Throwable $error) {
                    $ctx->ui->notify('ACP configuration failed: ' . $error->getMessage(), 'error');
                }
                return;
            }
        }
        if ($args === 'chat' || str_starts_with($args, 'chat ')) {
            $prompt = $args === 'chat' ? $ctx->ui->editor('Antigravity prompt') : substr($args, 5);
            if ($prompt === null || trim($prompt) === '') {
                return;
            }
            try {
                $answer = $agent->prompt($prompt, $ctx);
                $ctx->ui->notify($answer['text'] !== '' ? $answer['text'] : 'Antigravity returned no text.');
                if ($answer['stopReason'] !== 'end_turn') {
                    $ctx->ui->notify('Antigravity stopped: ' . $answer['stopReason'], 'warning');
                }
            } catch (Throwable $error) {
                $ctx->ui->notify('ACP turn failed: ' . $error->getMessage(), 'error');
            }
            return;
        }
        if (!in_array($args, ['doctor', 'doctor session'], true)) {
            $ctx->ui->notify('Usage: /agy chat [prompt] | model [id] | thinking [level] | close | doctor [session]');
            return;
        }
        $binary = getenv('AGY_BIN') ?: 'agy';
        $transport = new StdioTransport($binary, ['acp', '--process-per-session', '--sandbox']);
        $client = new AcpClient($transport);
        try {
            $result = $client->initialize($ctx->signal);
            $caps = $result['agentCapabilities'] ?? [];
            $http = ($caps['mcpCapabilities']['http'] ?? false) === true;
            $append = isset($caps['sessionCapabilities']['systemPrompt']) || ($caps['_meta']['antigravity']['systemPrompt']['append'] ?? false) === true;
            $version = $result['agentInfo']['version'] ?? '-';
            $ctx->ui->notify("ACP v1 ready ({$version}); HTTP MCP: " . ($http ? 'supported' : 'not advertised') . '; system append: ' . ($append ? 'supported' : 'not advertised') . '. Provider not enabled.');
            if ($args === 'doctor session') {
                // No credentials, host tools or model prompt are sent by this diagnostic.
                $session = $client->request('session/new', ['cwd' => sys_get_temp_dir(), 'mcpServers' => []], signal: $ctx->signal);
                $id = $session['sessionId'] ?? null;
                if (!is_string($id) || $id === '') {
                    throw new RuntimeException('ACP session/new returned no session ID');
                }
                if (isset($caps['sessionCapabilities']['close'])) {
                    $client->request('session/close', ['sessionId' => $id], signal: $ctx->signal);
                }
                $ctx->ui->notify('ACP session creation succeeded; no model prompt sent.');
            }
        } catch (Throwable $error) {
            $ctx->ui->notify('ACP diagnostic failed: ' . $error->getMessage(), 'error');
        } finally {
            $client->close();
        }
    }, 'Chat with Antigravity, select model/thinking, close session, or check ACP');
};
