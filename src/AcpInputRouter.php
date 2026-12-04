<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\CodingAgent\Extensions\Events\InputEvent;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\Results\InputEventResult;
use RuntimeException;
use Throwable;

/** An explicit, session-local switch for user input. Never routes extension/background prompts. */
final class AcpInputRouter
{
    private bool $enabled = false;
    private bool $owned = false;
    private ?string $sessionId = null;

    public function __construct(private readonly ExtensionApi $pig, private readonly bool $showStatus = true)
    {
    }

    public function isActive(): bool
    {
        return $this->enabled || $this->owned;
    }

    public function isOwned(): bool
    {
        return $this->owned;
    }

    public function restore(ExtensionContext $ctx): void
    {
        $this->reset($ctx);
        $this->sessionId = $ctx->sessionManager?->getSessionId();
        if (AcpBinding::isOwned($ctx)) {
            $this->claim($ctx);
        }
    }

    public function claim(ExtensionContext $ctx): void
    {
        if ($this->sessionId === null || $this->sessionId !== $ctx->sessionManager?->getSessionId()) {
            return; // a late reply from a session already replaced cannot claim the new one
        }
        $this->owned = true;
        // Ownership survives even a non-interactive/untrusted reopen, but such a host may
        // not run ACP. Its input is refused instead of falling back to a pig model.
        $this->enabled = $ctx->hasUi && $ctx->sessionManager !== null && $ctx->isProjectTrusted() && !$this->pig->isIncognito();
        if ($this->showStatus) {
            $ctx->ui->setStatus('agy-route', $this->enabled ? 'Input → Antigravity (session)' : 'Antigravity session');
        }
    }

    public function enable(ExtensionContext $ctx): void
    {
        $this->sync($ctx);
        if (!$ctx->hasUi || $ctx->sessionManager === null || !$ctx->isProjectTrusted() || !$ctx->isIdle() || $this->pig->isIncognito()) {
            throw new RuntimeException('Antigravity input requires an idle, trusted interactive pig session with storage (not incognito)');
        }
        $this->enabled = true;
        if ($this->showStatus) {
            $ctx->ui->setStatus('agy-route', $this->owned ? 'Input → Antigravity (session)' : 'Input → Antigravity');
        }
    }

    public function disable(ExtensionContext $ctx): void
    {
        $this->sync($ctx);
        if ($this->owned) {
            throw new RuntimeException('This session belongs to Antigravity. Use /new for an ordinary pig session.');
        }
        $this->reset($ctx);
    }

    /** Lifecycle reset is separate from switching off an owned conversation. */
    public function reset(ExtensionContext $ctx): void
    {
        $this->enabled = false;
        $this->owned = false;
        $this->sessionId = null;
        $ctx->ui->setStatus('agy-route', null);
    }

    private function sync(ExtensionContext $ctx): void
    {
        if ($this->sessionId !== $ctx->sessionManager?->getSessionId()) {
            $this->restore($ctx);
        } elseif (!$this->owned && AcpBinding::isOwned($ctx)) {
            $this->claim($ctx);
        }
    }

    public function guardPigRun(ExtensionContext $ctx): bool
    {
        $this->sync($ctx);
        if (!$this->isActive()) {
            return false;
        }
        $ctx->abort();
        $ctx->ui->notify($this->owned ? 'This session belongs to Antigravity; ordinary pig model turns are disabled.' : 'agy is selected; use /agy off before starting an ordinary pig model turn.', 'warning');
        return true;
    }

    /** @param Closure(string, ExtensionContext, array): void $chat Sends raw user text and images. */
    public function handle(InputEvent $event, ExtensionContext $ctx, Closure $chat): InputEventResult
    {
        $this->sync($ctx);
        if (!$this->enabled && !$this->owned) {
            return InputEventResult::continue();
        }
        if (!in_array($event->source, ['interactive', 'rpc'], true) || str_starts_with(ltrim($event->text), '/')) {
            // Built-in/extension slash commands have already had their chance. Neither an
            // owned session nor a selected route awaiting ACP setup may start a pig model.
            $ctx->ui->notify($this->owned ? 'This Antigravity session does not send pig model prompts. Use /new for an ordinary session.' : 'agy is selected; use /agy off before sending ordinary pig model prompts.', 'warning');
            return InputEventResult::handled();
        }
        if (!$this->enabled) {
            $ctx->ui->notify('Antigravity requires a trusted interactive session; no pig model fallback.', 'warning');
            return InputEventResult::handled();
        }
        if ($event->streamingBehavior !== null || !$ctx->isIdle()) {
            $ctx->ui->notify('Antigravity input cannot be queued into an ordinary pig turn. Wait for it to stop.', 'warning');
            return InputEventResult::handled();
        }
        if (trim($event->text) !== '' || $event->images !== []) {
            // The chat handler reports failures. Always handle the input, even on failure: a
            // provider refusal must never silently send the user's prompt to a different model.
            try {
                $chat($event->text, $ctx, $event->images);
            } catch (Throwable $error) {
                $ctx->ui->notify('ACP input failed: ' . $error->getMessage(), 'error');
            }
        }
        return InputEventResult::handled();
    }
}
