<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Ai\ImageContent;
use Pig\CodingAgent\Extensions\Events\InputEvent;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\ExtensionUi;
use Pig\CodingAgent\Session\AgentSession;
use PigAgy\AcpInputRouter;

final class InputRouterTest extends TestCase
{
    public function testOnlyExplicitInteractiveModeRoutesRawUserInput(): void
    {
        $router = new AcpInputRouter();
        $agent = new Agent(new AgentOptions(streamFn: static fn () => throw new LogicException('No model should run in router test')));
        $session = new AgentSession($agent, sys_get_temp_dir());
        $idle = true;
        $status = [];
        $notices = [];
        $ui = $this->createStub(ExtensionUi::class);
        $ui->method('setStatus')->willReturnCallback(static function (string $key, ?string $value) use (&$status): void { $status[$key] = $value; });
        $ui->method('notify')->willReturnCallback(static function (string $message) use (&$notices): void { $notices[] = $message; });
        $ctx = new ExtensionContext(sys_get_temp_dir(), isIdle: static function () use (&$idle): bool { return $idle; }, ui: $ui, hasUi: true, session: $session);
        $received = [];
        $chat = static function (string $text, ExtensionContext $context, array $images) use (&$received): void { $received[] = [$text, $images]; };
        self::assertSame('continue', $router->handle(new InputEvent('normal'), $ctx, $chat)->action);
        $router->enable($ctx);
        self::assertSame('Input → Antigravity', $status['agy-route']);
        $image = new ImageContent('aW1hZ2UtZml4dHVyZQ==', 'image/png');
        self::assertSame('handled', $router->handle(new InputEvent("  raw text\n", [$image]), $ctx, $chat)->action);
        self::assertSame([["  raw text\n", [$image]]], $received);
        self::assertSame('continue', $router->handle(new InputEvent('/review file'), $ctx, $chat)->action);
        self::assertSame('continue', $router->handle(new InputEvent('background', source: 'extension'), $ctx, $chat)->action);
        self::assertSame('handled', $router->handle(new InputEvent('RPC text', source: 'rpc'), $ctx, $chat)->action);
        self::assertCount(2, $received);
        $idle = false;
        self::assertSame('handled', $router->handle(new InputEvent('queued', streamingBehavior: 'followUp'), $ctx, $chat)->action);
        self::assertCount(2, $received);
        self::assertStringContainsString('cannot be queued', $notices[0]);
        $idle = true;
        self::assertSame('handled', $router->handle(new InputEvent('failure'), $ctx, static fn () => throw new RuntimeException('fixture refusal'))->action);
        self::assertStringContainsString('fixture refusal', $notices[1]);
        $router->disable($ctx);
        self::assertNull($status['agy-route']);
        self::assertSame('continue', $router->handle(new InputEvent('normal again'), $ctx, $chat)->action);
    }

    public function testNoHeadlessRouting(): void
    {
        $this->expectException(RuntimeException::class);
        (new AcpInputRouter())->enable(new ExtensionContext(sys_get_temp_dir()));
    }
}
