<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\Agent\AgentToolResult;
use Pig\Ai\ImageContent;
use Pig\Async\AbortController;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Theme\Theme;
use Pig\CodingAgent\Tools\Paths;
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
    /** The base host tools; search is chosen per session (pig-fff first, built-ins as fallback). */
    private const array HOST_BASE = ['edit', 'write', 'bash', 'codemode', 'read_skill'];
    private const array BUILTIN_READ_TOOLS = ['read', 'find', 'grep'];
    /** Automatic compaction when the Agent reports this much of its context window used. */
    private const float COMPACT_AT = 0.8;
    private ?string $owner = null;
    private ?ExtensionContext $active = null;
    private ?AbortController $abort = null;
    private ?AbortController $promptAbort = null;
    private ?string $cancelTimer = null;
    private bool $cancelRequested = false;
    private bool $asking = false;
    private ?AcpClient $client = null;
    private ?BridgeServer $server = null;
    private ?AgentSession $hostSession = null;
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
    /** @var array<string, true> tools the person explicitly allowed for this conversation */
    private array $alwaysGranted = [];
    /** @var array{name:string,args:array}|null Explicit ACP one-time approval, consumed by the next host request. */
    private ?array $hostApproval = null;
    private bool $skipPermissions = false;
    private bool $skipHostReview = false;
    private bool $skipStartupApproval = false;
    /** Seconds this turn may run; from `agy.promptTimeout`, read once the session is known. */
    private float $promptTimeout = AcpCommand::DEFAULT_PROMPT_TIMEOUT;
    /** @var list<string>|null the host session's active tools before the bridge widened them */
    private ?array $previousActiveTools = null;
    /** @var array<string,string>|null the person's toolExposure overrides before codemode was exposed */
    private ?array $previousExposure = null;
    /** The session whose loadout was widened, kept until the connection closes. */
    private ?AgentSession $hostLoadoutSession = null;
    /** @var array<string, string> advertised ACP slash commands, lower name => name */
    private array $availableCommands = [];
    private bool $compacting = false;
    private bool $autoCompactArmed = true;

    /**
     * @param Closure(string, Closure, Closure, bool): AcpClient $connect
     * @param Closure(ExtensionContext): void|null $onConversation
     * @param bool|null $skipPermissions override the person's `agy.skipPermissions`, for tests
     * @param bool|null $skipHostReview override the person's `agy.skipHostReview`, for tests
     * @param bool|null $skipStartupApproval override the person's `agy.skipStartupApproval`, for tests
     */
    public function __construct(
        private readonly Closure $connect,
        private readonly ExtensionApi $pig,
        private readonly ?Closure $onConversation = null,
        private readonly ?bool $skipPermissionsOverride = null,
        private readonly ?bool $skipHostReviewOverride = null,
        private readonly ?bool $skipStartupApprovalOverride = null,
        /** Seconds a turn may run, or null to read `agy.promptTimeout` from the person's settings. */
        private readonly ?float $promptTimeoutOverride = null,
    )
    {
    }

    public function isBusy(): bool
    {
        return $this->active !== null;
    }

    /** A connection is being created or configured, before any prompt turn has started. */
    public function isStarting(): bool
    {
        return $this->active !== null && !$this->prompting;
    }

    public function usageLine(): ?string
    {
        return $this->usage?->line();
    }

    /** The named form, for `/agy usage`. */
    public function contextUsageLine(): ?string
    {
        return $this->usage?->label();
    }

    public function modelLabel(): string
    {
        $model = $this->config('model')['currentValue'] ?? null;
        $thinking = $this->config('thought_level')['currentValue'] ?? null;
        $mode = $this->config('mode')['currentValue'] ?? null;
        // The footer's own shape for any model: `provider/id • level`.
        return $model === null ? 'agy' : 'agy/' . $model . ($thinking === null ? '' : ' • ' . $thinking) . ($mode === null ? '' : ' · ' . $mode);
    }

    /** The model the official conversation last reported, for the picker's current row. */
    private function currentModelId(): ?string
    {
        $model = $this->config('model')['currentValue'] ?? null;
        return is_string($model) ? $model : null;
    }

    /** The catalogue row is the base model; effort is a separate live ACP field. */
    public function currentModelRow(): ?string
    {
        return $this->currentModelId();
    }

    public function currentThinkingLevel(): ?string
    {
        return $this->config('thought_level')['currentValue'] ?? null;
    }

    /** @return list<string> only values the live ACP session actually advertises */
    public function thinkingLevels(): array
    {
        $config = $this->config('thought_level');
        if ($config === null) {
            return [];
        }
        $levels = [];
        foreach ($config['options'] as $option) {
            if (is_array($option) && is_string($option['value'] ?? null) && $option['value'] !== '' && is_string($option['name'] ?? null)) {
                $levels[] = $option['value'];
            }
        }
        return array_values(array_unique($levels));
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
        $renderer = $ctx->toolExecutionRenderer(persist: true) ?? throw new RuntimeException('Native ACP display needs the current session renderer.');
        $answer = $this->withSession($ctx, function () use ($prompt, $ctx, $images, $renderer): array {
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
            $this->transcript = new AcpTranscript($prompt, $model, $thinking, $renderer, $mode, count($images));
            $this->pig->sendMessage(['customType' => AcpTranscriptRenderer::TYPE, 'content' => [], 'display' => true, 'details' => $this->transcript->promptRecord()], ['triggerTurn' => false]);
            // Show that the model is in flight before its first streamed chunk arrives.
            $this->refreshPreview();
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
                    return $this->asking ? null : ['consume' => true];
                });
            }
            try {
                $result = $this->client->request('session/prompt', [
                    'sessionId' => $this->remoteId,
                    // The only content from pig is the person's raw prompt. No pig persona or replayed history.
                    'prompt' => $content,
                ], $this->promptTimeout, $promptAbort->signal);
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

        // pig names a session after its first prompt with a model call, and an ACP turn never
        // reaches that path. The person's own words name it once a turn has actually run.
        if ($this->owner !== $ctx->sessionManager?->getSessionId()) {
            throw new RuntimeException('The pig session changed during the ACP turn');
        }
        if ($this->pig->getSessionName() === null && !str_starts_with(ltrim($prompt), '/')) {
            $name = trim((string) preg_replace('/\s+/u', ' ', $prompt));

            if ($name !== '') {
                $this->pig->setSessionName(mb_substr($name, 0, 40, 'UTF-8'));
            }
        }
        if (!$this->compacting) {
            $this->maybeAutoCompact($ctx);
        }

        return $answer;
    }

    /**
     * Ask the official Agent to compact through its own advertised slash command. ACP has no
     * client-triggered compaction RPC, so nothing is sent when the command was not advertised.
     *
     * @return array{ok:bool,message:string}
     */
    public function compact(ExtensionContext $ctx): array
    {
        if ($this->client === null || $this->remoteId === null) {
            return ['ok' => false, 'message' => 'Start or resume Antigravity before compacting.'];
        }
        if ($this->isBusy()) {
            return ['ok' => false, 'message' => 'Wait for Antigravity to finish starting or its current turn before compacting.'];
        }
        $command = $this->compactCommand();
        if ($command === null) {
            return ['ok' => false, 'message' => 'The official Agent did not advertise a compact command; nothing was sent.'];
        }
        $this->compacting = true;
        try {
            $answer = $this->prompt('/' . $command, $ctx);
        } catch (Throwable $error) {
            return ['ok' => false, 'message' => 'Antigravity compaction failed: ' . $error->getMessage()];
        } finally {
            $this->compacting = false;
        }
        return ($answer['stopReason'] ?? null) === 'end_turn'
            ? ['ok' => true, 'message' => 'Antigravity compaction requested.']
            : ['ok' => false, 'message' => 'Antigravity did not finish compaction: ' . ($answer['stopReason'] ?? 'unknown')];
    }

    /** The advertised command that asks the Agent to compact its own context. */
    private function compactCommand(): ?string
    {
        foreach ($this->availableCommands as $lower => $name) {
            if ($lower === 'compact' || str_ends_with($lower, 'compact')) {
                return $name;
            }
        }
        return null;
    }

    /** Ask the Agent to compact when it reports at least 80% of its context window in use. */
    private function maybeAutoCompact(ExtensionContext $ctx): void
    {
        if (!$this->autoCompactArmed || $this->usage === null) {
            return;
        }
        if ($this->usage->ratio() < self::COMPACT_AT) {
            $this->autoCompactArmed = true;
            return;
        }
        if (!AcpCommand::autoCompact($ctx->cwd)) {
            return;
        }
        $this->autoCompactArmed = false;
        $command = $this->compactCommand();
        if ($command === null) {
            return;
        }
        $ratio = number_format($this->usage->ratio() * 100, 1);
        try {
            $this->compacting = true;
            $answer = $this->prompt('/' . $command, $ctx);
            $ctx->ui->notify(
                ($answer['stopReason'] ?? null) === 'end_turn'
                    ? 'Antigravity context reached ' . $ratio . '%; compaction requested.'
                    : 'Antigravity context reached ' . $ratio . '%; compaction ended with ' . ($answer['stopReason'] ?? 'unknown') . '.',
                ($answer['stopReason'] ?? null) === 'end_turn' ? 'info' : 'warning',
            );
        } catch (Throwable $error) {
            $ctx->ui->notify('Antigravity auto-compaction failed: ' . $error->getMessage(), 'warning');
        } finally {
            $this->compacting = false;
        }
    }

    /** @return array{ok:bool,message:string} No model prompt is sent when selecting a config option. */
    public function configure(string $category, ExtensionContext $ctx, ?string $requested = null): array
    {
        if (!in_array($category, ['model', 'thought_level', 'mode'], true)) {
            throw new RuntimeException('Unsupported ACP configuration category');
        }
        if ($category === 'mode') {
            return ['ok' => false, 'message' => 'Native mode is controlled by the official Agent; this integration does not change its permission mode.'];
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
                $selected = $ctx->ui->select('Antigravity ' . $config['name'], array_keys($choices), ['timeout' => 60_000]);
                if ($selected === null) {
                    return ['ok' => true, 'message' => 'Selection cancelled.'];
                }
                $requested = $choices[$selected] ?? null;
            }
            $value = $requested;
            // `agy models` lists one id per model and effort (`gemini-4-neon-high`), while the
            // ACP session offers the model and the effort as two options. A picker row built
            // from the CLI catalogue therefore names both; split it before deciding it is
            // not offered.
            $effort = null;
            if ($category === 'model' && $value !== null && !in_array($value, $choices, true)) {
                [$base, $level] = AcpModels::splitEffort($value) ?? [null, null];
                if ($base !== null && in_array($base, $choices, true)) {
                    $value = $base;
                    $effort = $level;
                }
            }
            if ($value === null || !in_array($value, $choices, true)) {
                return ['ok' => false, 'message' => 'Value is not offered by this ACP session.'];
            }
            $config = $this->applyConfig($category, $value);
            $message = '';
            foreach ($config['options'] as $option) {
                if (($option['value'] ?? null) === $value && is_string($option['name'] ?? null)) {
                    $message = 'Antigravity ' . $config['name'] . ': ' . $option['name'] . ' [' . $value . ']';
                    break;
                }
            }
            if ($message === '') {
                throw new RuntimeException('Selected ACP value has no display name');
            }
            // After a model change the server sends that model's own effort options.
            if ($effort !== null && ($thinking = $this->config('thought_level')) !== null
                && in_array($effort, array_column($thinking['options'], 'value'), true)
                && $thinking['currentValue'] !== $effort) {
                $this->applyConfig('thought_level', $effort);
                $message .= ' · thinking ' . $effort;
            }
            return ['ok' => true, 'message' => $message];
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
        if (!$ctx->hasUi || $ctx->sessionManager === null || !$ctx->isProjectTrusted() || !$ctx->isIdle() || $this->pig->isIncognito()) {
            throw new RuntimeException('Antigravity requires an idle, trusted interactive pig session with storage (not incognito)');
        }
        if ($this->active !== null) {
            throw new RuntimeException($this->prompting ? 'An Antigravity turn is already running' : 'Antigravity is still creating its session');
        }
        if ($this->owner !== null && $this->owner !== $ctx->sessionManager->getSessionId()) {
            throw new RuntimeException('Different pig session; close the ACP conversation first');
        }
        // A connection that died between turns is not a new user request to retry.
        // Dispose it before this explicitly requested operation resumes the saved binding.
        if ($this->client?->isClosed()) {
            $this->close();
        }
        $this->owner = $ctx->sessionManager->getSessionId();
        $this->active = $ctx;
        $this->hostSession = HostAccess::session($ctx) ?? throw new RuntimeException('The host bridge needs the pig session this turn runs in');
        $controller = $this->abort = new AbortController();
        $listener = $ctx->signal?->onAbort(fn (string $reason) => $this->cancel($reason));
        $this->transcript = null;
        $this->hostApproval = null;
        try {
            $ctx->signal?->throwIfAborted();
            if ($this->client === null) {
                // The person's own settings only. Read afresh for each new or resumed connection.
                $this->skipPermissions = $this->skipPermissionsOverride ?? AcpCommand::skipPermissions($ctx->cwd);
                $this->skipHostReview = $this->skipHostReviewOverride ?? AcpCommand::skipHostReview($ctx->cwd);
                $this->skipStartupApproval = $this->skipStartupApprovalOverride ?? AcpCommand::skipStartupApproval($ctx->cwd);
                $this->promptTimeout = $this->promptTimeoutOverride ?? AcpCommand::promptTimeout($ctx->cwd);
                $binding = AcpBinding::load($ctx);
                // A grant belongs to one conversation, never to a later session/new or resume.
                $this->alwaysGranted = [];
                $this->prepareHostTools();
                $tools = array_column($this->catalog(), 'name');
                $loadout = $this->hostSession->loadout();
                $root = ToolSet::operations() === null && $loadout !== null ? realpath($this->hostSession->cwd()) : false;
                $this->grantRoot = is_string($root) && $root !== DIRECTORY_SEPARATOR ? $root : null;
                // An extension can replace a built-in under the same name; its semantics are
                // not implied by that name, so that name does not receive the project-wide grant.
                // pig-fff's own fffind/ffgrep are read tools and keep the grant.
                $custom = $loadout?->customToolNames() ?? [];
                $grantable = $this->grantRoot === null ? [] : array_values(array_filter(
                    $this->readTools(),
                    static fn (string $name): bool => in_array($name, $tools, true)
                        && (!in_array($name, self::BUILTIN_READ_TOOLS, true) || !in_array($name, $custom, true)),
                ));
                $label = $this->grantRoot === null ? 'Start with per-call review' : 'Allow project reads for this session';
                $scope = $this->grantRoot === null ? 'No local project scope available; host calls require review.' : 'Grant project reads inside: ' . $this->grantRoot . ' (' . ($grantable === [] ? 'none' : implode(', ', $grantable)) . ').';
                $nativeMode = $binding === null ? 'Default native mode: auto, which may approve routine actions.' : 'Resume the saved native mode supplied by Antigravity.';
                $heading = $binding === null ? 'Start Antigravity ACP?' : 'Resume Antigravity ACP?';
                $message = 'This pig session belongs to Antigravity once the ACP conversation is created; use /new for ordinary pig. Antigravity uses its own native permissions in a temporary workspace. ' . $nativeMode . ' Native actions do not pass pig hooks. ' . $scope . ' Pig permission hooks still apply; ACP permission requests remain interactive.';
                if (in_array('read', $tools, true)) {
                    $message .= ' Project rules are not copied; read them through the host read tool when project conventions matter.';
                }
                if (in_array('read_skill', $tools, true)) {
                    $message .= ' Pig skills are listed by name; reading one requires approval.';
                }
                if (in_array('codemode', $tools, true)) {
                    $message .= ' Codemode is available by default. Each script requires approval, runs in pig\'s sandbox and may call other pig tools; it is not covered by the read grant.';
                }
                if ($binding !== null) {
                    $message .= ' Restore the saved official conversation without replaying pig history; its server mode is retained.';
                }
                if (!$this->approveStartup($ctx, $heading, $message, $label)) {
                    throw new RuntimeException('Antigravity session not approved');
                }
                $this->grantedReads = $grantable;
                $controller->signal->throwIfAborted();
                $this->start($ctx, $binding);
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
            $this->hostSession = null;
            $this->hostApproval = null;
            $this->prompting = false;
            $this->cancelRequested = false;
            $this->promptAbort = null;
            $this->clearCancelTimer();
            $this->transcript?->finishPending();
            $renderProblems = $this->transcript?->renderProblems() ?? [];
            $this->transcript = null;
            $ctx->ui->setWidget('agy-response', null);
            $this->liveView = null;
            $this->liveTui = null;
            foreach ($renderProblems as $problem) {
                $ctx->ui->notify('Tool display failed: ' . $problem, 'warning');
            }
        }
    }

    private function start(ExtensionContext $ctx, ?array $binding): void
    {
        $workspaceName = $binding['workspace'] ?? 'pig-agy-session-' . bin2hex(random_bytes(8));
        $workspace = $this->workspace = AcpBinding::workspace($workspaceName);
        $bridge = new ToolBridge($this->catalog(...), $this->execute(...), $this->hostTools(), $this->hostSession?->cwd());
        $this->server = new BridgeServer($bridge);
        $this->server->start();
        $this->client = ($this->connect)($workspace, $this->update(...), $this->permission(...), $this->skipPermissions);
        $signal = $this->abort?->signal;
        $init = $this->client->initialize($signal);
        $caps = $init['agentCapabilities'] ?? [];
        if (($caps['mcpCapabilities']['http'] ?? false) !== true) {
            throw new RuntimeException('ACP does not support HTTP MCP');
        }
        $this->canClose = isset($caps['sessionCapabilities']['close']);
        $this->supportsImages = ($caps['promptCapabilities']['image'] ?? false) === true;
        // No static project-context append: the Agent reads pig's project files on demand through
        // the host tools, and only the person's raw prompt travels in session/prompt.
        $params = ['cwd' => $workspace, 'mcpServers' => [$this->server->descriptor()]];
        if ($binding !== null) {
            if (!isset($caps['sessionCapabilities']['resume'])) {
                throw new RuntimeException('ACP cannot resume the saved conversation; use /agy close to forget it');
            }
            $session = $this->client->request('session/resume', ['sessionId' => $binding['sessionId'], ...$params], signal: $signal);
            if (isset($session['sessionId']) && $session['sessionId'] !== $binding['sessionId']) {
                throw new RuntimeException('ACP resumed a different conversation');
            }
            $signal?->throwIfAborted();
            $this->remoteId = $binding['sessionId'];
            $this->onConversation?->__invoke($ctx);
            $this->configOptions = is_array($session['configOptions'] ?? null) ? $session['configOptions'] : [];
            return;
        }
        $session = $this->client->request('session/new', $params, signal: $signal);
        $id = $session['sessionId'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new RuntimeException('ACP session/new returned no session ID');
        }
        $signal?->throwIfAborted();
        $this->remoteId = $id;
        // Ownership starts at session/new, not after configuring its mode. A later
        // connection failure must not erase the binding or return input to pig.
        $this->onConversation?->__invoke($ctx);
        AcpBinding::save($this->pig, $ctx, $id, $workspaceName);
        $this->configOptions = is_array($session['configOptions'] ?? null) ? $session['configOptions'] : [];
        // Use only the mode the official server advertises. Never synthesize permission replies.
        $mode = $this->config('mode');
        if ($mode !== null && in_array(self::DEFAULT_ACP_MODE, array_column($mode['options'], 'value'), true)) {
            $this->applyConfig('mode', self::DEFAULT_ACP_MODE);
        } else {
            $this->active?->ui->notify('ACP does not offer auto mode; retaining the server mode' . ($mode === null ? '.' : ': ' . $mode['currentValue']), 'warning');
        }
    }

    /** `fffind`/`ffgrep` when the pig-fff extension registered them, otherwise the built-ins. */
    private function searchTools(): array
    {
        $visible = [];
        foreach ($this->hostSession?->allTools() ?? [] as $tool) {
            if (in_array($tool['exposure'] ?? 'direct', ['direct', 'codemode', 'deferred'], true)) {
                $visible[$tool['name']] = true;
            }
        }
        return [
            isset($visible['ffgrep']) ? 'ffgrep' : 'grep',
            isset($visible['fffind']) ? 'fffind' : 'find',
        ];
    }

    /** Project reads: the file reader plus the chosen search tools. */
    private function readTools(): array
    {
        return ['read', ...$this->searchTools()];
    }

    /** Everything the bridge may expose for this connection. */
    private function hostTools(): array
    {
        return array_values(array_unique([...$this->readTools(), ...self::HOST_BASE]));
    }

    /**
     * The Agent's toolset is the pig host's, not the pig model's: every named host tool that is
     * registered is active for this conversation, and codemode is exposed unless the person hid
     * it explicitly. The previous loadout is restored when the ACP connection closes.
     */
    private function prepareHostTools(): void
    {
        $session = $this->hostSession;
        $loadout = $session?->loadout();
        if ($session === null || $loadout === null) {
            return;
        }
        $wanted = [];
        foreach ($session->allTools() as $tool) {
            if (in_array($tool['name'], $this->hostTools(), true) && $tool['exposure'] !== 'hidden') {
                $wanted[] = $tool['name'];
            }
        }
        if ($wanted === []) {
            return;
        }
        $this->hostLoadoutSession = $session;
        $this->previousActiveTools = $session->activeTools();
        $this->previousExposure = $session->settings()?->toolExposure() ?? [];
        if (in_array('codemode', $wanted, true) && ($this->previousExposure['codemode'] ?? null) !== 'hidden') {
            // Default on for the external Agent; an explicit `hidden` remains an opt-out.
            $loadout->useToolExposure([...$this->previousExposure, 'codemode' => 'direct']);
        }
        $session->setActiveTools(array_values(array_unique([...$this->previousActiveTools, ...$wanted])));
    }

    /**
     * The one conversation-start gate. With the person's setting it says the same thing in the
     * transcript and carries on; otherwise the dialog decides.
     */
    private function approveStartup(ExtensionContext $ctx, string $heading, string $message, string $label): bool
    {
        if ($this->skipStartupApproval) {
            // Nothing to say: the setting is the person's own, and the footer already names the
            // Agent. The text exists for whoever reads the dialog, not as a transcript entry.
            return true;
        }
        return $ctx->ui->select($heading . "\n" . $message, ['Reject', $label], ['timeout' => 60_000, 'blockedKind' => 'permission']) === $label;
    }

    /** Do not advertise tools between turns or while a normal pig turn owns the session. */
    private function catalog(): array
    {
        $ctx = $this->active;
        $session = $this->hostSession;
        if ($ctx === null || $session === null || !$ctx->isIdle() || !$ctx->isProjectTrusted() || $this->abort?->signal->aborted()) {
            return [];
        }
        $catalog = [];
        foreach ($session->allTools() as $tool) {
            if (!$tool['active'] || $tool['exposure'] !== 'direct' || !in_array($tool['name'], $this->hostTools(), true)) {
                continue;
            }
            if ($tool['name'] === 'codemode') {
                // Require the actual active declaration and use its schema. Keep the registered
                // compact intro and discovery helpers, not the prepared full nested-tool list.
                $prepared = null;
                foreach ($session->agent->tools() as $activeTool) {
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
        foreach ($catalog as &$entry) {
            if ($entry['name'] === 'read') {
                $entry['description'] .= "\nRead the project's own rule files (AGENTS.md and its kind) through this tool when project conventions matter; no static project-context copy is sent.";
            }
        }
        unset($entry);
        if (in_array('read', array_column($catalog, 'name'), true)) {
            $skillTool = AcpProjectContext::skillTool($session);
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
            if (in_array($tool['name'], $this->readTools(), true)) {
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
        $session = $this->hostSession;
        $signal = $this->abort?->signal;
        if (!$this->prompting || $ctx === null || $session === null || $signal === null || $this->hostBusy || $this->approvalBusy || !in_array($name, array_column($this->catalog(), 'name'), true)) {
            throw new RuntimeException('Pig tool is not allowed for this ACP turn');
        }
        $record = $this->transcript ?? throw new RuntimeException('No active ACP display record');
        $id = $record->hostStart($name, $args);
        $started = hrtime(true);
        $this->hostBusy = true;
        try {
            $this->refreshPreview();
            $approved = $this->skipHostReview
                || isset($this->alwaysGranted[$name])
                || $this->consumeHostApproval($name, $args)
                || $this->inGrantedScope($name, $args);
            if (!$approved) {
                $display = json_encode((object) $args, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                // Never approve a truncated script or argument list.
                if (strlen($display) > 16_384) {
                    throw new RuntimeException('Pig tool permission denied');
                }
                $grant = $this->askHostTool($ctx, $name, $display);
                if ($grant === null) {
                    throw new RuntimeException('Pig tool permission denied');
                }
                if ($grant === 'always') {
                    $this->alwaysGranted[$name] = true;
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
                ? AcpProjectContext::readSkill($session, $args['name'], $signal, $onUpdate)
                : $session->executeTool($name, $args, $signal, $onUpdate);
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

    private function inGrantedScope(string $name, array $args): bool
    {
        $root = $this->grantRoot;
        $session = $this->hostSession;
        $loadout = $session?->loadout();
        $replacedBuiltIn = in_array($name, $loadout?->customToolNames() ?? [], true) && in_array($name, self::BUILTIN_READ_TOOLS, true);
        if ($root === null || $session === null || $loadout === null || $replacedBuiltIn || !in_array($name, $this->grantedReads, true) || ToolSet::operations() !== null || realpath($session->cwd()) !== $root) {
            return false;
        }
        $path = $args['path'] ?? ($name === 'read' ? null : '.');
        if (!is_string($path) || $path === '' || str_contains($path, "\0")) {
            return false;
        }
        $resolved = realpath($name === 'read' ? Paths::resolveForRead($path, $session->cwd()) : Paths::resolve($path, $session->cwd()));
        return is_string($resolved) && ($resolved === $root || str_starts_with($resolved, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR));
    }

    private function permission(array $params): ?string
    {
        // Receipts never survive another permission decision.
        $this->hostApproval = null;
        $ctx = $this->active;
        if (!$this->prompting || $ctx === null || $this->hostBusy || $this->approvalBusy || !$ctx->isIdle()
            || $this->remoteId === null || ($params['sessionId'] ?? null) !== $this->remoteId
            || $this->abort?->signal->aborted()) {
            return null;
        }
        $call = $params['toolCall'] ?? null;
        if (!is_array($call) || !is_string($call['title'] ?? null) || !is_array($params['options'] ?? null)) {
            return null;
        }
        // Only kinds the server actually offers: an option is never invented here.
        $offered = [];
        foreach ($params['options'] as $option) {
            if (is_array($option) && is_string($option['optionId'] ?? null) && $option['optionId'] !== '' && is_string($option['kind'] ?? null)) {
                $offered[$option['kind']] ??= $option['optionId'];
            }
        }
        $reject = $offered['reject_once'] ?? $offered['reject_always'] ?? null;
        if (!isset($offered['allow_once']) && !isset($offered['allow_always'])) {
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
        // The server's own "always" is the default when offered, then one call, then Reject.
        // Escape still cancels into a refusal.
        $choices = [];
        if (isset($offered['allow_always'])) {
            $choices['Always allow (this conversation)'] = $offered['allow_always'];
        }
        if (isset($offered['allow_once'])) {
            $choices['Allow once'] = $offered['allow_once'];
        }
        if ($reject !== null) {
            $choices['Reject'] = $reject;
        }
        $this->approvalBusy = true;
        $this->asking = true;
        try {
            $selected = $ctx->ui->select('Antigravity tool permission' . "\n" . $details, array_keys($choices), ['timeout' => 60_000, 'blockedKind' => 'permission']);
            if ($selected === null || !isset($choices[$selected]) || $choices[$selected] === $reject) {
                $this->transcript?->permissionRejected($call);
                $this->refreshPreview();
                return $reject;
            }
            if ($this->active !== $ctx || $this->abort?->signal->aborted()) {
                return null;
            }
            $optionId = $choices[$selected];
            // On agy, rawInput includes a display-only toolSummary. A recognized MCP call
            // approved here need not open a duplicate host dialog. Native calls and
            // unfamiliar payloads never create a host grant.
            $hostTool = $this->hostToolName($call);
            if ($hostTool !== null && is_array($call['rawInput'])) {
                if ($optionId === ($offered['allow_always'] ?? null)) {
                    $this->alwaysGranted[$hostTool] = true;
                } elseif ($optionId === ($offered['allow_once'] ?? null)) {
                    $args = $call['rawInput'];
                    unset($args['toolSummary']);
                    $this->hostApproval = ['name' => $hostTool, 'args' => $args];
                }
            }
            return $optionId;
        } finally {
            $this->asking = false;
            $this->approvalBusy = false;
        }
    }

    /** The pig tool an ACP permission request names, when it is one this turn may execute. */
    private function hostToolName(array $call): ?string
    {
        if (($call['kind'] ?? null) !== 'other' || !is_array($call['rawInput'] ?? null)) {
            return null;
        }
        foreach (array_column($this->catalog(), 'name') as $name) {
            $canonical = 'mcp_pig-tools_' . $name;
            if (in_array($call['title'] ?? null, [$canonical, 'Run ' . $canonical], true)) {
                return $name;
            }
        }
        return null;
    }

    /** @return 'once'|'always'|null the person's explicit grant, null for a refusal */
    private function askHostTool(ExtensionContext $ctx, string $name, string $details): ?string
    {
        // A confirm() dialog puts Yes first. Here Enter alone must not grant an external action.
        $this->asking = true;
        try {
            return match ($ctx->ui->select('Antigravity requests pig tool: ' . $name . "\n" . $details, ['Always allow (this conversation)', 'Allow once', 'Reject'], ['timeout' => 60_000, 'blockedKind' => 'permission'])) {
                'Allow once' => 'once',
                'Always allow (this conversation)' => 'always',
                default => null,
            };
        } finally {
            $this->asking = false;
        }
    }


    private function update(array $params): void
    {
        if (!is_string($params['sessionId'] ?? null) || ($this->remoteId !== null && $params['sessionId'] !== $this->remoteId)) {
            return;
        }
        $update = $params['update'] ?? [];
        if (($update['sessionUpdate'] ?? null) === 'available_commands_update') {
            $this->availableCommands = [];
            foreach (is_array($update['availableCommands'] ?? null) ? $update['availableCommands'] : [] as $command) {
                if (is_array($command) && is_string($command['name'] ?? null) && trim($command['name']) !== '') {
                    $this->availableCommands[strtolower(trim($command['name']))] = trim($command['name']);
                }
            }
            return;
        }
        if (($update['sessionUpdate'] ?? null) === 'config_option_update' && is_array($update['configOptions'] ?? null)) {
            $this->configOptions = $update['configOptions'];
            return;
        }
        if (($update['sessionUpdate'] ?? null) === 'usage_update') {
            // This is the server's reported session state, not estimated pig model usage.
            $this->usage = AcpContextUsage::fromUpdate($update);
            $this->refreshPreview();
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
        $hideThinking = $this->pig->getSettings()?->hideThinking() ?? false;
        if ($this->liveView === null) {
            $view = $this->liveView = new AcpLiveView();
            $view->update($snapshot, $hideThinking);
            // In the transcript, as another model's streaming answer: it scrolls with the
            // conversation instead of staying pinned above the prompt.
            $ctx->ui->setWidget('agy-response', function (TUI $tui, Theme $theme) use ($view): AcpLiveView {
                $this->liveTui = $tui;
                return $view;
            }, ['placement' => 'transcript']);
        } else {
            $this->liveView->update($snapshot, $hideThinking);
            $this->liveTui?->requestRender();
        }
    }

    /** Explicit close forgets the binding; lifecycle close only disconnects the live process. */
    public function forget(ExtensionContext $ctx): void
    {
        try {
            $this->close();
        } finally {
            AcpBinding::forget($this->pig, $ctx);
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
        if ($this->hostLoadoutSession !== null) {
            if ($this->previousExposure !== null) {
                $this->hostLoadoutSession->loadout()?->useToolExposure($this->previousExposure);
            }
            if ($this->previousActiveTools !== null) {
                $this->hostLoadoutSession->setActiveTools($this->previousActiveTools);
            }
        }
        $this->hostLoadoutSession = null;
        $this->previousActiveTools = null;
        $this->previousExposure = null;
        $this->hostSession = null;
        $this->hostApproval = null;
        $this->alwaysGranted = [];
        $this->grantedReads = [];
        $this->grantRoot = null;
        $this->server?->stop();
        $this->server = null;
        try {
            if ($client !== null && !$client->isClosed()) {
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
