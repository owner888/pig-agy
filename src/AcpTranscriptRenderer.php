<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\Agent\AgentToolResult;
use Pig\Ai\Api;
use Pig\Ai\AssistantMessage;
use Pig\Ai\StopReason;
use Pig\Ai\TextContent;
use Pig\Ai\ThinkingContent;
use Pig\Ai\Usage;
use Pig\CodingAgent\Extensions\MessageRenderOptions;
use Pig\CodingAgent\Interactive\AssistantMessageComponent;
use Pig\CodingAgent\Interactive\ToolExecutionComponent;
use Pig\CodingAgent\Interactive\UserMessageComponent;
use Pig\CodingAgent\Session\CustomMessage;
use Pig\CodingAgent\Session\SessionCodec;
use Pig\CodingAgent\Theme\Theme;
use Pig\CodingAgent\Tools\Shell;
use Pig\Tui\Components\Text;
use Pig\Tui\Container;

/** Display-only custom-message renderer using pig's own message and tool components. */
final class AcpTranscriptRenderer
{
    public const string TYPE = 'agy-transcript';

    public static function render(CustomMessage $message, MessageRenderOptions $options, Theme $theme, ?Closure $cardFactory = null): ?Container
    {
        $data = $message->details;

        if (!is_array($data)) {
            return null;
        }

        $shown = $data['displayMessage'] ?? null;

        // Anything else is a record an older version wrote; it has the legacy fields instead.
        if (!is_array($shown) || !is_array($shown['content'] ?? null)) {
            if (!is_string($data['prompt'] ?? null) || !is_string($data['text'] ?? null)) {
                return null;
            }
        }

        // A display-only turn is drawn as the same user bubble and assistant message as any
        // other model's: no extra headings or labels — the footer already names the model.
        if (is_array($shown) && is_array($shown['content'] ?? null)) {
            if (($shown['role'] ?? null) === 'user') {
                return new UserMessageComponent(self::textOf($shown['content']), outputPad: $options->outputPad);
            }
            if (($shown['role'] ?? null) === 'assistant') {
                return new AssistantMessageComponent(self::assistantMessage($shown['content']), outputPad: $options->outputPad);
            }
        }
        // Older records have no `displayMessage`: draw them the same way, from their own fields.
        $box = new Container();
        if ($data['prompt'] !== '') {
            $box->addChild(new UserMessageComponent(Shell::sanitize($data['prompt']), outputPad: $options->outputPad));
        }
        if (is_int($data['inputImages'] ?? null) && $data['inputImages'] > 0) {
            $box->addChild(new Text($theme->fg('dim', $data['inputImages'] . ' image attachment(s)'), $options->outputPad, 0));
        }
        foreach (is_array($data['tools'] ?? null) ? $data['tools'] : [] as $tool) {
            if (!is_array($tool) || !is_string($tool['name'] ?? null) || !is_string($tool['status'] ?? null)) {
                continue;
            }
            $card = self::card($tool, $options->outputPad, $cardFactory);
            self::updateCard($card, $tool, $options->expanded);
            $box->addChild($card);
        }
        $content = [];
        if (is_string($data['thought'] ?? null) && rtrim($data['thought']) !== '') {
            $content[] = ['type' => 'thinking', 'thinking' => rtrim($data['thought'])];
        }
        $content[] = ['type' => 'text', 'text' => rtrim($data['text']) !== '' ? rtrim($data['text']) : '(no text)'];
        $box->addChild(new AssistantMessageComponent(self::assistantMessage($content), outputPad: $options->outputPad));
        if (is_string($data['stopReason'] ?? null) && $data['stopReason'] !== 'end_turn') {
            $box->addChild(new Text($theme->fg('warning', Shell::sanitize('Stopped: ' . $data['stopReason'])), $options->outputPad, 0));
        }
        return $box;
    }

    /** @param list<array<string, mixed>> $content */
    private static function textOf(array $content): string
    {
        $text = '';

        foreach ($content as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $text .= $block['text'];
            }
        }

        return $text;
    }

    /** The turn's own blocks in pig's assistant message, so the native component draws them. */
    private static function assistantMessage(array $content): AssistantMessage
    {
        $blocks = [];

        foreach ($content as $block) {
            if (!is_array($block)) {
                continue;
            }
            if (($block['type'] ?? null) === 'thinking' && is_string($block['thinking'] ?? null)) {
                $blocks[] = new ThinkingContent(rtrim($block['thinking']));
            } elseif (($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                $blocks[] = new TextContent(rtrim($block['text']));
            }
        }

        return new AssistantMessage($blocks, Api::OpenAiCompletions, 'agy', 'agy', new Usage(), StopReason::Stop);
    }

    public static function card(array $tool, int $outputPad = 1, ?Closure $cardFactory = null): ToolExecutionComponent
    {
        $id = is_string($tool['toolCallId'] ?? null) ? $tool['toolCallId'] : null;
        if (($tool['source'] ?? null) === 'pig' && is_array($tool['arguments'] ?? null)) {
            // Actual pig calls use their real name, arguments and registered renderer.
            return $cardFactory !== null
                ? $cardFactory($tool['name'], $tool['arguments'], $outputPad, $id)
                : new ToolExecutionComponent($tool['name'], $tool['arguments'], outputPad: $outputPad, toolCallId: $id);
        }
        // Native agy observations and legacy preview-only records are not actual pig calls.
        // The existing generic component displays them without inventing a tool definition.
        $source = ($tool['source'] ?? null) === 'pig' ? 'pig' : 'agy';
        $args = is_string($tool['input'] ?? null) && $tool['input'] !== '' ? ['input' => Shell::sanitize($tool['input'])] : [];
        return new ToolExecutionComponent($source . '/' . Shell::sanitize($tool['name']), $args, outputPad: $outputPad, toolCallId: $id);
    }

    public static function updateCard(ToolExecutionComponent $card, array $tool, bool $expanded, bool $live = false): void
    {
        $status = $tool['status'];
        $duration = is_int($tool['durationMs'] ?? null) ? $tool['durationMs'] : null;
        $partial = $live && in_array($status, ['pending', 'in_progress'], true);
        if (is_array($tool['result']['content'] ?? null)) {
            $card->markExecutionStarted();
            $result = new AgentToolResult(SessionCodec::decodeContent($tool['result']['content']), $tool['result']['details'] ?? null);
            $card->updateResult($result, failed: !$partial && $status !== 'completed', partial: $partial, durationMs: $duration);
        } elseif (!$partial) {
            // No original result exists for an observed native step or an old preview.
            $text = is_string($tool['output'] ?? null) && $tool['output'] !== '' ? $tool['output'] : 'Status: ' . $status;
            $card->updateResult(new AgentToolResult([new TextContent(Shell::sanitize($text))]), failed: $status !== 'completed', durationMs: $duration);
        }
        $card->setExpanded($expanded);
    }
}
