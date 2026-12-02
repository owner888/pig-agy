<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Agent\AgentState;
use Pig\Agent\AgentTool;
use Pig\Agent\AgentToolResult;
use Pig\Ai\Api;
use Pig\Ai\AssistantMessage;
use Pig\Ai\Model;
use Pig\Ai\SimpleStreamOptions;
use Pig\Ai\StopReason;
use Pig\Ai\SystemMessage;
use Pig\Ai\TextContent;
use Pig\Ai\ThinkingContent;
use Pig\Ai\Tool;
use Pig\Ai\ToolCall;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\TranscriptContext;
use Pig\Ai\UserMessage;
use Pig\Async\AbortController;
use Pig\Async\AbortSignal;
use Pig\Async\Async;
use Pig\CodingAgent\Extensions\CustomToolSet;
use Pig\CodingAgent\Extensions\Events\ToolCallEvent;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Extensions\LoadedExtension;
use Pig\CodingAgent\Extensions\RegisteredTool;
use Pig\CodingAgent\Extensions\Results\ToolCallEventResult;
use Pig\CodingAgent\Extensions\ToolDefinition;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Tools\ToolLoadout;
use Pig\Mcp\Transports\StdioTransport;
use PigAgy\AcpClient;
use PigAgy\AcpProvider;

final class ProviderTest extends TestCase
{
    private static function provider(): AcpProvider
    {
        return new AcpProvider(sys_get_temp_dir(), static fn (Closure $update): AcpClient => new AcpClient(new StdioTransport(PHP_BINARY, [__DIR__ . '/fixtures/fake-acp.php']), $update), 'gemini-api-key');
    }

    private static function model(): Model
    {
        return new Model('default', 'Fixture ACP', Api::Extension, 'agy', 'http://localhost:0', 200_000, 64_000);
    }

    private static function definition(): Tool
    {
        return new Tool('fixture_echo', 'Echo fixture text', ['type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text']]);
    }

    public function testConsumerOauthCannotBeUsedByTheProvider(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('explicit Gemini API or Agent Platform authentication');
        new AcpProvider(sys_get_temp_dir(), static fn () => throw new RuntimeException('Must not start a subprocess'), 'oauth-personal');
    }

    public function testRealAgentLoopExecutesMcpCallExactlyOnceAndContinuesOriginalPrompt(): void
    {
        Async::run(function (): void {
            $provider = self::provider();
            $model = self::model();
            $tool = new class implements AgentTool {
                public int $calls = 0;
                public function definition(): Tool
                {
                    return new Tool('fixture_echo', 'Echo fixture text', ['type' => 'object', 'properties' => ['text' => ['type' => 'string']], 'required' => ['text']]);
                }
                public function label(): string
                {
                    return 'Fixture echo';
                }
                public function execute(string $id, array $args, ?AbortSignal $signal = null, ?Closure $onUpdate = null): AgentToolResult
                {
                    $this->calls++;
                    return new AgentToolResult([new TextContent('pig executed: ' . $args['text'])], ['private' => 'not sent']);
                }
            };
            $agent = new Agent(new AgentOptions(
                initialState: new AgentState(systemPrompt: 'Fixture system prompt', model: $model, tools: [$tool]),
                apiKey: 'fixture',
                streamFn: static fn (Model $m, TranscriptContext $ctx, SimpleStreamOptions $opts) => $provider->stream($m, $ctx, $opts),
            ));
            $agent->sessionId = 'fixture-session-one';
            $agent->prompt('fixture-provider');
            $agent->waitForIdle()->await();
            self::assertNull($agent->state->error);
            self::assertSame(1, $tool->calls);
            $messages = array_values(array_filter($agent->state->messages, static fn ($m): bool => $m instanceof AssistantMessage || $m instanceof ToolResultMessage));
            self::assertCount(3, $messages);
            self::assertSame(StopReason::ToolUse, $messages[0]->stopReason);
            self::assertInstanceOf(ThinkingContent::class, $messages[0]->content[0]);
            self::assertInstanceOf(ToolCall::class, $messages[0]->content[1]);
            self::assertSame($messages[0]->content[1]->id, $messages[1]->toolCallId);
            self::assertSame('pig executed: 你好', $messages[2]->content[0]->text);
            self::assertSame(StopReason::Stop, $messages[2]->stopReason);
        });
    }

    public function testProviderToolCallObeysTheRealPermissionHook(): void
    {
        Async::run(function (): void {
            $provider = self::provider();
            $model = self::model();
            $api = new ExtensionApi('.', 'fixture.php');
            $api->on('tool_call', static fn (ToolCallEvent $event) => new ToolCallEventResult(block: true, reason: 'fixture blocked by host'));
            $runner = new ExtensionRunner([new LoadedExtension('fixture.php', 'fixture.php', $api->name, $api)]);
            $agent = new Agent(new AgentOptions(
                initialState: new AgentState(systemPrompt: 'Fixture', model: $model),
                apiKey: 'fixture',
                streamFn: static fn (Model $m, TranscriptContext $ctx, SimpleStreamOptions $opts) => $provider->stream($m, $ctx, $opts),
            ));
            $calls = 0;
            $def = self::definition();
            $custom = new CustomToolSet([new RegisteredTool('fixture.php', 'fixture.php', new ToolDefinition(
                $def->name, 'Echo', $def->description, $def->parameters,
                static function () use (&$calls): AgentToolResult {
                    $calls++;
                    return new AgentToolResult([new TextContent('must not execute')]);
                },
            ))]);
            $loadout = new ToolLoadout($agent, sys_get_temp_dir(), [], $custom, $runner);
            $loadout->apply();
            $session = new AgentSession($agent, sys_get_temp_dir(), null, null, $runner, loadout: $loadout);
            $agent->sessionId = 'fixture-gated';
            $agent->prompt('fixture-provider');
            $agent->waitForIdle()->await();
            self::assertNull($agent->state->error);
            self::assertSame(0, $calls);
            $messages = array_values(array_filter($agent->state->messages, static fn ($m): bool => $m instanceof AssistantMessage || $m instanceof ToolResultMessage));
            self::assertCount(3, $messages);
            self::assertTrue($messages[1]->isError);
            self::assertStringContainsString('fixture blocked by host', $messages[2]->content[0]->text);
        });
    }

    public function testMissingApiAuthenticationDoesNotFallBackToPersonalOauth(): void
    {
        Async::run(function (): void {
            $provider = new AcpProvider(sys_get_temp_dir(), static fn (Closure $update): AcpClient => new AcpClient(new StdioTransport(PHP_BINARY, [__DIR__ . '/fixtures/fake-acp.php']), $update), 'agent-platform');
            $message = $provider->stream(self::model(), new TranscriptContext([new UserMessage('fixture-provider')]), new SimpleStreamOptions(sessionId: 'no-auth'))->result()->await();
            self::assertSame(StopReason::Error, $message->stopReason);
            self::assertStringContainsString('does not advertise the requested API authentication method', $message->errorMessage);
        });
    }

    public function testMismatchedToolResultCancelsTheTurnInsteadOfReplayingThePrompt(): void
    {
        Async::run(function (): void {
            $provider = self::provider();
            $model = self::model();
            $messages = [new SystemMessage('fixture', toolsAdded: [self::definition()]), new UserMessage('fixture-provider')];
            $opts = new SimpleStreamOptions(sessionId: 'mismatch');
            $first = $provider->stream($model, new TranscriptContext($messages), $opts)->result()->await();
            self::assertSame(StopReason::ToolUse, $first->stopReason);
            $bad = new ToolResultMessage('different-id', 'fixture_echo', [new TextContent('must not reach ACP')]);
            $failure = $provider->stream($model, new TranscriptContext([...$messages, $first, $bad]), $opts)->result()->await();
            self::assertSame(StopReason::Error, $failure->stopReason);
            self::assertStringContainsString('does not match', $failure->errorMessage);
        });
    }

    public function testAbortedParkedTurnCannotAcceptAResult(): void
    {
        Async::run(function (): void {
            $provider = self::provider();
            $model = self::model();
            $abort = new AbortController();
            $opts = new SimpleStreamOptions(sessionId: 'abort', signal: $abort->signal);
            $messages = [new SystemMessage('fixture', toolsAdded: [self::definition()]), new UserMessage('fixture-provider')];
            $first = $provider->stream($model, new TranscriptContext($messages), $opts)->result()->await();
            self::assertSame(StopReason::ToolUse, $first->stopReason);
            $abort->abort('test cancel');
            $call = $first->content[1];
            $result = new ToolResultMessage($call->id, $call->name, [new TextContent('late tool response')]);
            $failed = $provider->stream($model, new TranscriptContext([...$messages, $first, $result]), $opts)->result()->await();
            self::assertSame(StopReason::Aborted, $failed->stopReason);
        });
    }
}
