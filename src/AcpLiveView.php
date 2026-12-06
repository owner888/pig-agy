<?php

declare(strict_types=1);

namespace PigAgy;

use Pig\CodingAgent\Theme\Themes;
use Pig\Tui\Components\DefaultTextStyle;
use Pig\Tui\Components\Markdown;
use Pig\Tui\Components\Spacer;
use Pig\Tui\Components\Text;
use Pig\Tui\Container;

/** Live prose preview; the native display lifecycle owns tool cards. */
final class AcpLiveView extends Container
{
    private readonly Markdown $answer;
    private readonly Markdown $thought;
    private readonly Text $thinkingLabel;
    private readonly Text $waitingLabel;

    public function __construct()
    {
        $this->answer = new Markdown('', 1, 0, Themes::getMarkdownTheme());
        $this->thought = new Markdown('', 1, 0, Themes::getMarkdownTheme(), new DefaultTextStyle(colour: static fn (string $text): string => Themes::theme()->fg('thinkingText', $text), italic: true));
        $this->thinkingLabel = new Text(Themes::theme()->fg('thinkingText', 'Thinking…'), 1, 0);
        $this->waitingLabel = new Text(Themes::theme()->fg('thinkingText', 'Waiting for Antigravity…'), 1, 0);
    }

    public function update(array $snapshot, bool $hideThinking): void
    {
        $this->clear();
        if ($snapshot['thought'] === '' && $snapshot['text'] === '') {
            // The prompt is in flight but the Agent has not streamed a thought or an answer yet.
            $this->addChild(new Spacer(1));
            $this->addChild($this->waitingLabel);
            return;
        }
        $this->addChild(new Spacer(1));
        if ($snapshot['thought'] !== '') {
            $this->thought->setText(rtrim($snapshot['thought']));
            $this->addChild($hideThinking ? $this->thinkingLabel : $this->thought);
        }
        if ($snapshot['text'] !== '') {
            if ($snapshot['thought'] !== '') {
                $this->addChild(new Spacer(1));
            }
            $this->answer->setText(rtrim($snapshot['text']));
            $this->addChild($this->answer);
        }
    }
}
