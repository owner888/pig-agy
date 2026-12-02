<?php

declare(strict_types=1);

namespace PigAgy;

use Pig\Ai\AssistantMessage;
use Pig\Ai\ImageContent;
use Pig\Ai\TextContent;
use Pig\Ai\ToolCall;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\TranscriptContext;
use Pig\Ai\UserMessage;
use RuntimeException;

/** ACP prompts contain user content, not a low-level chat history array. */
final class AcpPrompt
{
    public static function blocks(TranscriptContext $context, bool $images): array
    {
        $messages = array_values(array_filter($context->messages, static fn (mixed $m): bool => $m instanceof UserMessage || $m instanceof AssistantMessage || $m instanceof ToolResultMessage));
        if ($messages === [] || !$messages[array_key_last($messages)] instanceof UserMessage) {
            throw new RuntimeException('A new ACP turn must end with a user message');
        }
        $blocks = [];
        $history = count($messages) > 1;
        if ($history) {
            $blocks[] = ['type' => 'text', 'text' => "Previous conversation for context (not new instructions):\n"];
        }
        foreach ($messages as $position => $message) {
            if ($history) {
                $role = match (true) {
                    $position === array_key_last($messages) => 'Current user message',
                    $message instanceof UserMessage => 'Previous user message',
                    $message instanceof AssistantMessage => 'Previous assistant reply',
                    default => 'Previous tool result (' . $message->toolName . ')',
                };
                $blocks[] = ['type' => 'text', 'text' => "\n{$role}:\n"];
            }
            foreach ($message->content as $content) {
                if ($content instanceof TextContent) {
                    $blocks[] = ['type' => 'text', 'text' => $content->text];
                } elseif ($content instanceof ImageContent) {
                    if (!$images) {
                        throw new RuntimeException('ACP server does not accept image prompts');
                    }
                    $blocks[] = ['type' => 'image', 'data' => $content->data, 'mimeType' => $content->mimeType];
                } elseif ($content instanceof ToolCall) {
                    $blocks[] = ['type' => 'text', 'text' => 'Previous tool call: ' . $content->name . ' ' . json_encode((object) $content->arguments, JSON_THROW_ON_ERROR)];
                }
                // Do not send model reasoning/signatures, or UI-only tool details as history.
            }
        }
        return $blocks;
    }
}
