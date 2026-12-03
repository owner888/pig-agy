<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Agent\AgentToolResult;
use Pig\Ai\ImageContent;
use Pig\Ai\TextContent;
use Pig\CodingAgent\CodingAgent;
use Pig\CodingAgent\Extensions\CustomToolSet;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Extensions\LoadedExtension;
use Pig\CodingAgent\Extensions\RegisteredTool;
use Pig\CodingAgent\Extensions\ToolDefinition;
use Pig\CodingAgent\Extensions\ToolRenderResultOptions;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\CustomMessage;
use Pig\CodingAgent\Test\GlobalThemeFixture;
use Pig\CodingAgent\Theme\Themes;
use Pig\CodingAgent\Tools\Shell;
use Pig\CodingAgent\Tools\ToolLoadout;
use Pig\Tui\Components\Text;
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
            $record->hostFinished($id, new AgentToolResult([new TextContent('Fixture payload')]), 12);
            self::assertSame(['Visible reasoning'], $record->previewLines(), 'the live widget shows the answer text, not a second tool list');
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
            foreach (['Read sample.txt', '1 image attachment(s)', 'Visible reasoning', 'read sample.txt', 'Fixture payload', 'Native observation', 'Final reply', 'Stopped: cancelled'] as $text) {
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
            self::assertStringStartsWith("\n", implode("\n", $view->render(100)), 'the live answer keeps the blank line a finished one has');
            self::assertStringContainsString('Visible live thought', $before);
            self::assertStringContainsString('read sample.txt', $before);
            self::assertSame('in_progress', $record->liveSnapshot()['tools'][$id]['status']);
            $record->hostFinished($id, new AgentToolResult([new TextContent('Fixture tool output')]), 15);
            $record->update(['sessionUpdate' => 'agent_message_chunk', 'content' => ['text' => '**Live answer**']]);
            $view->update($record->liveSnapshot(), expanded: true, hideThinking: true);
            $after = Shell::sanitize(implode("\n", $view->render(100)));
            self::assertStringNotContainsString('Visible live thought', $after);
            self::assertStringContainsString('Fixture tool output', $after);
            self::assertSame('completed', $record->liveSnapshot()['tools'][$id]['status']);
            self::assertStringContainsString('Live answer', $after);
            self::assertSame(1, substr_count($after, 'read sample.txt'));
        } finally {
            $this->tearDownGlobalTheme();
        }
    }

    public function testRegisteredNativeRendererReceivesOriginalArgumentsImagesAndDetails(): void
    {
        $this->setUpGlobalTheme();
        try {
            $api = new ExtensionApi(sys_get_temp_dir(), 'fixture.php');
            $definition = new ToolDefinition('fixture_render', 'Fixture renderer', 'Render original tool result', [
                'type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text'],
            ], static function (string $id, array $args, ?Closure $onUpdate): AgentToolResult {
                $onUpdate?->__invoke(new AgentToolResult([new TextContent('partial')], ['marker' => 'partial detail']));
                return new AgentToolResult([new TextContent('original payload'), new ImageContent('aW1hZ2UtZml4dHVyZQ==', 'image/png')], ['marker' => 'original detail']);
            }, renderCall: static fn (array $args) => new Text('Native call: ' . $args['text'], 0, 0),
                renderResult: static fn (AgentToolResult $result, ToolRenderResultOptions $options) => new Text('Native result: ' . $result->details['marker'] . ' blocks=' . count($result->content) . ($options->partial ? ' partial' : ''), 0, 0));
            $runner = new ExtensionRunner([new LoadedExtension('fixture.php', 'fixture.php', $api->name, $api)]);
            $agent = new Agent(new AgentOptions(streamFn: static fn () => throw new LogicException('No model request')));
            $loadout = new ToolLoadout($agent, sys_get_temp_dir(), [], new CustomToolSet([new RegisteredTool('fixture.php', 'fixture.php', $definition)]), $runner);
            $loadout->apply();
            $session = new AgentSession($agent, sys_get_temp_dir(), null, null, $runner, loadout: $loadout);
            $runner->wire($session, null);
            $factory = static fn (string $name, array $args, int $pad) => $api->createToolExecutionComponent($name, $args, $pad);
            $record = new AcpTranscript('fixture', null, null);
            $id = $record->hostStart('fixture_render', ['text' => 'actual argument']);
            $record->hostRunning($id);
            $view = new AcpLiveView($factory);
            $result = $session->executeTool('fixture_render', ['text' => 'actual argument'], onUpdate: static function (AgentToolResult $partial) use ($record, $id, $view): void {
                $record->hostProgress($id, $partial);
                $view->update($record->liveSnapshot(), expanded: true, hideThinking: false);
                $rendered = Shell::sanitize(implode("\n", $view->render(100)));
                self::assertStringContainsString('Native result: partial detail blocks=1 partial', $rendered);
            });
            $record->hostFinished($id, $result, 10);
            $snapshot = $record->snapshot('end_turn');
            self::assertSame(['text' => 'actual argument'], $snapshot['tools'][0]['arguments']);
            self::assertSame('aW1hZ2UtZml4dHVyZQ==', $snapshot['tools'][0]['result']['content'][1]['data']);
            $component = AcpTranscriptRenderer::render(new CustomMessage(AcpTranscriptRenderer::TYPE, [], true, $snapshot), new ToolRenderResultOptions(expanded: true), Themes::theme(), $factory);
            $rendered = Shell::sanitize(implode("\n", $component->render(100)));
            self::assertStringContainsString('Native call: actual argument', $rendered);
            self::assertStringContainsString('Native result: original detail blocks=2', $rendered);
        } finally {
            $this->tearDownGlobalTheme();
        }
    }

    public function testADisplayOnlyTurnIsDrawnAsAnyOtherModelsTurn(): void
    {
        $this->setUpGlobalTheme();
        try {
            $prompt = new CustomMessage(AcpTranscriptRenderer::TYPE, [], details: [
                'phase' => 'prompt', 'prompt' => 'fixture question', 'text' => '', 'model' => 'fixture-model',
                'thinking' => 'high', 'mode' => 'auto', 'inputImages' => 0,
                'displayMessage' => ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'fixture question']], 'replayOnly' => true],
            ]);
            $draw = static fn (CustomMessage $message): string => Shell::sanitize(implode("\n", AcpTranscriptRenderer::render($message, new ToolRenderResultOptions(expanded: true), Themes::theme())->render(100)));
            $asked = $draw($prompt);
            self::assertStringContainsString('fixture question', $asked);
            self::assertStringNotContainsString('You', $asked);
            self::assertStringNotContainsString('Antigravity', $asked);

            $reply = new CustomMessage(AcpTranscriptRenderer::TYPE, [], details: [
                'phase' => 'reply', 'prompt' => 'fixture question', 'text' => 'fixture answer',
                'thought' => 'fixture reasoning', 'model' => 'fixture-model', 'thinking' => 'high', 'mode' => 'auto',
                'stopReason' => 'end_turn',
                'displayMessage' => ['role' => 'assistant', 'content' => [['type' => 'thinking', 'thinking' => 'fixture reasoning'], ['type' => 'text', 'text' => 'fixture answer']]],
            ]);
            $answered = $draw($reply);
            self::assertStringContainsString('fixture answer', $answered);
            self::assertStringContainsString('fixture reasoning', $answered);
            self::assertStringNotContainsString('Antigravity reply', $answered);
            self::assertStringNotContainsString('ACP context:', $answered);
            self::assertStringNotContainsString('Antigravity', $answered);
        } finally {
            $this->tearDownGlobalTheme();
        }
    }

    public function testUnifiedLifecycleForwardsOriginalResultsAndKeepsReplySeparate(): void
    {
        $events = [];
        $renderer = $this->createStub(\Pig\CodingAgent\ToolExecutionRenderer::class);
        foreach (['start', 'update', 'finish'] as $method) {
            $renderer->method($method)->willReturnCallback(static function ($event) use (&$events): void { $events[] = $event; });
        }
        $record = new AcpTranscript('fixture question', 'fixture-model', null, renderer: $renderer);
        // ACP may identify an MCP observation only in a later update.
        $record->update(['sessionUpdate' => 'tool_call', 'toolCallId' => 'late', 'title' => 'Pending native step']);
        $record->update(['sessionUpdate' => 'tool_call_update', 'toolCallId' => 'late', 'title' => 'Run mcp_pig-tools_read']);
        $id = $record->hostStart('read', ['path' => 'sample.txt']);
        $partial = new AgentToolResult([new TextContent('partial')], ['progress' => 0.5]);
        $final = new AgentToolResult([new TextContent('actual result'), new ImageContent('aW1hZ2U=', 'image/png')], ['marker' => 'actual details']);
        $record->hostProgress($id, $partial);
        self::assertSame([], $record->liveSnapshot()['tools']);
        $record->hostFinished($id, $final, 15);
        $record->update(['sessionUpdate' => 'agent_message_chunk', 'content' => ['text' => 'fixture answer']]);
        $snapshot = $record->snapshot('end_turn');
        $record->finishPending();
        self::assertCount(3, $events);
        self::assertSame($partial, $events[1]->partialResult);
        self::assertSame($final, $events[2]->result);
        self::assertSame(15, $events[2]->durationMs);
        self::assertTrue($snapshot['nativeCards']);
        self::assertSame([], AcpTranscript::replyRecord($snapshot)['tools']);
        self::assertSame('fixture answer', AcpTranscript::replyRecord($snapshot)['displayMessage']['content'][0]['text']);
        self::assertTrue($record->promptRecord()['displayMessage']['replayOnly']);
        self::assertSame([], CodingAgent::toLlm([new CustomMessage(AcpTranscriptRenderer::TYPE, [], details: AcpTranscript::replyRecord($snapshot))]));
    }

    public function testDisplayFailureDoesNotChangeTheActualToolResult(): void
    {
        $renderer = $this->createStub(\Pig\CodingAgent\ToolExecutionRenderer::class);
        $renderer->method('finish')->willThrowException(new RuntimeException('fixture display failure'));
        $record = new AcpTranscript('fixture', null, null, renderer: $renderer);
        $id = $record->hostStart('read', ['path' => 'sample.txt']);
        $record->hostFinished($id, new AgentToolResult([new TextContent('actual payload')]), 3);
        $snapshot = $record->snapshot('end_turn');
        self::assertSame(['fixture display failure'], $record->renderProblems());
        self::assertArrayNotHasKey('nativeCards', $snapshot);
        self::assertSame('actual payload', $snapshot['tools'][0]['result']['content'][0]['text']);
        self::assertSame('completed', $snapshot['tools'][0]['status']);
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
        self::assertSame('ACP permission denied before host execution', $tools[0]['result']['content'][0]['text']);
    }
}
