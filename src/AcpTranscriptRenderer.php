<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\Agent\AgentToolResult;
use Pig\Ai\TextContent;
use Pig\CodingAgent\Extensions\ToolRenderResultOptions;
use Pig\CodingAgent\Interactive\ToolExecutionComponent;
use Pig\CodingAgent\Session\CustomMessage;
use Pig\CodingAgent\Session\SessionCodec;
use Pig\CodingAgent\Theme\Theme;
use Pig\CodingAgent\Theme\Themes;
use Pig\CodingAgent\Tools\Shell;
use Pig\Tui\Components\Markdown;
use Pig\Tui\Components\Spacer;
use Pig\Tui\Components\Text;
use Pig\Tui\Container;

/** Display-only custom-message renderer using pig's existing tool cards and Markdown. */
final class AcpTranscriptRenderer
{
    public const string TYPE = 'agy-transcript';

    public static function render(CustomMessage $message, ToolRenderResultOptions $options, Theme $theme, ?Closure $cardFactory = null): ?Container
    {
        $data = $message->details;
        if (!is_array($data) || !is_string($data['prompt'] ?? null) || !is_string($data['text'] ?? null)) {
            return null;
        }
        $box = new Container();
        $model = is_string($data['model'] ?? null) ? ' · ' . $data['model'] : '';
        $thinking = is_string($data['thinking'] ?? null) ? ' · ' . $data['thinking'] : '';
        $mode = is_string($data['mode'] ?? null) ? ' · ' . $data['mode'] : '';
        $phase = $data['phase'] ?? null;
        if ($phase !== 'reply') {
            $box->addChild(new Text($theme->fg('accent', Shell::sanitize('Antigravity' . $model . $thinking . $mode)), $options->outputPad, 0));
        }
        $usage = is_array($data['usage'] ?? null) ? AcpContextUsage::fromUpdate($data['usage']) : null;
        if ($usage !== null) {
            $box->addChild(new Text($theme->fg('dim', $usage->line()), $options->outputPad, 0));
        }
        if ($phase !== 'reply') {
            $box->addChild(new Text($theme->fg('dim', 'You'), $options->outputPad, 0));
            if ($data['prompt'] !== '') {
                $box->addChild(new Markdown(Shell::sanitize($data['prompt']), $options->outputPad, 0, Themes::getMarkdownTheme()));
            }
            if (is_int($data['inputImages'] ?? null) && $data['inputImages'] > 0) {
                $box->addChild(new Text($theme->fg('dim', $data['inputImages'] . ' image attachment(s)'), $options->outputPad, 0));
            }
        }
        if ($phase === 'prompt') {
            return $box;
        }
        if (is_string($data['thought'] ?? null) && $data['thought'] !== '') {
            $box->addChild(new Text($theme->fg('dim', 'Antigravity reasoning'), $options->outputPad, 0));
            if ($options->expanded) {
                $box->addChild(new Markdown(Shell::sanitize($data['thought']), $options->outputPad, 0, Themes::getMarkdownTheme()));
            }
        }
        foreach (is_array($data['tools'] ?? null) ? $data['tools'] : [] as $tool) {
            if (!is_array($tool) || !is_string($tool['name'] ?? null) || !is_string($tool['status'] ?? null)) {
                continue;
            }
            $card = self::card($tool, $options->outputPad, $cardFactory);
            self::updateCard($card, $tool, $options->expanded);
            $box->addChild($card);
        }
        $box->addChild(new Spacer(1));
        $box->addChild(new Text($theme->fg('dim', 'Antigravity reply'), $options->outputPad, 0));
        $box->addChild(new Markdown(Shell::sanitize($data['text'] !== '' ? $data['text'] : '(no text)'), $options->outputPad, 0, Themes::getMarkdownTheme()));
        if (is_string($data['stopReason'] ?? null) && $data['stopReason'] !== 'end_turn') {
            $box->addChild(new Text($theme->fg('warning', Shell::sanitize('Stopped: ' . $data['stopReason'])), $options->outputPad, 0));
        }
        return $box;
    }

    public static function card(array $tool, int $outputPad = 1, ?Closure $cardFactory = null): ToolExecutionComponent
    {
        if (($tool['source'] ?? null) === 'pig' && is_array($tool['arguments'] ?? null)) {
            // Actual pig calls use their real name, arguments and registered renderer.
            return $cardFactory !== null
                ? $cardFactory($tool['name'], $tool['arguments'], $outputPad)
                : new ToolExecutionComponent($tool['name'], $tool['arguments'], outputPad: $outputPad);
        }
        // Native agy observations and legacy preview-only records are not actual pig calls.
        // The existing generic component displays them without inventing a tool definition.
        $source = ($tool['source'] ?? null) === 'pig' ? 'pig' : 'agy';
        $args = is_string($tool['input'] ?? null) && $tool['input'] !== '' ? ['input' => Shell::sanitize($tool['input'])] : [];
        return new ToolExecutionComponent($source . '/' . Shell::sanitize($tool['name']), $args, outputPad: $outputPad);
    }

    public static function updateCard(ToolExecutionComponent $card, array $tool, bool $expanded, bool $live = false): void
    {
        $status = $tool['status'];
        $duration = is_int($tool['durationMs'] ?? null) ? $tool['durationMs'] : null;
        $partial = $live && in_array($status, ['pending', 'in_progress'], true);
        if (is_array($tool['result']['content'] ?? null)) {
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
