<?php

declare(strict_types=1);

namespace PigAgy;

use Pig\Agent\AgentToolResult;
use Pig\Ai\TextContent;
use Pig\CodingAgent\Extensions\ToolRenderResultOptions;
use Pig\CodingAgent\Interactive\ToolExecutionComponent;
use Pig\CodingAgent\Session\CustomMessage;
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

    public static function render(CustomMessage $message, ToolRenderResultOptions $options, Theme $theme): ?Container
    {
        $data = $message->details;
        if (!is_array($data) || !is_string($data['prompt'] ?? null) || !is_string($data['text'] ?? null)) {
            return null;
        }
        $box = new Container();
        $model = is_string($data['model'] ?? null) ? ' · ' . $data['model'] : '';
        $thinking = is_string($data['thinking'] ?? null) ? ' · ' . $data['thinking'] : '';
        $mode = is_string($data['mode'] ?? null) ? ' · ' . $data['mode'] : '';
        $box->addChild(new Text($theme->fg('accent', Shell::sanitize('Antigravity' . $model . $thinking . $mode)), $options->outputPad, 0));
        $usage = is_array($data['usage'] ?? null) ? AcpContextUsage::fromUpdate($data['usage']) : null;
        if ($usage !== null) {
            $box->addChild(new Text($theme->fg('dim', $usage->line()), $options->outputPad, 0));
        }
        $box->addChild(new Text($theme->fg('dim', 'You'), $options->outputPad, 0));
        if ($data['prompt'] !== '') {
            $box->addChild(new Markdown(Shell::sanitize($data['prompt']), $options->outputPad, 0, Themes::getMarkdownTheme()));
        }
        if (is_int($data['inputImages'] ?? null) && $data['inputImages'] > 0) {
            $box->addChild(new Text($theme->fg('dim', $data['inputImages'] . ' image attachment(s)'), $options->outputPad, 0));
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
            $card = self::card($tool, $options->outputPad);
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

    public static function card(array $tool, int $outputPad = 1): ToolExecutionComponent
    {
        $source = ($tool['source'] ?? null) === 'pig' ? 'pig' : 'agy';
        // Prefixing the name keeps native edit/bash-specific rendering out of observed ACP
        // actions. Rendering a record never reads a file or performs the original action.
        $name = $source . '/' . Shell::sanitize($tool['name']);
        $args = is_string($tool['input'] ?? null) && $tool['input'] !== '' ? ['input' => Shell::sanitize($tool['input'])] : [];
        return new ToolExecutionComponent($name, $args, outputPad: $outputPad);
    }

    public static function updateCard(ToolExecutionComponent $card, array $tool, bool $expanded, bool $live = false): void
    {
        $status = Shell::sanitize($tool['status']);
        $result = 'Status: ' . $status;
        if (is_string($tool['output'] ?? null) && $tool['output'] !== '') {
            $result .= "\n" . Shell::sanitize($tool['output']);
        }
        foreach (is_array($tool['nested'] ?? null) ? $tool['nested'] : [] as $call) {
            if (is_array($call) && is_string($call['name'] ?? null) && is_string($call['status'] ?? null)) {
                $result .= "\n  " . Shell::sanitize($call['name'] . ': ' . $call['status']);
            }
        }
        $duration = is_int($tool['durationMs'] ?? null) ? $tool['durationMs'] : null;
        $partial = $live && in_array($status, ['pending', 'in_progress'], true);
        $card->updateResult(new AgentToolResult([new TextContent($result)]), failed: !$partial && $status !== 'completed', partial: $partial, durationMs: $duration);
        $card->setExpanded($expanded);
    }
}
