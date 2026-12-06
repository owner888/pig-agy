<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Agent\AgentToolResult;
use Pig\Agent\ToolExecutionEndEvent;
use Pig\Agent\ToolExecutionStartEvent;
use Pig\Agent\ToolExecutionUpdateEvent;
use Pig\Ai\ImageContent;
use Pig\Ai\TextContent;
use Pig\CodingAgent\CodingAgent;
use Pig\CodingAgent\Extensions\CustomToolSet;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Extensions\LoadedExtension;
use Pig\CodingAgent\Extensions\RegisteredTool;
use Pig\CodingAgent\Extensions\ToolDefinition;
use Pig\CodingAgent\Extensions\MessageRenderOptions;
use Pig\CodingAgent\Extensions\ToolRenderResultOptions;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\CustomMessage;
use Pig\CodingAgent\Session\SessionCodec;
use Pig\CodingAgent\Test\GlobalThemeFixture;
use Pig\CodingAgent\Theme\Themes;
use Pig\CodingAgent\ToolExecutionRenderer;
use Pig\CodingAgent\Tools\Shell;
use Pig\CodingAgent\Tools\ToolLoadout;
use Pig\Tui\Components\Text;
use PigAgy\AcpLiveView;
use PigAgy\AcpTranscript;
use PigAgy\AcpTranscriptRenderer;

final class TranscriptTest extends TestCase
{
    use GlobalThemeFixture;

    public function testHistoricalDisplayRecordRendersWithoutEnteringModelContext(): void
    {
        $this->setUpGlobalTheme();
        try {
            // A record from the former host integration, read as data only.
            $snapshot = ['prompt' => 'Read sample.txt', 'text' => 'Final **reply**', 'thought' => 'Visible reasoning', 'inputImages' => 1, 'stopReason' => 'cancelled', 'tools' => [
                ['source' => 'pig', 'name' => 'read', 'status' => 'completed', 'arguments' => ['path' => 'sample.txt'], 'result' => ['content' => [['type' => 'text', 'text' => 'Fixture payload']]], 'durationMs' => 12],
                ['source' => 'agy', 'name' => 'Native observation', 'status' => 'completed'],
            ]];
            $message = new CustomMessage(AcpTranscriptRenderer::TYPE, [], true, $snapshot);
            self::assertSame([], CodingAgent::toLlm([$message]));
            $component = AcpTranscriptRenderer::render($message, new MessageRenderOptions(expanded: true), Themes::theme());
            self::assertNotNull($component);
            $rendered = Shell::sanitize(implode("\n", $component->render(100)));
            foreach (['Read sample.txt', '1 image attachment(s)', 'Visible reasoning', 'read sample.txt', 'Fixture payload', 'Native observation', 'Final reply', 'Stopped: cancelled'] as $text) {
                self::assertStringContainsString($text, $rendered);
            }
        } finally {
            $this->tearDownGlobalTheme();
        }
    }

    public function testLiveViewContainsOnlyNativeProseAndHonoursHiddenThinking(): void
    {
        $this->setUpGlobalTheme();
        try {
            $record = new AcpTranscript('fixture', null, null, $this->createStub(ToolExecutionRenderer::class));
            $view = new AcpLiveView();
            // Before the first streamed chunk, the live view says the Agent is still working.
            $view->update(['text' => '', 'thought' => ''], hideThinking: false);
            self::assertStringContainsString('Waiting for Antigravity', Shell::sanitize(implode("
", $view->render(100))));
            self::assertSame(['Waiting for Antigravity…'], $record->previewLines());
            $record->update(['sessionUpdate' => 'agent_thought_chunk', 'content' => ['text' => 'Visible live thought']]);
            $view->update($record->liveSnapshot(), hideThinking: false);
            self::assertStringStartsWith("\n", implode("\n", $view->render(100)));
            self::assertStringContainsString('Visible live thought', Shell::sanitize(implode("\n", $view->render(100))));
            $record->update(['sessionUpdate' => 'agent_message_chunk', 'content' => ['text' => '**Live answer**']]);
            $view->update($record->liveSnapshot(), hideThinking: true);
            $after = Shell::sanitize(implode("\n", $view->render(100)));
            self::assertStringNotContainsString('Visible live thought', $after);
            self::assertStringContainsString('Live answer', $after);
        } finally {
            $this->tearDownGlobalTheme();
        }
    }

    public function testHistoricalNativeRendererReceivesOriginalArgumentsImagesAndDetailsWithoutExecution(): void
    {
        $this->setUpGlobalTheme();
        try {
            $api = new ExtensionApi(sys_get_temp_dir(), 'fixture.php');
            $definition = new ToolDefinition('fixture_render', 'Fixture renderer', 'Render stored result', ['type' => 'object'],
                static fn () => throw new LogicException('Historical display must not execute a tool'),
                renderCall: static fn (array $args) => new Text('Native call: ' . $args['text'], 0, 0),
                renderResult: static fn (AgentToolResult $result, ToolRenderResultOptions $options, $theme, \Pig\CodingAgent\Extensions\ToolRenderContext $context) => new Text('Native result: ' . $result->details['marker'] . ' blocks=' . count($result->content) . ' id=' . $context->toolCallId, 0, 0));
            $runner = new ExtensionRunner([new LoadedExtension('fixture.php', 'fixture.php', 'fixture', $api)]);
            $agent = new Agent(new AgentOptions(streamFn: static fn () => throw new LogicException('No model request')));
            $loadout = new ToolLoadout($agent, sys_get_temp_dir(), [], new CustomToolSet([new RegisteredTool('fixture.php', 'fixture.php', $definition)]), $runner);
            $loadout->apply();
            $session = new AgentSession($agent, sys_get_temp_dir(), null, null, $runner, loadout: $loadout);
            $runner->wire($session, null);
            $factory = static fn (string $name, array $args, int $pad, ?string $id) => $api->createToolExecutionComponent($name, $args, $pad, $id);
            $snapshot = ['prompt' => 'fixture', 'text' => 'answer', 'tools' => [[
                'source' => 'pig', 'name' => 'fixture_render', 'toolCallId' => 'old-call', 'status' => 'completed', 'arguments' => ['text' => 'actual argument'],
                'result' => ['content' => SessionCodec::encodeContent([new TextContent('original payload'), new ImageContent('aW1hZ2UtZml4dHVyZQ==', 'image/png')]), 'details' => ['marker' => 'original detail']],
            ]]];
            $component = AcpTranscriptRenderer::render(new CustomMessage(AcpTranscriptRenderer::TYPE, [], true, $snapshot), new MessageRenderOptions(expanded: true), Themes::theme(), $factory);
            $rendered = Shell::sanitize(implode("\n", $component->render(100)));
            self::assertStringContainsString('Native call: actual argument', $rendered);
            self::assertStringContainsString('Native result: original detail blocks=2 id=old-call', $rendered);
            $session->dispose();
        } finally {
            $this->tearDownGlobalTheme();
        }
    }

    public function testTheCurrentDisplayRecordsUseTheNativeMessageComponents(): void
    {
        $this->setUpGlobalTheme();
        try {
            $record = new AcpTranscript('fixture question', 'fixture-model', null, $this->createStub(ToolExecutionRenderer::class));
            $record->update(['sessionUpdate' => 'agent_thought_chunk', 'content' => ['text' => 'fixture reasoning']]);
            $record->update(['sessionUpdate' => 'agent_message_chunk', 'content' => ['text' => 'fixture answer']]);
            $draw = static fn (array $details): string => Shell::sanitize(implode("\n", AcpTranscriptRenderer::render(new CustomMessage(AcpTranscriptRenderer::TYPE, [], details: $details), new MessageRenderOptions(expanded: true), Themes::theme())->render(100)));
            $asked = $draw($record->promptRecord());
            $answered = $draw(AcpTranscript::replyRecord($record->snapshot('end_turn')));
            self::assertStringContainsString('fixture question', $asked);
            self::assertStringContainsString('fixture reasoning', $answered);
            self::assertStringContainsString('fixture answer', $answered);
            self::assertStringNotContainsString('Antigravity', $asked . $answered);
        } finally {
            $this->tearDownGlobalTheme();
        }
    }

    public function testNativeObservationsRenderLiveOnceAndNeverCarryRawPayloads(): void
    {
        $events = [];
        $renderer = $this->createStub(ToolExecutionRenderer::class);
        foreach (['start', 'update', 'finish'] as $method) {
            $renderer->method($method)->willReturnCallback(static function ($event) use (&$events): void { $events[] = $event; });
        }
        $record = new AcpTranscript('fixture question', 'fixture-model', null, $renderer);
        $record->update(['sessionUpdate' => 'tool_call', 'toolCallId' => 'native', 'title' => 'Native observation', 'status' => 'in_progress', 'rawInput' => ['private' => 'not persisted']]);
        self::assertCount(2, $events, 'start and progress arrive while the native turn is active');
        self::assertInstanceOf(ToolExecutionStartEvent::class, $events[0]);
        self::assertSame([], $events[0]->arguments);
        self::assertInstanceOf(ToolExecutionUpdateEvent::class, $events[1]);
        $record->update(['sessionUpdate' => 'tool_call_update', 'toolCallId' => 'native', 'status' => 'completed', 'rawOutput' => 'not persisted']);
        $record->update(['sessionUpdate' => 'tool_call_update', 'toolCallId' => 'native', 'status' => 'completed']);
        self::assertCount(3, $events);
        self::assertInstanceOf(ToolExecutionEndEvent::class, $events[2]);
        self::assertStringNotContainsString('not persisted', json_encode($events, JSON_THROW_ON_ERROR));
        $record->update(['sessionUpdate' => 'tool_call', 'toolCallId' => 'unfinished', 'title' => 'Still pending']);
        $record->update(['sessionUpdate' => 'agent_message_chunk', 'content' => ['text' => 'fixture answer']]);
        $snapshot = $record->snapshot('end_turn');
        $record->finishPending();
        self::assertCount(6, $events);
        self::assertTrue($events[5]->isError);
        self::assertArrayNotHasKey('tools', $snapshot);
        $reply = AcpTranscript::replyRecord($snapshot);
        self::assertSame('fixture answer', $reply['displayMessage']['content'][0]['text']);
        self::assertTrue($record->promptRecord()['displayMessage']['replayOnly']);
        self::assertSame([], CodingAgent::toLlm([new CustomMessage(AcpTranscriptRenderer::TYPE, [], details: $reply)]));
    }

    public function testDisplayFailureDoesNotChangeTheNativeReply(): void
    {
        $renderer = $this->createStub(ToolExecutionRenderer::class);
        $renderer->method('finish')->willThrowException(new RuntimeException('fixture display failure'));
        $record = new AcpTranscript('fixture', null, null, $renderer);
        $record->update(['sessionUpdate' => 'tool_call', 'toolCallId' => 'native', 'title' => 'Native operation', 'status' => 'completed']);
        $record->update(['sessionUpdate' => 'agent_message_chunk', 'content' => ['text' => 'actual reply']]);
        self::assertSame('actual reply', $record->snapshot('end_turn')['text']);
        self::assertSame(['fixture display failure'], $record->renderProblems());
    }

    public function testRejectedNativePermissionIsAStatusOnlyObservation(): void
    {
        $events = [];
        $renderer = $this->createStub(ToolExecutionRenderer::class);
        foreach (['start', 'finish'] as $method) {
            $renderer->method($method)->willReturnCallback(static function ($event) use (&$events): void { $events[] = $event; });
        }
        $record = new AcpTranscript('fixture', null, null, $renderer);
        $record->permissionRejected(['toolCallId' => 'native', 'title' => 'Native operation', 'rawInput' => ['private' => 'not persisted']]);
        $record->update(['sessionUpdate' => 'tool_call_update', 'toolCallId' => 'native', 'status' => 'failed']);
        $record->finishPending();
        self::assertCount(2, $events);
        self::assertSame([], $events[0]->arguments);
        self::assertSame('Status: denied', $events[1]->result->content[0]->text);
        self::assertStringNotContainsString('not persisted', json_encode($events, JSON_THROW_ON_ERROR));
    }
}
