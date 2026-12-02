<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\CodingAgent\Extensions\Events\InputEvent;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\Results\InputEventResult;
use RuntimeException;
use Throwable;

/** An explicit, session-local switch for user input. Never routes extension/background prompts. */
final class AcpInputRouter
{
    private bool $enabled = false;

    public function enable(ExtensionContext $ctx): void
    {
        if (!$ctx->hasUi || $ctx->session === null || !$ctx->isProjectTrusted() || !$ctx->isIdle() || $ctx->isIncognito()) {
            throw new RuntimeException('Antigravity input requires an idle, trusted interactive pig session (not incognito)');
        }
        $this->enabled = true;
        $ctx->ui->setStatus('agy-route', 'Input → Antigravity');
    }

    public function disable(ExtensionContext $ctx): void
    {
        $this->enabled = false;
        $ctx->ui->setStatus('agy-route', null);
    }

    /** @param Closure(string, ExtensionContext, array): void $chat Sends raw user text and images. */
    public function handle(InputEvent $event, ExtensionContext $ctx, Closure $chat): InputEventResult
    {
        if (!$this->enabled || !in_array($event->source, ['interactive', 'rpc'], true)) {
            return InputEventResult::continue();
        }
        // Pig retains ownership of its slash commands and file/skill command expansion.
        if (str_starts_with(ltrim($event->text), '/')) {
            return InputEventResult::continue();
        }
        if ($event->streamingBehavior !== null || !$ctx->isIdle()) {
            $ctx->ui->notify('Antigravity input cannot be queued into an ordinary pig turn. Wait or use /agy off.', 'warning');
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
