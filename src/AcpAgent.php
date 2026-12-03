<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\Agent\AgentToolResult;
use Pig\Ai\ImageContent;
use Pig\Async\AbortController;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\CustomMessage;
use Pig\CodingAgent\Tools\Paths;
use Pig\CodingAgent\Theme\Theme;
use Pig\CodingAgent\Tools\ToolSet;
use Pig\Codemode\Declarations;
use Pig\Tui\Keybindings as TuiKeybindings;
use Pig\Tui\Keys;
use Pig\Tui\TUI;
use RuntimeException;
use Throwable;

/** Interactive Antigravity agent, not a model provider. agy owns the conversation and its native tools. */
final class AcpAgent
{
    private const string DEFAULT_ACP_MODE = 'auto';
    private const array READ_TOOLS = ['read', 'find', 'grep'];
    private const array HOST_TOOLS = [...self::READ_TOOLS, 'codemode', 'read_skill'];
    private ?AgentSession $owner = null;
    private ?ExtensionContext $active = null;
    private ?AbortController $abort = null;
    private ?AbortController $promptAbort = null;
    private ?string $cancelTimer = null;
    private bool $cancelRequested = false;
    private bool $asking = false;
    private ?AcpClient $client = null;
    private ?BridgeServer $server = null;
    private ?string $remoteId = null;
    private ?string $workspace = null;
    private bool $canClose = false;
    private bool $supportsImages = false;
    private bool $hostBusy = false;
    private bool $approvalBusy = false;
    private bool $prompting = false;
    private array $configOptions = [];
    private ?AcpContextUsage $usage = null;
    private ?AcpTranscript $transcript = null;
    private ?AcpLiveView $liveView = null;
    private ?TUI $liveTui = null;
    private ?string $grantRoot = null;
    /** @var list<string> */
    private array $grantedReads = [];
    /** @var array{name:string,args:array}|null Explicit ACP one-time approval, consumed by the next host request. */
    private ?array $hostApproval = null;

    /** @param Closure(string, Closure, Closure): AcpClient $connect */
    public function __construct(private readonly Closure $connect, private readonly ?Closure $cardFactory = null, private readonly bool $inlineFooter = false)
    {
    }

    public function isBusy(): bool
    {
        return $this->active !== null;
    }

    public function hasConversation(): bool
    {
        return $this->remoteId !== null;
    }

    public function usageLine(): ?string
    {
        return $this->usage?->line();
    }

    public function modelLabel(): string
    {
        $model = $this->config('model')['currentValue'] ?? null;
        $thinking = $this->config('thought_level')['currentValue'] ?? null;
        $mode = $this->config('mode')['currentValue'] ?? null;
        return $model === null ? 'Antigravity (ACP)' : '(agy) ' . $model . ($thinking === null ? '' : ' • ' . $thinking) . ($mode === null ? '' : ' · ' . $mode);
    }

    /** Stop host tools immediately, then give the official ACP turn a bounded cancellation grace. */
    public function cancel(string $reason = 'Antigravity cancelled'): bool
    {
        if ($this->abort === null || $this->abort->signal->aborted()) {
            return false;
        }
        $this->abort->abort($reason);
        $client = $this->client;
        $promptAbort = $this->promptAbort;
        $id = $this->remoteId;
        if (!$this->prompting || $client === null || $promptAbort === null || $id === null) {
            return true;
        }
        $this->cancelRequested = true;
        $this->cancelTimer = Loop::get()->delay(5.0, static fn () => $promptAbort->abort('ACP cancellation was not acknowledged within 5 seconds'));
        Async::spawn(function () use ($client, $promptAbort, $id): void {
            if ($this->client !== $client || $this->promptAbort !== $promptAbort) {
                return;
            }
            try {
                $client->notify('session/cancel', ['sessionId' => $id]);
            } catch (Throwable $error) {
                $promptAbort->abort('ACP cancellation failed: ' . $error->getMessage());
            }
        });
        return true;
    }

    private function clearCancelTimer(): void
    {
        if ($this->cancelTimer !== null) {
            Loop::get()->cancel($this->cancelTimer);
            $this->cancelTimer = null;
        }
    }

    /** @param list<ImageContent> $images @return array{text: string, stopReason: string, display: array} */
    public function prompt(string $prompt, ExtensionContext $ctx, array $images = []): array
    {
        if ($prompt === '' && $images === []) {
            throw new RuntimeException('Empty Antigravity prompt');
        }
        return $this->withSession($ctx, function () use ($prompt, $ctx, $images): array {
            if ($images !== [] && !$this->supportsImages) {
                throw new RuntimeException('This ACP server does not advertise image prompts');
            }
            $content = $prompt === '' ? [] : [['type' => 'text', 'text' => $prompt]];
            foreach ($images as $image) {
                if (!$image instanceof ImageContent) {
                    throw new RuntimeException('Invalid ACP image attachment');
                }
                $content[] = ['type' => 'image', 'data' => $image->data, 'mimeType' => $image->mimeType];
            }
            $this->prompting = true;
            $model = $this->config('model')['currentValue'] ?? null;
            $thinking = $this->config('thought_level')['currentValue'] ?? null;
            $mode = $this->config('mode')['currentValue'] ?? null;
            // Older pig versions expose only transient cards; retain the old transcript
            // renderer until the host supports durable display-only records.
            $renderer = class_exists(\Pig\CodingAgent\Session\ToolExecutionRecord::class) ? $ctx->toolExecutionRenderer(persist: true) : null;
            $this->transcript = new AcpTranscript($prompt, $model, $thinking, $mode, count($images), $renderer);
            if ($renderer !== null) {
                $ctx->session->sendHookMessage(new CustomMessage(AcpTranscriptRenderer::TYPE, [], details: $this->transcript->promptRecord()), false);
            }
            if (!$this->inlineFooter) {
                $ctx->ui->setStatus('agy', 'Antigravity working' . ($model === null ? '' : ' · ' . $model) . ($thinking === null ? '' : ' · ' . $thinking) . ($mode === null ? '' : ' · ' . $mode));
                $ctx->ui->setStatus('agy-usage', $this->usageLine());
            }
            $this->abort->signal->throwIfAborted();
            $promptAbort = $this->promptAbort = new AbortController();
            $off = null;
            if ($ctx->mode() === 'tui') {
                // The reserved app.interrupt shortcut cannot be overridden by extensions.
                // A temporary raw-input listener is the supported extension hook instead.
                $off = $ctx->ui->onTerminalInput(function (string $data): ?array {
                    $keys = TuiKeybindings::getKeybindings();
                    $interrupt = $keys instanceof \Pig\CodingAgent\Keybindings ? $keys->matches($data, 'app.interrupt') : Keys::matchesName($data, 'escape');
                    if (!$interrupt || !$this->prompting) {
                        return null;
                    }
                    $this->cancel();
                    // A permission dialog also needs its Escape to resolve; do not eat it.
                    return $this->asking || $this->hostBusy || $this->approvalBusy ? null : ['consume' => true];
                });
            }
            try {
                $result = $this->client->request('session/prompt', [
                    'sessionId' => $this->remoteId,
                    // The only content from pig is the person's raw prompt. No pig persona or replayed history.
                    'prompt' => $content,
                ], 600, $promptAbort->signal);
            } finally {
                $off?->__invoke();
                $this->clearCancelTimer();
                $this->promptAbort = null;
            }
            $reason = $result['stopReason'] ?? null;
            if (!is_string($reason) || !in_array($reason, ['end_turn', 'max_tokens', 'max_turn_requests', 'refusal', 'cancelled'], true)) {
                throw new RuntimeException('ACP returned an invalid stop reason');
            }
            return ['text' => $this->transcript->text(), 'stopReason' => $reason, 'display' => $this->transcript->snapshot($reason, $this->usage)];
        });
    }

    /** @return array{ok:bool,message:string} No model prompt is sent when selecting a config option. */
    public function configure(string $category, ExtensionContext $ctx, ?string $requested = null): array
    {
        if (!in_array($category, ['model', 'thought_level', 'mode'], true)) {
            throw new RuntimeException('Unsupported ACP configuration category');
        }
        return $this->withSession($ctx, function () use ($category, $ctx, $requested): array {
            $config = $this->config($category);
            if ($config === null) {
                return ['ok' => false, 'message' => 'ACP does not offer ' . $category . ' selection for this session.'];
            }
            $choices = [];
            foreach ($config['options'] as $option) {
                if (!is_string($option['value'] ?? null) || !is_string($option['name'] ?? null)) {
                    continue;
                }
                $label = $option['name'] . ' [' . $option['value'] . ']' . ($option['value'] === $config['currentValue'] ? ' (current)' : '');
                if ($category === 'mode' && is_string($option['description'] ?? null) && $option['description'] !== '') {
                    $label .= ' — ' . $option['description'];
                }
                $choices[$label] = $option['value'];
            }
            if ($choices === []) {
                return ['ok' => false, 'message' => 'ACP returned no selectable ' . $category . ' values.'];
            }
            if ($requested === null) {
                $selected = $ctx->ui->select('Antigravity ' . $config['name'], array_keys($choices), 60_000);
                if ($selected === null) {
                    return ['ok' => true, 'message' => 'Selection cancelled.'];
                }
                $requested = $choices[$selected] ?? null;
            }
            $value = $requested;
            if ($value === null || !in_array($value, $choices, true)) {
                return ['ok' => false, 'message' => 'Value is not offered by this ACP session.'];
            }
            $config = $this->applyConfig($category, $value);
            foreach ($config['options'] as $option) {
                if (($option['value'] ?? null) === $value && is_string($option['name'] ?? null)) {
                    return ['ok' => true, 'message' => 'Antigravity ' . $config['name'] . ': ' . $option['name'] . ' [' . $value . ']'];
                }
            }
            throw new RuntimeException('Selected ACP value has no display name');
        });
    }

    private function applyConfig(string $category, string $value): array
    {
        $this->configOptions = AcpSessionConfig::set($this->client, $this->remoteId, $this->configOptions, $category, $value, $this->abort->signal);
        return $this->config($category) ?? throw new RuntimeException('ACP did not return the selected configuration');
    }

    private function config(string $category): ?array
    {
        return AcpSessionConfig::find($this->configOptions, $category);
    }

    /** Share lifecycle, authorization and shutdown between prompts and session configuration. */
    private function withSession(ExtensionContext $ctx, Closure $run): mixed
    {
        if (!$ctx->hasUi || $ctx->session === null || !$ctx->isProjectTrusted() || !$ctx->isIdle() || $ctx->isIncognito()) {
            throw new RuntimeException('Antigravity requires an idle, trusted interactive pig session (not incognito)');
        }
        if ($this->active !== null) {
            throw new RuntimeException('An Antigravity turn is already running');
        }
        if ($this->owner !== null && $this->owner !== $ctx->session) {
            throw new RuntimeException('Different pig session; close the ACP conversation first');
        }
        $this->owner = $ctx->session;
        $this->active = $ctx;
        $controller = $this->abort = new AbortController();
        $listener = $ctx->signal?->onAbort(fn (string $reason) => $this->cancel($reason));
        $this->transcript = null;
        $this->hostApproval = null;
        try {
            $ctx->signal?->throwIfAborted();
            if ($this->client === null) {
                $binding = AcpBinding::load($ctx);
                $rules = AcpProjectContext::rules($ctx);
                $tools = array_column($this->catalog(), 'name');
                $loadout = $ctx->session->loadout();
                $root = ToolSet::operations() === null && $loadout !== null ? realpath($ctx->session->cwd()) : false;
                $this->grantRoot = is_string($root) && $root !== DIRECTORY_SEPARATOR ? $root : null;
                // An extension can replace a built-in under the same name; its semantics are
                // not implied by that name, so it does not receive the project-wide grant.
                $grantable = $this->grantRoot === null ? [] : array_values(array_intersect(self::READ_TOOLS, array_diff($tools, $loadout->customToolNames())));
                $label = $this->grantRoot === null ? 'Start with per-call review' : 'Allow project reads for this session';
                $scope = $this->grantRoot === null ? 'No local project scope available; host calls require review.' : 'Grant built-in project reads inside: ' . $this->grantRoot . ' (' . ($grantable === [] ? 'none' : implode(', ', $grantable)) . ').';
                $nativeMode = $binding === null ? 'Default native mode: auto, which may approve routine actions.' : 'Resume the saved native mode supplied by Antigravity.';
                $message = 'This pig session belongs to Antigravity once the ACP conversation is created; use /new for ordinary pig. Antigravity uses its own native permissions in a temporary workspace. ' . $nativeMode . ' Native actions do not pass pig hooks. ' . $scope . ' Pig permission hooks still apply; ACP permission requests remain interactive.';
                if ($rules['files'] !== [] || $rules['references'] !== []) {
                    $message .= ' Append project rules via official ACP: ' . implode(', ', [...$rules['files'], ...$rules['references']]) . ' (bounded project context, no pig system prompt).';
                }
                if (in_array('read_skill', $tools, true)) {
                    $message .= ' Pig skills are listed by name; reading one requires approval.';
                }
                if (in_array('codemode', $tools, true)) {
                    $message .= ' Codemode is explicitly enabled. Each script requires approval; it may call other pig tools and is not covered by the read grant.';
                }
                $heading = $binding === null ? 'Start Antigravity ACP?' : 'Resume Antigravity ACP?';
                if ($binding !== null) {
                    $message .= ' Restore the saved official conversation without replaying pig history; its server mode is retained.';
                }
                if ($ctx->ui->select($heading . "\n" . $message, ['Reject', $label], 60_000, 'permission') !== $label) {
                    throw new RuntimeException('Antigravity session not approved');
                }
                $this->grantedReads = $grantable;
                $controller->signal->throwIfAborted();
                $this->start($ctx, $binding, $rules['text']);
            }
            return $run();
        } catch (Throwable $error) {
            try {
                $this->close();
            } catch (Throwable $cleanup) {
                throw new RuntimeException($error->getMessage() . ' (ACP cleanup failed: ' . $cleanup->getMessage() . ')', 0, $error);
            }
            throw $error;
        } finally {
            if ($listener !== null) {
                $ctx->signal?->removeListener($listener);
            }
            $this->active = null;
            $this->abort = null;
            $this->hostApproval = null;
            $this->prompting = false;
            $this->cancelRequested = false;
            $this->promptAbort = null;
            $this->clearCancelTimer();
            $this->transcript?->finishPending();
            $renderProblems = $this->transcript?->renderProblems() ?? [];
            $this->transcript = null;
            $ctx->ui->setStatus('agy', null);
            if ($this->client === null) {
                $ctx->ui->setStatus('agy-usage', null);
            }
            $ctx->ui->setWidget('agy-response', null);
            $this->liveView = null;
            $this->liveTui = null;
            foreach ($renderProblems as $problem) {
                $ctx->ui->notify('Tool display failed: ' . $problem, 'warning');
            }
        }
    }

    private function start(ExtensionContext $ctx, ?array $binding, string $rules): void
    {
        $workspaceName = $binding['workspace'] ?? 'pig-agy-session-' . bin2hex(random_bytes(8));
        $workspace = $this->workspace = AcpBinding::workspace($workspaceName);
        $bridge = new ToolBridge($this->catalog(...), $this->execute(...), self::HOST_TOOLS);
        $this->server = new BridgeServer($bridge);
        $this->server->start();
        $this->client = ($this->connect)($workspace, $this->update(...), $this->permission(...));
        $signal = $this->abort?->signal;
        $init = $this->client->initialize($signal);
        $caps = $init['agentCapabilities'] ?? [];
        if (($caps['mcpCapabilities']['http'] ?? false) !== true) {
            throw new RuntimeException('ACP does not support HTTP MCP');
        }
        $this->canClose = isset($caps['sessionCapabilities']['close']);
        $this->supportsImages = ($caps['promptCapabilities']['image'] ?? false) === true;
        $append = AcpProjectContext::appendParams($caps, $rules);
        if ($rules !== '' && $append === []) {
            $ctx->ui->notify('ACP does not advertise system-context append; project rules remain available via pig read.', 'warning');
        }
        $params = ['cwd' => $workspace, 'mcpServers' => [$this->server->descriptor()], ...$append];
        if ($binding !== null) {
            if (!isset($caps['sessionCapabilities']['resume'])) {
                throw new RuntimeException('ACP cannot resume the saved conversation; use /agy close to forget it');
            }
            $session = $this->client->request('session/resume', ['sessionId' => $binding['sessionId'], ...$params], signal: $signal);
            if (isset($session['sessionId']) && $session['sessionId'] !== $binding['sessionId']) {
                throw new RuntimeException('ACP resumed a different conversation');
            }
            $this->remoteId = $binding['sessionId'];
            $this->configOptions = is_array($session['configOptions'] ?? null) ? $session['configOptions'] : [];
            $ctx->ui->notify('Antigravity conversation resumed.');
            return;
        }
        $session = $this->client->request('session/new', $params, signal: $signal);
        $id = $session['sessionId'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new RuntimeException('ACP session/new returned no session ID');
        }
        $this->remoteId = $id;
        $this->configOptions = is_array($session['configOptions'] ?? null) ? $session['configOptions'] : [];
        // Use only the mode the official server advertises. Never synthesize permission replies.
        $mode = $this->config('mode');
        if ($mode !== null && in_array(self::DEFAULT_ACP_MODE, array_column($mode['options'], 'value'), true)) {
            $this->applyConfig('mode', self::DEFAULT_ACP_MODE);
        } else {
            $this->active?->ui->notify('ACP does not offer auto mode; retaining the server mode' . ($mode === null ? '.' : ': ' . $mode['currentValue']), 'warning');
        }
        AcpBinding::save($ctx, $id, $workspaceName);
    }

    /** Do not advertise tools between turns or while a normal pig turn owns the session. */
    private function catalog(): array
    {
        $ctx = $this->active;
        if ($ctx === null || !$ctx->isIdle() || !$ctx->isProjectTrusted() || $this->abort?->signal->aborted()) {
            return [];
        }
        $catalog = [];
        $codemodeOptIn = ($ctx->session->settings()?->toolExposure()['codemode'] ?? null) === 'direct';
        foreach ($ctx->session->allTools() as $tool) {
            if (!$tool['active'] || $tool['exposure'] !== 'direct' || !in_array($tool['name'], self::HOST_TOOLS, true)) {
                continue;
            }
            if ($tool['name'] === 'codemode') {
                // Respect the existing model-only default. A wildcard exposure is not consent
                // to export a script runner; require an exact user/project setting.
                if (!$codemodeOptIn) {
                    continue;
                }
                // Require the actual active declaration and use its schema. Keep the registered
                // compact intro and discovery helpers, not the prepared full nested-tool list.
                $prepared = null;
                foreach ($ctx->session->agent->tools() as $activeTool) {
                    if ($activeTool->definition()->name === 'codemode') {
                        $prepared = $activeTool->definition();
                        break;
                    }
                }
                if ($prepared === null) {
                    continue;
                }
                $tool['description'] .= "\nScripts require approval and run through pig's existing codemode sandbox and tool hooks.";
                $tool['parameters'] = $prepared->parameters;
            }
            $catalog[] = $tool;
        }
        if (in_array('read', array_column($catalog, 'name'), true)) {
            $skillTool = AcpProjectContext::skillTool($ctx);
            if ($skillTool !== null) {
                $catalog[] = $skillTool;
            }
        }
        // The standard MCP catalog can carry the actual PHP signatures of common read tools.
        // A model need not spend a separate script discovering a signature it already has.
        $codemodeIndex = array_search('codemode', array_column($catalog, 'name'), true);
        if ($codemodeIndex === false) {
            return $catalog;
        }
        $signatures = [];
        foreach ($catalog as $tool) {
            if (in_array($tool['name'], self::READ_TOOLS, true)) {
                $signatures[] = Declarations::signature(['name' => $tool['name'], 'inputSchema' => $tool['parameters']]);
            }
        }
        $catalog[$codemodeIndex]['description'] .= "\nUse direct read for one ordinary read; batch related calls into one script. Discover other tools only when needed.";
        if ($signatures !== []) {
            $catalog[$codemodeIndex]['description'] .= "\nAvailable project read signatures:\n" . implode("\n", $signatures);
        }
        return $catalog;
    }

    private function execute(string $name, array $args): AgentToolResult
    {
        $ctx = $this->active;
        $signal = $this->abort?->signal;
        if (!$this->prompting || $ctx === null || $signal === null || $this->hostBusy || $this->approvalBusy || !in_array($name, array_column($this->catalog(), 'name'), true)) {
            throw new RuntimeException('Pig tool is not allowed for this ACP turn');
        }
        $record = $this->transcript ?? throw new RuntimeException('No active ACP display record');
        $id = $record->hostStart($name, $args);
        $started = hrtime(true);
        $this->hostBusy = true;
        try {
            $this->refreshPreview();
            $approved = $this->consumeHostApproval($name, $args) || $this->inGrantedScope($ctx, $name, $args);
            if (!$approved) {
                $display = json_encode((object) $args, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                // Never approve a truncated script or argument list.
                if (strlen($display) > 16_384 || !$this->ask($ctx, 'Antigravity requests pig tool: ' . $name, $display)) {
                    throw new RuntimeException('Pig tool permission denied');
                }
            }
            $signal->throwIfAborted();
            if ($this->active !== $ctx || !in_array($name, array_column($this->catalog(), 'name'), true)) {
                throw new RuntimeException('Pig tool was disabled during confirmation');
            }
            // The original session's hooked execution path also validates arguments and permissions.
            $record->hostRunning($id);
            $this->refreshPreview();
            $onUpdate = function (AgentToolResult $partial) use ($record, $id): void {
                $record->hostProgress($id, $partial);
                $this->refreshPreview();
            };
            $result = $name === 'read_skill'
                ? AcpProjectContext::readSkill($ctx, $args['name'], $signal, $onUpdate)
                : $ctx->session->executeTool($name, $args, $signal, $onUpdate);
            $record->hostFinished($id, $result, (int) round((hrtime(true) - $started) / 1e6));
            return $result;
        } catch (Throwable $error) {
            $record->hostFailed($id, $error, (int) round((hrtime(true) - $started) / 1e6));
            throw $error;
        } finally {
            $this->hostBusy = false;
            $this->refreshPreview();
        }
    }

    /** One-time ACP approval is a receipt for exactly one matching host invocation. */
    private function consumeHostApproval(string $name, array $args): bool
    {
        $receipt = $this->hostApproval;
        $this->hostApproval = null;
        if ($receipt === null || $receipt['name'] !== $name) {
            return false;
        }
        $expected = $receipt['args'];
        ksort($expected);
        ksort($args);
        return $expected === $args;
    }

    private function inGrantedScope(ExtensionContext $ctx, string $name, array $args): bool
    {
        $root = $this->grantRoot;
        $loadout = $ctx->session->loadout();
        if ($root === null || $loadout === null || in_array($name, $loadout->customToolNames(), true) || !in_array($name, $this->grantedReads, true) || ToolSet::operations() !== null || realpath($ctx->session->cwd()) !== $root) {
            return false;
        }
        $path = $args['path'] ?? ($name === 'read' ? null : '.');
        if (!is_string($path) || $path === '' || str_contains($path, "\0")) {
            return false;
        }
        $resolved = realpath($name === 'read' ? Paths::resolveForRead($path, $ctx->session->cwd()) : Paths::resolve($path, $ctx->session->cwd()));
        return is_string($resolved) && ($resolved === $root || str_starts_with($resolved, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR));
    }

    private function permission(array $params): ?string
    {
        // Receipts never survive another permission decision.
        $this->hostApproval = null;
        $ctx = $this->active;
        if (!$this->prompting || $ctx === null || $this->hostBusy || $this->approvalBusy || !$ctx->isIdle() || $this->remoteId === null || ($params['sessionId'] ?? null) !== $this->remoteId || $this->abort?->signal->aborted()) {
            return null;
        }
        $call = $params['toolCall'] ?? null;
        if (!is_array($call) || !is_string($call['title'] ?? null) || !is_array($params['options'] ?? null)) {
            return null;
        }
        $allow = null;
        $reject = null;
        foreach ($params['options'] as $option) {
            if (is_string($option['optionId'] ?? null)) {
                if (($option['kind'] ?? null) === 'allow_once') {
                    $allow = $option['optionId'];
                } elseif (($option['kind'] ?? null) === 'reject_once') {
                    $reject = $option['optionId'];
                }
            }
        }
        if ($allow === null) {
            return $reject;
        }
        // Ask for the exact operation, not only the model-supplied title. Incomplete or huge
        // operation details cannot be reviewed safely and are denied.
        if (!array_key_exists('rawInput', $call) || $call['rawInput'] === null) {
            return $reject;
        }
        $details = json_encode(['title' => $call['title'], 'kind' => $call['kind'] ?? '-', 'input' => $call['rawInput']], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($details) > 16_384) {
            return $reject;
        }
        $this->approvalBusy = true;
        try {
            if (!$this->ask($ctx, 'Antigravity tool permission (once)', $details)) {
                $this->transcript?->permissionRejected($call);
                $this->refreshPreview();
                return $reject;
            }
            if ($this->active !== $ctx || $this->abort?->signal->aborted()) {
                return null;
            }
            // On agy, rawInput includes a display-only toolSummary. An exact, recognized
            // MCP call approved here need not open a duplicate host dialog. Native calls
            // and unfamiliar payloads never create a host receipt.
            if (($call['kind'] ?? null) === 'other' && is_array($call['rawInput'])) {
                foreach (array_column($this->catalog(), 'name') as $name) {
                    $canonical = 'mcp_pig-tools_' . $name;
                    if (in_array($call['title'], [$canonical, 'Run ' . $canonical], true)) {
                        $args = $call['rawInput'];
                        unset($args['toolSummary']);
                        $this->hostApproval = ['name' => $name, 'args' => $args];
                        break;
                    }
                }
            }
            return $allow;
        } finally {
            $this->approvalBusy = false;
        }
    }

    private function ask(ExtensionContext $ctx, string $title, string $details): bool
    {
        // A confirm() dialog puts Yes first. Here Enter alone must not grant an external action.
        $this->asking = true;
        try {
            return $ctx->ui->select($title . "\n" . $details, ['Reject', 'Allow once'], 60_000, 'permission') === 'Allow once';
        } finally {
            $this->asking = false;
        }
    }

    private function update(array $params): void
    {
        if ($this->remoteId === null || ($params['sessionId'] ?? null) !== $this->remoteId) {
            return;
        }
        $update = $params['update'] ?? [];
        if (($update['sessionUpdate'] ?? null) === 'config_option_update' && is_array($update['configOptions'] ?? null)) {
            $this->configOptions = $update['configOptions'];
            return;
        }
        if (($update['sessionUpdate'] ?? null) === 'usage_update') {
            // This is the server's reported session state, not estimated pig model usage.
            $this->usage = AcpContextUsage::fromUpdate($update);
            if ($this->inlineFooter) {
                $this->refreshPreview();
            } else {
                $this->active?->ui->setStatus('agy-usage', $this->usageLine());
            }
            return;
        }
        if ($this->prompting && $this->transcript?->update($update)) {
            $this->refreshPreview();
        }
    }

    private function refreshPreview(): void
    {
        $ctx = $this->active;
        if ($ctx === null || !$this->prompting || $this->transcript === null) {
            return;
        }
        if ($ctx->mode() !== 'tui') {
            $ctx->ui->setWidget('agy-response', $this->transcript->previewLines());
            return;
        }
        $snapshot = $this->transcript->liveSnapshot();
        $expanded = $ctx->ui->getToolsExpanded();
        $hideThinking = $ctx->session?->settings()?->hideThinking() ?? false;
        if ($this->liveView === null) {
            $view = $this->liveView = new AcpLiveView($this->cardFactory);
            $view->update($snapshot, $expanded, $hideThinking);
            $ctx->ui->setWidget('agy-response', function (TUI $tui, Theme $theme) use ($view): AcpLiveView {
                $this->liveTui = $tui;
                return $view;
            });
        } else {
            $this->liveView->update($snapshot, $expanded, $hideThinking);
            $this->liveTui?->requestRender();
        }
    }

    /** Explicit close forgets the binding; lifecycle close only disconnects the live process. */
    public function forget(ExtensionContext $ctx): void
    {
        try {
            $this->close();
        } finally {
            AcpBinding::forget($ctx);
        }
    }

    public function close(): void
    {
        $client = $this->client;
        $id = $this->remoteId;
        $cancel = $this->active !== null && !$this->cancelRequested;
        $this->abort?->abort('Antigravity session closed');
        $this->promptAbort?->abort('Antigravity session closed');
        $this->clearCancelTimer();
        $this->client = null;
        $this->remoteId = null;
        $this->owner = null;
        $this->configOptions = [];
        $this->usage = null;
        $this->prompting = false;
        $this->grantRoot = null;
        $this->grantedReads = [];
        $this->hostApproval = null;
        $this->server?->stop();
        $this->server = null;
        try {
            if ($client !== null) {
                if ($id !== null && $cancel) {
                    $client->notify('session/cancel', ['sessionId' => $id]);
                } elseif ($id !== null && $this->canClose) {
                    $client->request('session/close', ['sessionId' => $id], 5);
                }
            }
        } finally {
            $this->canClose = false;
            $this->supportsImages = false;
            try {
                $client?->close();
            } finally {
                if ($this->workspace !== null && is_dir($this->workspace) && scandir($this->workspace) === ['.', '..']) {
                    rmdir($this->workspace);
                }
                $this->workspace = null;
            }
        }
    }
}
