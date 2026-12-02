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
    // The first milestone deliberately registers no model: the real CLI's native-tool
    // restrictions must be verified before a provider turn can safely use the bridge.
    $pig->registerCommand('agy', static function (string $args, ExtensionContext $ctx): void {
        if (trim($args) !== 'doctor') {
            $ctx->ui->notify('Usage: /agy doctor (ACP handshake only)');
            return;
        }
        $binary = getenv('AGY_BIN') ?: 'agy';
        $transport = new StdioTransport($binary, ['acp']);
        $client = new AcpClient($transport);
        try {
            $result = $client->initialize();
            $http = ($result['agentCapabilities']['mcpCapabilities']['http'] ?? false) === true;
            $ctx->ui->notify('ACP v1 ready; HTTP MCP: ' . ($http ? 'supported' : 'not advertised') . '. Provider not enabled.');
        } catch (Throwable $error) {
            $ctx->ui->notify('ACP handshake failed: ' . $error->getMessage(), 'error');
        } finally {
            $client->close();
        }
    }, 'Check the official Antigravity CLI ACP connection');
};
