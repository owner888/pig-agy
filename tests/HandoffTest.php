<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Agent\AgentState;
use Pig\Ai\Api;
use Pig\Ai\AssistantMessage;
use Pig\Ai\Context;
use Pig\Ai\DoneEvent;
use Pig\Ai\Model;
use Pig\Ai\SimpleStreamOptions;
use Pig\Ai\StopReason;
use Pig\Ai\SystemMessage;
use Pig\Ai\TextContent;
use Pig\Ai\ThinkingContent;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\TranscriptContext;
use Pig\Ai\Usage;
use Pig\Ai\UserMessage;
use Pig\Ai\Utils\AssistantMessageEventStream;
use Pig\Async\Async;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\ExtensionUi;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\CustomMessage;
use PigAgy\AcpHandoff;

final class HandoffTest extends TestCase
{
    private function context(ExtensionUi $ui): ExtensionContext
    {
        $model = new Model('fixture', 'Fixture model', Api::AnthropicMessages, 'anthropic', 'http://localhost:0', 200000, 16000);
        $answer = new AssistantMessage([new ThinkingContent('private reasoning'), new TextContent('Completed fixture implementation.')], $model->api, $model->provider, $model->id, new Usage(), StopReason::Stop);
        $agent = new Agent(new AgentOptions(initialState: new AgentState(model: $model, messages: [
            new SystemMessage('private system prompt'),
            new UserMessage('Implement the fixture feature.'),
            $answer,
            new ToolResultMessage('fixture-call', 'read', [new TextContent('bulk tool result not in handoff')]),
            new CustomMessage('agy-transcript', [], true, ['text' => 'private ACP display record']),
        ])));
        $store = \Pig\CodingAgent\Session\SessionManager::previewOf(sys_get_temp_dir(), $agent->state->messages);
        return new ExtensionContext(sys_get_temp_dir(), store: $store, model: $model, ui: $ui, hasUi: true, session: new AgentSession($agent, sys_get_temp_dir(), $store));
    }

    private static function answer(Model $model, string $text): AssistantMessageEventStream
    {
        $stream = new AssistantMessageEventStream();
        $stream->push(new DoneEvent(StopReason::Stop, new AssistantMessage([new TextContent($text)], $model->api, $model->provider, $model->id, new Usage(), StopReason::Stop)));
        $stream->end();
        return $stream;
    }

    public function testSummaryUsesCurrentPigModelAndOnlyReviewedTextIsSubmitted(): void
    {
        $ui = $this->createStub(ExtensionUi::class);
        $ui->method('editor')->willReturnCallback(static function (string $title, string $draft): string {
            self::assertStringContainsString('Draft handoff', $draft);
            self::assertStringNotContainsString('different conversation branch', $draft);
            return 'Reviewed handoff: continue the fixture implementation.';
        });
        $ui->method('select')->willReturnCallback(static function (string $title, array $choices): string {
            self::assertSame(['Cancel', 'Send reviewed handoff'], $choices);
            return 'Send reviewed handoff';
        });
        $ctx = $this->context($ui);
        $before = $ctx->sessionManager->buildSessionProjection();
        $submitted = [];
        $handoff = new AcpHandoff(new ExtensionApi());
        $result = Async::run(static function () use ($handoff, $ctx, &$submitted): bool {
            return $handoff->run($ctx, static function (string $text, ExtensionContext $context) use (&$submitted): void { $submitted[] = $text; }, static function (Model $model, Context|TranscriptContext $summaryContext, SimpleStreamOptions $options) use ($ctx): AssistantMessageEventStream {
                self::assertSame($ctx->model, $model);
                $serialized = json_encode($summaryContext->messages, JSON_THROW_ON_ERROR);
                self::assertStringContainsString('Implement the fixture feature.', $serialized);
                self::assertStringContainsString('Completed fixture implementation.', $serialized);
                self::assertStringNotContainsString('private system prompt', $serialized);
                self::assertStringNotContainsString('private reasoning', $serialized);
                self::assertStringNotContainsString('bulk tool result not in handoff', $serialized);
                self::assertStringNotContainsString('private ACP display record', $serialized);
                return self::answer($model, 'Draft handoff');
            });
        });
        self::assertTrue($result);
        self::assertSame(['Reviewed handoff: continue the fixture implementation.'], $submitted);
        self::assertEquals($before, $ctx->sessionManager->buildSessionProjection());
        self::assertFalse($handoff->isBusy());
    }

    public function testClosingEditorOrRejectingSendDoesNotStartAcp(): void
    {
        foreach ([null, 'Reviewed but not sent'] as $editorResult) {
            $ui = $this->createStub(ExtensionUi::class);
            $ui->method('editor')->willReturn($editorResult);
            $ui->method('select')->willReturn('Cancel');
            $ctx = $this->context($ui);
            $handoff = new AcpHandoff(new ExtensionApi());
            $result = Async::run(static fn (): bool => $handoff->run($ctx, static fn () => throw new LogicException('Must not submit unapproved handoff'), static fn (Model $model) => self::answer($model, 'Draft')));
            self::assertFalse($result);
            self::assertFalse($handoff->isBusy());
        }
    }

    public function testCancellationWhileGeneratingDoesNotSendOrReview(): void
    {
        $ui = $this->createStub(ExtensionUi::class);
        $ui->method('editor')->willReturnCallback(static fn () => throw new LogicException('Must not open editor after cancellation'));
        $ctx = $this->context($ui);
        $handoff = new AcpHandoff(new ExtensionApi());
        $result = Async::run(static fn (): bool => $handoff->run($ctx, static fn () => throw new LogicException('Must not submit cancelled handoff'), static function (Model $model) use ($handoff): AssistantMessageEventStream {
            $handoff->cancel();
            return self::answer($model, 'Draft');
        }));
        self::assertFalse($result);
        self::assertFalse($handoff->isBusy());
    }
}
