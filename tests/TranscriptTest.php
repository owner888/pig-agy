<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\Agent\AgentToolResult;
use Pig\Ai\TextContent;
use Pig\CodingAgent\CodingAgent;
use Pig\CodingAgent\Extensions\ToolRenderResultOptions;
use Pig\CodingAgent\Session\CustomMessage;
use Pig\CodingAgent\Test\GlobalThemeFixture;
use Pig\CodingAgent\Theme\Themes;
use Pig\CodingAgent\Tools\Shell;
use PigAgy\AcpContextUsage;
use PigAgy\AcpLiveView;
use PigAgy\AcpTranscript;
use PigAgy\AcpTranscriptRenderer;

final class TranscriptTest extends TestCase
{
    use GlobalThemeFixture;

    public function testDisplayRecordRendersToolCardsWithoutEnteringTheModelContext(): void
    {
        $this->setUpGlobalTheme();
        try {
            $record = new AcpTranscript('Read sample.txt', 'fixture-model', 'high', 'auto', 1);
            $record->update(['sessionUpdate' => 'agent_thought_chunk', 'content' => ['text' => 'Visible reasoning']]);
            $record->update(['sessionUpdate' => 'tool_call', 'toolCallId' => 'native', 'title' => 'Native observation', 'status' => 'in_progress', 'rawInput' => ['private' => 'not persisted']]);
            $record->update(['sessionUpdate' => 'tool_call_update', 'toolCallId' => 'native', 'status' => 'completed']);
            $record->update(['sessionUpdate' => 'tool_call', 'toolCallId' => 'mcp', 'title' => 'Run mcp_pig-tools_read']);
            $id = $record->hostStart('read', ['path' => 'sample.txt']);
            $record->hostRunning($id);
            self::assertContains('[in_progress] pig: read', $record->previewLines());
            $record->hostFinished($id, new AgentToolResult([new TextContent('Fixture payload')]), 12);
            $record->update(['sessionUpdate' => 'tool_call_update', 'toolCallId' => 'mcp', 'status' => 'completed']);
            $record->update(['sessionUpdate' => 'agent_message_chunk', 'content' => ['text' => 'Final ']]);
            $record->update(['sessionUpdate' => 'agent_message_chunk', 'content' => ['text' => '**reply**']]);
            $record->update(['sessionUpdate' => 'tool_call', 'toolCallId' => 'unfinished', 'title' => 'Still pending']);
            $snapshot = $record->snapshot('cancelled', AcpContextUsage::fromUpdate(['used' => 1200, 'size' => 200000]));
            self::assertSame(['agy', 'pig', 'agy'], array_column($snapshot['tools'], 'source'));
            self::assertSame(['completed', 'completed', 'incomplete'], array_column($snapshot['tools'], 'status'));
            self::assertSame('Final **reply**', $snapshot['text']);
            self::assertStringNotContainsString('not persisted', json_encode($snapshot, JSON_THROW_ON_ERROR));
            $message = new CustomMessage(AcpTranscriptRenderer::TYPE, [], true, $snapshot);
            self::assertSame([], CodingAgent::toLlm([$message]));
            $component = AcpTranscriptRenderer::render($message, new ToolRenderResultOptions(expanded: true), Themes::theme());
            self::assertNotNull($component);
            $rendered = Shell::sanitize(implode("\n", $component->render(100)));
            foreach (['Antigravity', 'auto', 'ACP context: 1,200/200,000', 'Read sample.txt', '1 image attachment(s)', 'Visible reasoning', 'pig/read', 'Fixture payload', 'Native observation', 'Final reply', 'Stopped: cancelled'] as $text) {
                self::assertStringContainsString($text, $rendered);
            }
        } finally {
            $this->tearDownGlobalTheme();
        }
    }

    public function testLiveNativeComponentsUpdateTheSameToolCardAndMarkdown(): void
    {
        $this->setUpGlobalTheme();
        try {
            $record = new AcpTranscript('fixture', null, null);
            $view = new AcpLiveView();
            $record->update(['sessionUpdate' => 'agent_thought_chunk', 'content' => ['text' => 'Visible live thought']]);
            $id = $record->hostStart('read', ['path' => 'sample.txt']);
            $record->hostRunning($id);
            $view->update($record->liveSnapshot(), expanded: true, hideThinking: false);
            $before = Shell::sanitize(implode("\n", $view->render(100)));
            self::assertStringContainsString('Visible live thought', $before);
            self::assertStringContainsString('pig/read', $before);
            self::assertStringContainsString('in_progress', $before);
            $record->hostFinished($id, new AgentToolResult([new TextContent('Fixture tool output')]), 15);
            $record->update(['sessionUpdate' => 'agent_message_chunk', 'content' => ['text' => '**Live answer**']]);
            $view->update($record->liveSnapshot(), expanded: true, hideThinking: true);
            $after = Shell::sanitize(implode("\n", $view->render(100)));
            self::assertStringNotContainsString('Visible live thought', $after);
            self::assertStringContainsString('Fixture tool output', $after);
            self::assertStringContainsString('completed', $after);
            self::assertStringContainsString('Live answer', $after);
            self::assertSame(1, substr_count($after, 'pig/read'));
        } finally {
            $this->tearDownGlobalTheme();
        }
    }

    public function testRejectedHostPermissionIsNotReportedAsAnExecution(): void
    {
        $record = new AcpTranscript('fixture', null, null);
        $record->update(['sessionUpdate' => 'tool_call', 'toolCallId' => 'mcp', 'title' => 'Run mcp_pig-tools_codemode']);
        $record->permissionRejected(['title' => 'Run mcp_pig-tools_codemode', 'rawInput' => ['code' => 'return "fixture";']]);
        $record->update(['sessionUpdate' => 'tool_call_update', 'toolCallId' => 'mcp', 'status' => 'failed']);
        $tools = $record->snapshot('end_turn')['tools'];
        self::assertCount(1, $tools);
        self::assertSame('denied', $tools[0]['status']);
        self::assertNull($tools[0]['durationMs']);
        self::assertSame('ACP permission denied before host execution', $tools[0]['output']);
    }
}
