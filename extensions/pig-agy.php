<?php

declare(strict_types=1);

use Pig\Async\Async;
use Pig\CodingAgent\Config;
use Pig\CodingAgent\Extensions\Events\InputEvent;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionCommandContext;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\ExternalAgentChoice;
use Pig\CodingAgent\Extensions\Results\InputEventResult;
use Pig\CodingAgent\Extensions\Results\SessionBeforeCompactResult;
use Pig\CodingAgent\Extensions\Results\SessionBeforeTreeResult;
use Pig\CodingAgent\Interactive\ToolExecutionComponent;
use Pig\CodingAgent\Usage\UsageView;
use Pig\Mcp\Transports\StdioTransport;
use PigAgy\AcpAgent;
use PigAgy\AcpBinding;
use PigAgy\AcpClient;
use PigAgy\AcpCommand;
use PigAgy\AcpDeletion;
use PigAgy\AcpHandoff;
use PigAgy\AcpInputRouter;
use PigAgy\AcpModels;
use PigAgy\AcpProjectContext;
use PigAgy\AcpTranscript;
use PigAgy\AcpTranscriptRenderer;
use PigAgy\AgyUsage;

require_once __DIR__ . '/../src/AcpClient.php';
require_once __DIR__ . '/../src/AcpCommand.php';
require_once __DIR__ . '/../src/HostAccess.php';
require_once __DIR__ . '/../src/ToolBridge.php';
require_once __DIR__ . '/../src/BridgeServer.php';
require_once __DIR__ . '/../src/AcpModels.php';
require_once __DIR__ . '/../src/AcpContextUsage.php';
require_once __DIR__ . '/../src/AgyUsage.php';
require_once __DIR__ . '/../src/AcpTranscript.php';
require_once __DIR__ . '/../src/AcpTranscriptRenderer.php';
require_once __DIR__ . '/../src/AcpLiveView.php';
require_once __DIR__ . '/../src/AcpBinding.php';
require_once __DIR__ . '/../src/AcpDeletion.php';
require_once __DIR__ . '/../src/AcpSessionConfig.php';
require_once __DIR__ . '/../src/AcpProjectContext.php';
require_once __DIR__ . '/../src/AcpAgent.php';
require_once __DIR__ . '/../src/AcpInputRouter.php';
require_once __DIR__ . '/../src/AcpHandoff.php';

return static function (ExtensionApi $pig): void {
    $cardFactory = static fn (string $name, array $arguments, int $pad, ?string $id): ToolExecutionComponent => $pig->createToolExecutionComponent($name, $arguments, $pad, $id);
    $pig->registerMessageRenderer(AcpTranscriptRenderer::TYPE, static fn ($message, $options, $theme) => AcpTranscriptRenderer::render($message, $options, $theme, $cardFactory));
    $pig->registerSessionDeletionHandler(AcpBinding::TYPE, AcpDeletion::delete(...));
    // Official CLI quota, queried only from /usage or /agy usage, not a periodic footer poll.
    $pig->registerUsage('agy-cli', ['en' => 'Antigravity CLI', 'zh-CN' => 'Antigravity CLI'], AgyUsage::fetch(...), status: false);
    // The official Antigravity harness owns the Agent and its conversation.
    $router = new AcpInputRouter($pig);
    $agent = new AcpAgent(static fn (string $workspace, Closure $update, Closure $permission, bool $skipPermissions): AcpClient => new AcpClient(
        new StdioTransport(getenv('AGY_BIN') ?: 'agy', AcpCommand::arguments($skipPermissions), cwd: $workspace),
        $update,
        $permission,
    ), $pig, onConversation: $router->claim(...));
    $handoff = new AcpHandoff($pig);
    $models = new AcpModels(cachePath: Config::home() . '/agy-models.json');
    $pig->registerExternalAgent(new ExternalAgentChoice(
        'agy', 'agy', 'Official ACP Agent · subscription',
        static function (ExtensionContext $ctx, ?string $model) use ($agent, $handoff, $router): void {
            if ($handoff->isBusy()) {
                throw new RuntimeException('Handoff is in progress. Wait or use /agy cancel.');
            }
            if ($agent->isBusy()) {
                // A model change needs the idle ACP connection; asking mid-turn is not an error.
                $ctx->ui->notify(
                    $agent->isStarting()
                        ? 'Antigravity is still creating the session. Choose the model when it is ready.'
                        : 'Antigravity is still working on the current turn. Change the model when it ends.',
                    $agent->isStarting() ? 'info' : 'warning',
                );
                return;
            }
            // Select the route before the first ACP await. Even a failed setup stays
            // selected until the person explicitly switches it off or starts /new.
            $router->enable($ctx);
            $result = $agent->configure('model', $ctx, $model);
            $ctx->ui->notify($result['message'], $result['ok'] ? 'info' : 'warning');
        },
        static fn (ExtensionContext $ctx): ?array => $router->isActive()
            ? ['label' => $agent->modelLabel(), 'context' => $agent->usageLine(), 'model' => $agent->currentModelRow(), 'busy' => $agent->isBusy(),
                'thinkingLevel' => $agent->currentThinkingLevel(), 'thinkingLevels' => $agent->thinkingLevels()]
            : null,
        $models->models(...),
        // The host's Stop (a Web page has no escape key) reaches the Agent, not the pig session.
        static fn (ExtensionContext $ctx): bool => $agent->cancel(),
        setThinking: static function (ExtensionContext $ctx, string $level) use ($agent): void {
            $result = $agent->configure('thought_level', $ctx, $level);
            if (!$result['ok']) {
                throw new RuntimeException($result['message']);
            }
        },
    ));
    $chat = static function (string $prompt, ExtensionContext $ctx, array $images = []) use ($agent, $pig, $router): void {
        try {
            $router->enable($ctx);
            if ($agent->isBusy()) {
                // Typed while a turn (or the conversation's own setup) was still running: the
                // words go back to the prompt rather than becoming an error nobody can act on.
                $ctx->ui->setEditorText($prompt);
                $ctx->ui->notify(
                    $agent->isStarting()
                        ? 'Antigravity is still creating the session. Your message is back in the prompt.'
                        : 'Antigravity is still working on the current turn. Your message is back in the prompt.',
                    $agent->isStarting() ? 'info' : 'warning',
                );
                return;
            }
            $answer = $agent->prompt($prompt, $ctx, $images);
            // Prompt and native display events were already saved. Persist only the reply,
            // without replaying tool events or duplicating the prompt on the error path.
            $pig->sendMessage(['customType' => AcpTranscriptRenderer::TYPE, 'content' => [], 'display' => true, 'details' => AcpTranscript::replyRecord($answer['display'])], ['triggerTurn' => false]);
        } catch (Throwable $error) {
            $ctx->ui->notify('ACP turn failed: ' . $error->getMessage(), 'error');
        }
    };
    $pig->on('input', static function (InputEvent $event, ExtensionContext $ctx) use ($router, $chat, $handoff): InputEventResult {
        if ($handoff->isBusy() && in_array($event->source, ['interactive', 'rpc'], true) && !str_starts_with(ltrim($event->text), '/')) {
            $ctx->ui->notify('Handoff is in progress. Wait or use /agy cancel.', 'warning');
            return InputEventResult::handled();
        }
        return $router->handle($event, $ctx, $chat);
    });
    $pig->on('session_start', static function ($event, ExtensionContext $ctx) use ($router, $models, $pig): void {
        $router->restore($ctx);
        if (!$ctx->hasUi || !in_array($ctx->mode(), ['tui', 'rpc'], true) || $ctx->sessionManager === null
            || !$ctx->isProjectTrusted() || $pig->isIncognito()
            || in_array(strtolower((string) getenv('PIG_OFFLINE')), ['1', 'true', 'yes'], true)) {
            return;
        }
        // Only the read-only official catalogue command is warmed. No ACP connection or native
        // Agent startup is authorized here. Model completion and the picker never await this task.
        Async::spawn(static function () use ($models, $ctx): void {
            try {
                $models->warmOnce();
            } catch (Throwable $error) {
                $ctx->ui->notify('Model catalogue: ' . $error->getMessage(), 'warning');
            }
        });
    });
    $pig->on('session_shutdown', static function ($event, ExtensionContext $ctx) use ($agent, $router, $handoff): void {
        $handoff->cancel();
        try {
            $router->reset();
        } finally {
            $agent->close();
        }
    });
    $pig->on('before_agent_start', static function ($event, ExtensionContext $ctx) use ($agent, $handoff, $router): void {
        $handoff->cancel();
        if ($router->guardPigRun($ctx)) {
            return;
        }
        if ($agent->isBusy()) {
            $ctx->abort();
            $ctx->ui->notify('Antigravity operation in progress. Wait or use /agy cancel.', 'warning');
        }
    });
    $pig->on('session_before_compact', static function ($event, ExtensionContext $ctx) use ($router): ?SessionBeforeCompactResult {
        if ($router->isOwned() || AcpBinding::isOwned($ctx)) {
            $ctx->ui->notify('Antigravity owns its context; pig model compaction is disabled for this session.', 'warning');
            return new SessionBeforeCompactResult(cancel: true);
        }
        return null;
    });
    $pig->on('session_before_tree', static function ($event, ExtensionContext $ctx) use ($router): ?SessionBeforeTreeResult {
        if (($router->isOwned() || AcpBinding::isOwned($ctx)) && $event->preparation->userWantsSummary) {
            $ctx->ui->notify('Choose tree navigation without a pig model summary in an Antigravity session.', 'warning');
            return new SessionBeforeTreeResult(cancel: true);
        }
        return null;
    });
    $pig->registerCommand('agy', ['handler' => static function (string $args, ExtensionContext $ctx) use ($agent, $router, $chat, $handoff, $models, $pig): void {
        if (!$ctx instanceof ExtensionCommandContext) {
            $ctx->ui->notify('Antigravity commands require a user-entered slash command.', 'warning');
            return;
        }
        $args = trim($args);
        if ($handoff->isBusy() && !in_array($args, ['cancel', 'off', 'close'], true)) {
            $ctx->ui->notify('Handoff is in progress. Wait or use /agy cancel.', 'warning');
            return;
        }
        if ($args === 'on') {
            try {
                $router->enable($ctx);
                $ctx->ui->notify($router->isOwned() ? 'Antigravity session input enabled. Use /new for a normal pig session.' : 'Antigravity input enabled. Type normally. Creating an ACP conversation assigns this session to Antigravity.');
            } catch (Throwable $error) {
                $ctx->ui->notify($error->getMessage(), 'error');
            }
            return;
        }
        if ($args === 'cancel') {
            $cancelled = $agent->cancel() || $handoff->cancel();
            $ctx->ui->notify($cancelled ? 'Antigravity cancellation requested.' : 'No active Antigravity turn or handoff.');
            return;
        }
        if ($args === 'compact') {
            try {
                $result = $agent->compact($ctx);
                $ctx->ui->notify($result['message'], $result['ok'] ? 'info' : 'warning');
            } catch (Throwable $error) {
                $ctx->ui->notify('Antigravity compaction failed: ' . $error->getMessage(), 'error');
            }
            return;
        }
        if (in_array($args, ['context', 'context clear'], true)) {
            // No static copy is sent. The Agent reads pig's project files through the host tools.
            $ctx->ui->notify('Static project-context append was removed. Antigravity reads pig project files on demand through the host read tools, subject to the project read grant.');
            return;
        }
        if ($args === 'skills') {
            try {
                $metadata = AcpProjectContext::skillMetadata($ctx);
                $ctx->ui->notify($metadata === '' ? 'No visible skill descriptions.' : $metadata);
            } catch (Throwable $error) {
                $ctx->ui->notify('Skills: ' . $error->getMessage(), 'warning');
            }
            return;
        }
        if ($args === 'handoff') {
            if ($router->isOwned()) {
                $ctx->ui->notify('This session already belongs to Antigravity; hand off from an ordinary pig session instead.', 'warning');
                return;
            }
            if ($agent->isBusy()) {
                $ctx->ui->notify('Wait for Antigravity to finish starting or its current turn before generating a handoff.', 'warning');
                return;
            }
            try {
                $sent = $handoff->run($ctx, static function (string $reviewed, ExtensionContext $context) use ($router, $chat): void {
                    $router->enable($context);
                    $chat($reviewed, $context);
                });
                if (!$sent) {
                    $ctx->ui->notify('Handoff cancelled; nothing sent to Antigravity.');
                }
            } catch (Throwable $error) {
                $ctx->ui->notify('Handoff failed: ' . $error->getMessage(), 'error');
            }
            return;
        }
        if ($args === 'off' || $args === 'close') {
            if ($args === 'off' && $router->isOwned()) {
                $ctx->ui->notify('This session belongs to Antigravity. Use /new for an ordinary pig session.', 'warning');
                return;
            }
            $handoff->cancel();
            try {
                if (!$router->isOwned()) {
                    $router->disable($ctx);
                }
                if ($args === 'close') {
                    $agent->forget($ctx);
                    if ($router->isOwned()) {
                        $router->claim($ctx);
                    }
                } elseif ($agent->isBusy()) {
                    $agent->close();
                }
                $ctx->ui->notify($args === 'close' ? ($router->isOwned() ? 'Antigravity conversation closed; next input starts a new ACP conversation.' : 'Antigravity session closed.') : 'Input returned to pig.');
            } catch (Throwable $error) {
                $ctx->ui->notify('ACP close failed: ' . $error->getMessage(), 'error');
            }
            return;
        }
        if ($args === 'usage') {
            try {
                $ctx->ui->notify(UsageView::text(AgyUsage::fetch(), title: 'Antigravity CLI') . "\n" . ($agent->contextUsageLine() ?? 'ACP context: not reported'));
            } catch (Throwable $error) {
                $ctx->ui->notify('ACP usage failed: ' . $error->getMessage(), 'error');
            }
            return;
        }
        if ($args === 'models refresh') {
            if ($ctx->sessionManager === null || $pig->isIncognito() || !$ctx->isProjectTrusted()
                || in_array(strtolower((string) getenv('PIG_OFFLINE')), ['1', 'true', 'yes'], true)) {
                $ctx->ui->notify('Refresh the model catalogue in a normal trusted online session.', 'warning');
                return;
            }
            if ($agent->isBusy()) {
                $ctx->ui->notify('Wait for Antigravity to finish starting or its current turn before refreshing the model list.', 'warning');
                return;
            }
            try {
                $ctx->ui->notify('Refreshed ' . count($models->refresh()) . ' official models.');
            } catch (Throwable $error) {
                $ctx->ui->notify('Model catalogue: ' . $error->getMessage(), 'warning');
            }
            return;
        }
        if ($args === 'mode' || str_starts_with($args, 'mode ')) {
            $ctx->ui->notify('Native mode is controlled by the official Agent; pig does not change its permission mode.', 'warning');
            return;
        }
        foreach (['model' => 'model', 'thinking' => 'thought_level'] as $command => $category) {
            if ($args === $command || str_starts_with($args, $command . ' ')) {
                $value = $args === $command ? null : trim(substr($args, strlen($command) + 1));
                try {
                    $router->enable($ctx);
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
            $ctx->ui->notify('Usage: /agy on | off | chat [prompt] | handoff | skills | compact | cancel | model [id] | models refresh | thinking [level] | usage | close | doctor [session]');
            return;
        }
        $binary = getenv('AGY_BIN') ?: 'agy';
        $transport = new StdioTransport($binary, AcpCommand::arguments());
        $client = new AcpClient($transport);
        try {
            $result = $client->initialize($ctx->signal);
            $caps = $result['agentCapabilities'] ?? [];
            $http = ($caps['mcpCapabilities']['http'] ?? false) === true;
            $version = $result['agentInfo']['version'] ?? '-';
            $ctx->ui->notify("ACP v1 ready ({$version}); HTTP MCP: " . ($http ? 'supported' : 'not advertised') . '.');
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
    }, 'description' => 'Chat with Antigravity, select model/thinking, close session, or check ACP']);
};
