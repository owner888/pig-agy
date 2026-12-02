<?php

declare(strict_types=1);

use Pig\CodingAgent\Extensions\Events\InputEvent;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\Results\InputEventResult;
use Pig\CodingAgent\Usage\UsageView;
use Pig\Mcp\Transports\StdioTransport;
use PigAgy\AcpAgent;
use PigAgy\AcpClient;
use PigAgy\AcpInputRouter;
use PigAgy\AcpTranscriptRenderer;
use PigAgy\AgyUsage;

require_once __DIR__ . '/../src/AcpClient.php';
require_once __DIR__ . '/../src/ToolBridge.php';
require_once __DIR__ . '/../src/BridgeServer.php';
require_once __DIR__ . '/../src/AcpContextUsage.php';
require_once __DIR__ . '/../src/AgyUsage.php';
require_once __DIR__ . '/../src/AcpTranscript.php';
require_once __DIR__ . '/../src/AcpTranscriptRenderer.php';
require_once __DIR__ . '/../src/AcpLiveView.php';
require_once __DIR__ . '/../src/AcpBinding.php';
require_once __DIR__ . '/../src/AcpSessionConfig.php';
require_once __DIR__ . '/../src/AcpAgent.php';
require_once __DIR__ . '/../src/AcpInputRouter.php';

return static function (ExtensionApi $pig): void {
    $pig->registerMessageRenderer(AcpTranscriptRenderer::TYPE, AcpTranscriptRenderer::render(...));
    // Official CLI quota, queried only from /usage or /agy usage, not a periodic footer poll.
    $pig->registerUsage('agy-cli', ['en' => 'Antigravity CLI', 'zh-CN' => 'Antigravity CLI'], AgyUsage::fetch(...), status: false);
    // The official Antigravity harness owns the Agent and its conversation.
    $agent = new AcpAgent(static fn (string $workspace, Closure $update, Closure $permission): AcpClient => new AcpClient(
        new StdioTransport(getenv('AGY_BIN') ?: 'agy', ['acp', '--process-per-session', '--sandbox'], cwd: $workspace),
        $update,
        $permission,
    ));
    $router = new AcpInputRouter();
    $chat = static function (string $prompt, ExtensionContext $ctx, array $images = []) use ($agent, $pig): void {
        try {
            $answer = $agent->prompt($prompt, $ctx, $images);
            if ($ctx->mode() === 'tui') {
                // Empty content is excluded by pig's toLlm(). Details are display-only and
                // persist with the session; no extra pig model or tool call is generated.
                $pig->sendMessage(AcpTranscriptRenderer::TYPE, [], display: true, details: $answer['display'], triggerTurn: false);
            } else {
                // RPC/Web currently renders custom-message content, not PHP renderers.
                foreach ($answer['display']['tools'] as $tool) {
                    $ctx->ui->notify($tool['source'] . '/' . $tool['name'] . ': ' . $tool['status']);
                }
                $ctx->ui->notify($answer['text'] !== '' ? $answer['text'] : 'Antigravity returned no text.');
                if ($answer['stopReason'] !== 'end_turn') {
                    $ctx->ui->notify('Antigravity stopped: ' . $answer['stopReason'], 'warning');
                }
            }
        } catch (Throwable $error) {
            $ctx->ui->notify('ACP turn failed: ' . $error->getMessage(), 'error');
        }
    };
    $pig->on('input', static fn (InputEvent $event, ExtensionContext $ctx): InputEventResult => $router->handle($event, $ctx, $chat));
    $pig->on('session_shutdown', static function ($event, ExtensionContext $ctx) use ($agent, $router): void {
        try {
            $router->disable($ctx);
            $ctx->ui->setStatus('agy-usage', null);
        } finally {
            $agent->close();
        }
    });
    $pig->on('before_agent_start', static function ($event, ExtensionContext $ctx) use ($agent): void {
        if ($agent->isBusy()) {
            $agent->close();
            $ctx->ui->notify('Antigravity turn cancelled before starting pig.');
        }
    });
    $pig->registerCommand('agy', static function (string $args, ExtensionContext $ctx) use ($agent, $router, $chat): void {
        $args = trim($args);
        if ($args === 'on') {
            try {
                $router->enable($ctx);
                $ctx->ui->setStatus('agy-usage', $agent->usageLine());
                $ctx->ui->notify('Antigravity input enabled. Type normally; /agy off returns to pig.');
            } catch (Throwable $error) {
                $ctx->ui->notify($error->getMessage(), 'error');
            }
            return;
        }
        if ($args === 'cancel') {
            $ctx->ui->notify($agent->cancel() ? 'Antigravity cancellation requested.' : 'No active Antigravity turn.');
            return;
        }
        if ($args === 'off' || $args === 'close') {
            try {
                $router->disable($ctx);
                $ctx->ui->setStatus('agy-usage', null);
                if ($args === 'close') {
                    $agent->forget($ctx);
                } elseif ($agent->isBusy()) {
                    $agent->close();
                }
                $ctx->ui->notify($args === 'close' ? 'Antigravity session closed.' : 'Input returned to pig.');
            } catch (Throwable $error) {
                $ctx->ui->notify('ACP close failed: ' . $error->getMessage(), 'error');
            }
            return;
        }
        if ($args === 'usage') {
            try {
                $ctx->ui->notify(UsageView::text(AgyUsage::fetch(), title: 'Antigravity CLI') . "\n" . ($agent->usageLine() ?? 'ACP context: not reported'));
            } catch (Throwable $error) {
                $ctx->ui->notify('ACP usage failed: ' . $error->getMessage(), 'error');
            }
            return;
        }
        foreach (['model' => 'model', 'thinking' => 'thought_level', 'mode' => 'mode'] as $command => $category) {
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
            $chat($prompt, $ctx);
            return;
        }
        if (!in_array($args, ['doctor', 'doctor session'], true)) {
            $ctx->ui->notify('Usage: /agy on | off | chat [prompt] | cancel | model [id] | thinking [level] | mode [value] | usage | close | doctor [session]');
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
            $ctx->ui->notify("ACP v1 ready ({$version}); HTTP MCP: " . ($http ? 'supported' : 'not advertised') . '; system append: ' . ($append ? 'supported' : 'not advertised') . '.');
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
    }, 'Chat with Antigravity, select model/thinking/mode, close session, or check ACP');
};
