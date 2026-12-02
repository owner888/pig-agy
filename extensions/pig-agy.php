<?php

declare(strict_types=1);

use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\Mcp\Transports\StdioTransport;
use PigAgy\AcpClient;

require_once __DIR__ . '/../src/AcpClient.php';
require_once __DIR__ . '/../src/ToolBridge.php';
require_once __DIR__ . '/../src/BridgeServer.php';

return static function (ExtensionApi $pig): void {
    // Live Provider registration is gated on verified native-tool policy and explicit API auth.
    $pig->registerCommand('agy', static function (string $args, ExtensionContext $ctx): void {
        $args = trim($args);
        if (!in_array($args, ['doctor', 'doctor session'], true)) {
            $ctx->ui->notify('Usage: /agy doctor [session]');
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
    }, 'Check the official Antigravity CLI ACP connection');
};
