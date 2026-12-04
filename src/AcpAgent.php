<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\Ai\ImageContent;
use Pig\Async\AbortController;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionCommandContext;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Theme\Theme;
use Pig\Tui\Keybindings as TuiKeybindings;
use Pig\Tui\Keys;
use Pig\Tui\TUI;
use RuntimeException;
use Throwable;

/** Interactive Antigravity agent, not a model provider. agy owns the conversation and its native tools. */
final class AcpAgent
{
    private ?string $owner = null;
    private ?ExtensionContext $active = null;
    private ?AbortController $abort = null;
    private ?AbortController $promptAbort = null;
    private ?string $cancelTimer = null;
    private bool $cancelRequested = false;
    private bool $asking = false;
    private ?AcpClient $client = null;
    private ?string $remoteId = null;
    private ?string $workspace = null;
    private bool $canClose = false;
    private bool $supportsImages = false;

    private bool $prompting = false;
    private array $configOptions = [];
    private ?AcpContextUsage $usage = null;
    private ?AcpTranscript $transcript = null;
    private ?AcpLiveView $liveView = null;
    private ?TUI $liveTui = null;

    /** @var array{sessionId:string,text:string}|null explicitly reviewed, for the next connection only */
    private ?array $reviewedContext = null;

    /**
     * @param Closure(string, Closure, Closure): AcpClient $connect
     * @param Closure(ExtensionContext): void|null $onConversation
     */
    public function __construct(
        private readonly Closure $connect,
        private readonly ExtensionApi $pig,
        private readonly ?Closure $cardFactory = null,
        private readonly ?Closure $onConversation = null,
    )
    {
    }

    /** Review the loaded project rules locally; nothing is sent until a later approved connection. */
    public function reviewProjectContext(ExtensionCommandContext $ctx): void
    {
        if (!$ctx->hasUi || $ctx->sessionManager === null || !$ctx->isProjectTrusted() || !$ctx->isIdle() || $this->pig->isIncognito() || $this->active !== null || $this->client !== null) {
            throw new RuntimeException('Review project context in an idle, trusted stored session before opening ACP.');
        }
        $this->reviewedContext = null;
        $draft = AcpProjectContext::rules($ctx);
        if ($draft['text'] === '') {
            $ctx->ui->notify('No eligible loaded project rules to review.', 'info');
            return;
        }
        if ($draft['omitted'] !== []) {
            $ctx->ui->notify(count($draft['omitted']) . ' project rule file(s) omitted from the bounded draft.', 'info');
        }
        $reviewed = $ctx->ui->editor('Review project text for the next ACP connection', $draft['text']);
        if ($reviewed === null) {
            return;
        }
        $text = AcpProjectContext::validateReviewed($reviewed);
        $choice = $ctx->ui->select('Use this reviewed text as additional official ACP context? Nothing else will be shared.', ['Cancel', 'Use reviewed project context'], 60_000, 'permission');
        if ($choice !== 'Use reviewed project context') {
            return;
        }
        // The review can suspend; reject a stale command context before retaining its data.
        $ctx->getSystemPromptOptions();
        if ($this->pig->isIncognito() || !$ctx->isIdle() || $this->active !== null || $this->client !== null) {
            throw new RuntimeException('The session changed during project context review.');
        }
        $this->reviewedContext = ['sessionId' => $ctx->sessionManager->getSessionId(), 'text' => $text];
        $ctx->ui->notify('Reviewed project context queued for the next approved ACP connection.');
    }

    public function clearProjectContext(): void
    {
        $this->reviewedContext = null;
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
    public function currentModelId(): ?string
    {
        $model = $this->config('model')['currentValue'] ?? null;
        return is_string($model) ? $model : null;
    }

    /** The id a catalogue row carries: the CLI names model and effort together. */
    public function currentModelRow(): ?string
    {
        $model = $this->currentModelId();

        if ($model === null) {
            return null;
        }

        $level = $this->config('thought_level')['currentValue'] ?? null;

        return is_string($level) && $level !== '' ? $model . '-' . $level : $model;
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
            $this->transcript = new AcpTranscript($prompt, $model, $thinking, $mode, count($images), $renderer);
            $this->pig->sendMessage(AcpTranscriptRenderer::TYPE, [], details: $this->transcript->promptRecord(), triggerTurn: false);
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

        // pig names a session after its first prompt with a model call, and an ACP turn never
        // reaches that path. The person's own words name it once a turn has actually run.
        if ($this->owner !== $ctx->sessionManager?->getSessionId()) {
            throw new RuntimeException('The pig session changed during the ACP turn');
        }
        if ($this->pig->getSessionName() === null) {
            $name = trim((string) preg_replace('/\s+/u', ' ', $prompt));

            if ($name !== '') {
                $this->pig->setSessionName(mb_substr($name, 0, 40, 'UTF-8'));
            }
        }

        return $answer;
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
                $selected = $ctx->ui->select('Antigravity ' . $config['name'], array_keys($choices), 60_000);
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
                [$base, $level] = self::splitEffort($value) ?? [null, null];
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

    /**
     * `gemini-4-neon-high` as `[gemini-4-neon, high]`, for the CLI's combined ids only.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function splitEffort(string $value): ?array
    {
        // `xhigh` first: it ends with `high`.
        foreach (['xhigh', 'medium', 'high', 'low'] as $level) {
            $suffix = '-' . $level;
            if (str_ends_with($value, $suffix) && strlen($value) > strlen($suffix)) {
                return [substr($value, 0, -strlen($suffix)), $level];
            }
        }
        return null;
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
            throw new RuntimeException('An Antigravity turn is already running');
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
        $controller = $this->abort = new AbortController();
        $listener = $ctx->signal?->onAbort(fn (string $reason) => $this->cancel($reason));
        $this->transcript = null;
        try {
            $ctx->signal?->throwIfAborted();
            if ($this->client === null) {
                $binding = AcpBinding::load($ctx);
                $reviewed = $this->reviewedContext;
                if ($reviewed !== null && $reviewed['sessionId'] !== $ctx->sessionManager->getSessionId()) {
                    throw new RuntimeException('Reviewed project context belongs to a different session.');
                }
                $heading = $binding === null ? 'Start Antigravity ACP?' : 'Resume Antigravity ACP?';
                $message = 'This pig session belongs to Antigravity once the ACP conversation is created; use /new for ordinary pig. Antigravity uses its own native permissions in a temporary workspace. Pig host tools, project context and skills are not shared automatically. Native actions do not pass pig hooks; ACP permission requests remain interactive.';
                if ($reviewed !== null) {
                    $message .= ' The explicitly reviewed project text will be appended if the Agent advertises that capability.';
                }
                if ($binding !== null) {
                    $message .= ' Restore the saved official conversation without replaying pig history; its server mode is retained.';
                }
                if ($ctx->ui->select($heading . "\n" . $message, ['Reject', 'Continue without pig tools'], 60_000, 'permission') !== 'Continue without pig tools') {
                    throw new RuntimeException('Antigravity session not approved');
                }
                $controller->signal->throwIfAborted();
                $this->start($ctx, $binding, $reviewed['text'] ?? null);
                $this->reviewedContext = null;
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

    private function start(ExtensionContext $ctx, ?array $binding, ?string $reviewedContext): void
    {
        $workspaceName = $binding['workspace'] ?? 'pig-agy-session-' . bin2hex(random_bytes(8));
        $workspace = $this->workspace = AcpBinding::workspace($workspaceName);
        $this->client = ($this->connect)($workspace, $this->update(...), $this->permission(...));
        $signal = $this->abort?->signal;
        $init = $this->client->initialize($signal);
        $caps = $init['agentCapabilities'] ?? [];
        $this->canClose = isset($caps['sessionCapabilities']['close']);
        $this->supportsImages = ($caps['promptCapabilities']['image'] ?? false) === true;
        $append = $reviewedContext === null ? [] : AcpProjectContext::appendParams($caps, $reviewedContext);
        if ($reviewedContext !== null && $append === []) {
            throw new RuntimeException('ACP does not advertise context append; reviewed text was not sent.');
        }
        // No host tools are exposed. Only the exact reviewed text can be appended.
        $params = ['cwd' => $workspace, 'mcpServers' => [], ...$append];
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
        // Do not change the official Agent's permission mode.
    }

    /** Native permission requests are reviewed one at a time; no persistent grants are made. */
    private function permission(array $params): ?string
    {
        $ctx = $this->active;
        if (!$this->prompting || $ctx === null || $this->asking || !$ctx->isIdle()
            || $this->remoteId === null || ($params['sessionId'] ?? null) !== $this->remoteId
            || $this->abort?->signal->aborted()) {
            return null;
        }
        $call = $params['toolCall'] ?? null;
        if (!is_array($call) || !is_string($call['title'] ?? null) || !is_array($params['options'] ?? null)) {
            return null;
        }
        $offered = [];
        foreach ($params['options'] as $option) {
            if (is_array($option) && is_string($option['kind'] ?? null)
                && is_string($option['optionId'] ?? null) && $option['optionId'] !== '') {
                $offered[$option['kind']] ??= $option['optionId'];
            }
        }
        $reject = $offered['reject_once'] ?? $offered['reject_always'] ?? null;
        if (!isset($offered['allow_once']) || !array_key_exists('rawInput', $call) || $call['rawInput'] === null) {
            return $reject;
        }
        $details = json_encode(['title' => $call['title'], 'kind' => $call['kind'] ?? '-', 'input' => $call['rawInput']], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($details) > 16_384) {
            return $reject;
        }

        $this->asking = true;
        try {
            $selected = $ctx->ui->select('Antigravity tool permission' . "\n" . $details, ['Reject', 'Allow once'], 60_000, 'permission');
            if ($this->active !== $ctx || $this->abort?->signal->aborted()) {
                return null;
            }
            if ($selected !== 'Allow once') {
                $this->transcript?->permissionRejected($call);
                $this->refreshPreview();
                return $reject;
            }
            return $offered['allow_once'];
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
        $expanded = $ctx->ui->getToolsExpanded();
        $hideThinking = $this->pig->getSettings()?->hideThinking() ?? false;
        if ($this->liveView === null) {
            $view = $this->liveView = new AcpLiveView($this->cardFactory);
            $view->update($snapshot, $expanded, $hideThinking);
            // In the transcript, as another model's streaming answer: it scrolls with the
            // conversation instead of staying pinned above the prompt.
            $ctx->ui->setWidget('agy-response', function (TUI $tui, Theme $theme) use ($view): AcpLiveView {
                $this->liveTui = $tui;
                return $view;
            }, ['placement' => 'transcript']);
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
        $this->reviewedContext = null;
        $this->configOptions = [];
        $this->usage = null;
        $this->prompting = false;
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
