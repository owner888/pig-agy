<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Ai\ImageContent;
use Pig\CodingAgent\Extensions\Events\InputEvent;
use Pig\CodingAgent\Extensions\Events\SessionStartEvent;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\ExtensionUi;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\SessionManager;
use PigAgy\AcpBinding;
use PigAgy\AcpInputRouter;

final class InputRouterTest extends TestCase
{
    private ?string $home = null;
    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        ExtensionApi::forgetSessionDeletionHandlers();
        // The extension reads the person's own `agy.*` settings; a test must not inherit them.
        $this->home = sys_get_temp_dir() . '/pig-agy-router-home-' . bin2hex(random_bytes(8));
        mkdir($this->home, 0700);
        foreach (['PIG_CODING_AGENT_DIR', 'PI_HOME'] as $key) {
            $this->environment[$key] = getenv($key);
            putenv($key . '=' . $this->home);
        }
    }

    protected function tearDown(): void
    {
        ExtensionApi::forgetSessionDeletionHandlers();
        foreach ($this->environment as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        if ($this->home !== null) {
            @unlink($this->home . '/settings.json');
            @rmdir($this->home);
        }
    }

    public function testOnlyExplicitInteractiveModeRoutesRawUserInput(): void
    {
        $router = new AcpInputRouter(new ExtensionApi());
        $agent = new Agent(new AgentOptions(streamFn: static fn () => throw new LogicException('No model should run in router test')));
        $store = SessionManager::previewOf(sys_get_temp_dir(), []);
        $session = new AgentSession($agent, sys_get_temp_dir(), $store);
        $idle = true;
        $notices = [];
        $ui = $this->createStub(ExtensionUi::class);
        $ui->method('notify')->willReturnCallback(static function (string $message) use (&$notices): void { $notices[] = $message; });
        $ctx = new ExtensionContext(sys_get_temp_dir(), store: $store, isIdle: static function () use (&$idle): bool { return $idle; }, ui: $ui, hasUi: true, session: $session);
        $received = [];
        $chat = static function (string $text, ExtensionContext $context, array $images) use (&$received): void { $received[] = [$text, $images]; };
        self::assertSame('continue', $router->handle(new InputEvent('normal'), $ctx, $chat)->action);
        $router->enable($ctx);
        self::assertTrue($router->isActive());
        $image = new ImageContent('aW1hZ2UtZml4dHVyZQ==', 'image/png');
        self::assertSame('handled', $router->handle(new InputEvent("  raw text\n", [$image]), $ctx, $chat)->action);
        self::assertSame([["  raw text\n", [$image]]], $received);
        self::assertSame('handled', $router->handle(new InputEvent('/review file'), $ctx, $chat)->action);
        self::assertSame('handled', $router->handle(new InputEvent('background', source: 'extension'), $ctx, $chat)->action);
        self::assertSame('handled', $router->handle(new InputEvent('RPC text', source: 'rpc'), $ctx, $chat)->action);
        self::assertCount(2, $received);
        $idle = false;
        self::assertSame('handled', $router->handle(new InputEvent('queued', streamingBehavior: 'followUp'), $ctx, $chat)->action);
        self::assertCount(2, $received);
        self::assertStringContainsString('cannot be queued', end($notices));
        $idle = true;
        self::assertSame('handled', $router->handle(new InputEvent('failure'), $ctx, static fn () => throw new RuntimeException('fixture refusal'))->action);
        self::assertStringContainsString('fixture refusal', end($notices));
        $router->disable($ctx);
        self::assertFalse($router->isActive());
        self::assertSame('continue', $router->handle(new InputEvent('normal again'), $ctx, $chat)->action);
    }

    public function testSavedAntigravitySessionRestoresRoutingAndCannotFallBackToPig(): void
    {
        $root = sys_get_temp_dir() . '/pig-agy-owned-test-' . bin2hex(random_bytes(8));
        mkdir($root, 0700);
        $aborted = false;
        $ui = $this->createStub(ExtensionUi::class);
        $bindingApi = new ExtensionApi($root, 'binding.php');
        $context = static function (SessionManager $store, bool $hasUi = true) use ($root, $ui, &$aborted, $bindingApi): ExtensionContext {
            $agent = new Agent(new AgentOptions(streamFn: static fn () => throw new LogicException('No pig model should run')));
            $runner = new \Pig\CodingAgent\Extensions\ExtensionRunner([new \Pig\CodingAgent\Extensions\LoadedExtension('binding.php', 'binding.php', 'binding', $bindingApi)], $root, $store);
            $session = new AgentSession($agent, $root, $store, extensionRunner: $runner);
            $runner->wire($session, $ui);
            return new ExtensionContext($root, store: $store, abort: static function () use (&$aborted): void { $aborted = true; }, ui: $ui, hasUi: $hasUi, session: $session);
        };
        try {
            $path = $root . '/owned.jsonl';
            $ctx = $context(SessionManager::create($root, $path));
            AcpBinding::save($bindingApi, $ctx, 'fixture-session', 'pig-agy-session-0123456789abcdef');
            $resumed = $context(SessionManager::open($path));
            // The actual extension's session_start hook is what pig -r invokes.
            $factory = require __DIR__ . '/../extensions/pig-agy.php';
            $api = new ExtensionApi($root, 'pig-agy.php');
            $factory($api);
            ($api->handlers('session_start')[0])(new SessionStartEvent('resume'), $resumed);
            self::assertSame('agy', $api->externalAgents()['agy']->label);
            self::assertSame('agy', ($api->externalAgents()['agy']->state)($resumed)['label']);
            self::assertNotNull($api->externalAgents()['agy']->cancel);
            self::assertSame('handled', ($api->handlers('input')[0])(new InputEvent('background', source: 'extension'), $resumed)->action);
            self::assertTrue(($api->handlers('session_before_compact')[0])(null, $resumed)->cancel);
            self::assertTrue(($api->handlers('session_before_tree')[0])((object) ['preparation' => (object) ['userWantsSummary' => true]], $resumed)->cancel);
            self::assertNull(($api->handlers('session_before_tree')[0])((object) ['preparation' => (object) ['userWantsSummary' => false]], $resumed));
            ($api->handlers('before_agent_start')[0])(null, $resumed);
            self::assertTrue($aborted);
            $aborted = false;
            $router = new AcpInputRouter($bindingApi);
            $router->restore($resumed);
            self::assertTrue($router->isOwned());
            self::assertTrue($router->isActive());
            $received = [];
            $chat = static function (string $text) use (&$received): void { $received[] = $text; };
            self::assertSame('handled', $router->handle(new InputEvent('continue original task'), $resumed, $chat)->action);
            self::assertSame(['continue original task'], $received);
            self::assertSame('handled', $router->handle(new InputEvent('background', source: 'extension'), $resumed, $chat)->action);
            self::assertSame('handled', $router->handle(new InputEvent('/review file'), $resumed, $chat)->action);
            self::assertCount(1, $received);
            try {
                $router->disable($resumed);
                self::fail('Owned session must not switch to pig');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('belongs to Antigravity', $error->getMessage());
            }
            self::assertTrue($router->guardPigRun($resumed));
            self::assertTrue($aborted);
            AcpBinding::forget($bindingApi, $resumed);
            self::assertNull(AcpBinding::load($resumed));
            $router->restore($resumed);
            self::assertTrue($router->isOwned());
            self::assertSame('handled', $router->handle(new InputEvent('new ACP conversation'), $resumed, $chat)->action);

            $normal = $context(SessionManager::create($root, $root . '/normal.jsonl'));
            // A closed marker from a version that allowed closing an unused session is not ownership.
            $bindingApi->appendEntry(AcpBinding::TYPE, ['pigSessionId' => $normal->sessionManager->getSessionId(), 'closed' => true]);
            $router->restore($normal);
            self::assertFalse($router->isOwned());
            $router->claim($resumed); // late callback from the old session must not claim the new one
            self::assertFalse($router->isOwned());
            self::assertSame('continue', $router->handle(new InputEvent('normal pig prompt'), $normal, $chat)->action);
            $headless = $context(SessionManager::open($path), false);
            $router->restore($headless);
            self::assertTrue($router->isOwned());
            self::assertSame('handled', $router->handle(new InputEvent('headless input'), $headless, $chat)->action);
            self::assertCount(2, $received);
        } finally {
            foreach (glob($root . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($root);
        }
    }

    public function testSelectingAgyGuardsPigBeforeAcpSetupCompletesAndAfterFailure(): void
    {
        $root = sys_get_temp_dir() . '/pig-agy-select-test-' . bin2hex(random_bytes(8));
        mkdir($root, 0700);
        try {
            $agent = new Agent(new AgentOptions(streamFn: static fn () => throw new LogicException('No pig model may run')));
            $store = SessionManager::previewOf($root, []);
            $session = new AgentSession($agent, $root, $store);
            $api = new ExtensionApi($root, 'pig-agy.php');
            (require __DIR__ . '/../extensions/pig-agy.php')($api);
            $choice = $api->externalAgents()['agy'];
            $aborted = false;
            $attempts = 0;
            $ui = $this->createStub(ExtensionUi::class);
            $renderer = $this->createStub(\Pig\CodingAgent\ToolExecutionRenderer::class);
            $runner = new \Pig\CodingAgent\Extensions\ExtensionRunner([new \Pig\CodingAgent\Extensions\LoadedExtension('pig-agy.php', 'pig-agy.php', 'pig-agy', $api)], $root, $store);
            $session->setExtensionRunner($runner);
            $runner->wire($session, $ui, static fn () => $renderer);
            $ctx = new ExtensionContext($root, store: $store, abort: static function () use (&$aborted): void { $aborted = true; }, ui: $ui, hasUi: true, session: $session, toolExecutionRenderer: static fn () => $renderer);
            ($api->handlers('session_start')[0])(new SessionStartEvent(), $ctx);
            $ui->method('select')->willReturnCallback(static function (string $title, array $options) use ($api, $choice, $ctx, &$aborted, &$attempts): string {
                $attempts++;
                self::assertStringContainsString('Pig host tools, project context and skills are not shared', $title);
                self::assertSame(['Reject', 'Continue without pig tools'], $options);
                self::assertSame('agy', ($choice->state)($ctx)['label']);
                // A native turn arriving while the external selector is parked must be blocked.
                ($api->handlers('before_agent_start')[0])(null, $ctx);
                self::assertTrue($aborted);
                return 'Reject'; // no real ACP login or connection
            });
            try {
                ($choice->select)($ctx, null);
                self::fail('Rejected startup must refuse ACP setup');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('not approved', $error->getMessage());
            }
            self::assertSame('agy', ($choice->state)($ctx)['label']);
            self::assertSame('handled', ($api->handlers('input')[0])(new InputEvent('hello after failure'), $ctx)->action);
            self::assertSame(2, $attempts, 'every attempted connection needs explicit approval');
            // An extension-generated slash command receives the base context, not a user command.
            ($api->commands()['agy']->handler)('off', $ctx);
            self::assertSame('agy', ($choice->state)($ctx)['label']);
            ($api->commands()['agy']->handler)('chat fixture background input', $ctx);
            self::assertSame(2, $attempts, 'a background slash command cannot start ACP');
            ($api->commands()['agy']->handler)('off', $runner->commandContext());
            self::assertNull(($choice->state)($ctx));
            self::assertSame('continue', ($api->handlers('input')[0])(new InputEvent('ordinary prompt'), $ctx)->action);
        } finally {
            rmdir($root);
        }
    }

    public function testOwnershipSurvivesTreeNavigationReopenAndPrivateConversion(): void
    {
        $root = sys_get_temp_dir() . '/pig-agy-branch-' . bin2hex(random_bytes(8));
        mkdir($root, 0700);
        $path = $root . '/session.jsonl';
        $ui = $this->createStub(ExtensionUi::class);
        $api = new ExtensionApi($root, 'binding.php');
        $context = static function (SessionManager $store) use ($root, $ui, $api): array {
            $runner = new \Pig\CodingAgent\Extensions\ExtensionRunner([new \Pig\CodingAgent\Extensions\LoadedExtension('binding.php', 'binding.php', 'binding', $api)], $root, $store);
            $session = new AgentSession(new Agent(new AgentOptions()), $root, $store, extensionRunner: $runner);
            $runner->wire($session, $ui);
            return [$runner, $session];
        };
        try {
            $store = SessionManager::create($root, $path);
            $store->append(new \Pig\Ai\UserMessage('fixture before binding'));
            $before = $store->leaf();
            [$runner, $session] = $context($store);
            AcpBinding::save($api, $runner->context(), 'fixture-remote', 'pig-agy-session-0123456789abcdef');
            $store->goTo($before);
            $store->appendCustomEntry('branch', 'new branch before binding');
            self::assertSame([], $store->customEntries(AcpBinding::TYPE));
            self::assertTrue(AcpBinding::isOwned($runner->context()));
            $session->dispose();

            [$runner, $session] = $context(SessionManager::open($path));
            $ctx = $runner->context();
            self::assertTrue(AcpBinding::isOwned($ctx));
            self::assertSame('fixture-remote', AcpBinding::load($ctx)['sessionId']);
            $router = new AcpInputRouter($api);
            $router->restore($ctx);
            $session->goIncognito();
            $private = $runner->context();
            self::assertNull($private->sessionManager);
            self::assertSame('handled', $router->handle(new InputEvent('must not fall back'), $private, static fn () => throw new LogicException('Private session must not start ACP'))->action);
            self::assertTrue($router->isOwned());
            $session->dispose();
        } finally {
            foreach (glob($root . '/*') ?: [] as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($root);
        }
    }

    public function testNoHeadlessRouting(): void
    {
        $this->expectException(RuntimeException::class);
        (new AcpInputRouter(new ExtensionApi()))->enable(new ExtensionContext(sys_get_temp_dir()));
    }
}
