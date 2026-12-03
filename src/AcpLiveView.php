<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\CodingAgent\Interactive\ToolExecutionComponent;
use Pig\CodingAgent\Theme\Themes;
use Pig\Tui\Components\DefaultTextStyle;
use Pig\Tui\Components\Markdown;
use Pig\Tui\Components\Text;
use Pig\Tui\Container;

/** Live TUI preview with reusable native Markdown and tool components, not model messages. */
final class AcpLiveView extends Container
{
    private readonly Markdown $answer;
    private readonly Markdown $thought;
    private readonly Text $thinkingLabel;
    /** @var array<string,ToolExecutionComponent> */
    private array $cards = [];
    private array $lastTools = [];
    private ?bool $expanded = null;

    public function __construct(private readonly ?Closure $cardFactory = null)
    {
        $this->answer = new Markdown('', 1, 0, Themes::getMarkdownTheme());
        $this->thought = new Markdown('', 1, 0, Themes::getMarkdownTheme(), new DefaultTextStyle(colour: static fn (string $text): string => Themes::theme()->fg('thinkingText', $text), italic: true));
        $this->thinkingLabel = new Text(Themes::theme()->fg('thinkingText', 'Thinking…'), 1, 0);
    }

    public function update(array $snapshot, bool $expanded, bool $hideThinking): void
    {
        $this->clear();
        if ($snapshot['thought'] !== '') {
            $this->thought->setText($snapshot['thought']);
            $this->addChild($hideThinking ? $this->thinkingLabel : $this->thought);
        }
        $cards = [];
        foreach ($snapshot['tools'] as $id => $tool) {
            $card = $this->cards[$id] ?? AcpTranscriptRenderer::card($tool, cardFactory: $this->cardFactory);
            if (($this->lastTools[$id] ?? null) !== $tool || $this->expanded !== $expanded) {
                AcpTranscriptRenderer::updateCard($card, $tool, $expanded, live: true);
            }
            $cards[$id] = $card;
            $this->addChild($card);
        }
        $this->cards = $cards;
        $this->lastTools = $snapshot['tools'];
        $this->expanded = $expanded;
        if ($snapshot['text'] !== '') {
            $this->answer->setText($snapshot['text']);
            $this->addChild($this->answer);
        }
    }
}
