<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Async\Async;
use Pig\Async\Loop;
use Pig\CodingAgent\Extensions\CustomToolSet;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionCommandContext;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Extensions\ExtensionUi;
use Pig\CodingAgent\Extensions\LoadedExtension;
use Pig\CodingAgent\Prompt\ContextFile;
use Pig\CodingAgent\Prompt\Skill;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Session\SessionManager;
use Pig\CodingAgent\Tools\ToolLoadout;
use Pig\Mcp\Transports\StdioTransport;
use PigAgy\AcpAgent;
use PigAgy\AcpBinding;
use PigAgy\AcpClient;
use PigAgy\AcpProjectContext;

final class ProjectContextTest extends TestCase
{
    private string $root;
    private string $project;

    protected function setUp(): void
    {
        Loop::reset();
        $this->root = sys_get_temp_dir() . '/pig-agy-context-test-' . bin2hex(random_bytes(8));
        $this->project = $this->root . '/project';
        mkdir($this->project, 0700, true);
        foreach (['AGENTS.md', 'AGENTS.override.md'] as $file) {
            file_put_contents($this->project . '/' . $file, 'Disk content must not be read by the draft.');
        }
        file_put_contents($this->root . '/AGENTS.md', 'Outside project.');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->project . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->project);
        foreach (glob($this->root . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->root);
    }

    /** @return array{ExtensionApi, ExtensionCommandContext, AgentSession} */
    private function context(ExtensionUi $ui, bool $trusted = true): array
    {
        $api = new ExtensionApi($this->project, 'fixture.php');
        $store = SessionManager::create($this->project, $this->project . '/session.jsonl');
        $runner = new ExtensionRunner([new LoadedExtension('fixture.php', 'fixture.php', 'fixture', $api)], $this->project, $store);
        $pig = new Agent(new AgentOptions(streamFn: static fn () => throw new LogicException('No pig model request')));
        $loadout = new ToolLoadout($pig, $this->project, [], new CustomToolSet(), $runner, contextFiles: [
            new ContextFile($this->root . '/AGENTS.md', 'Private ancestor rules not sent.'),
            new ContextFile($this->project . '/AGENTS.md', 'Fixture project rules: keep changes small.'),
            new ContextFile($this->project . '/AGENTS.override.md', str_repeat('L', 13000)),
        ], skills: [
            new Skill('fixture-skill', 'Review fixture files.', '/unread/SKILL.md', '/unread', (new \Pig\CodingAgent\Packages\PathMetadata('local', 'user', 'top-level', '/unread'))->sourceInfo('/unread/SKILL.md')),
            new Skill('fixture-disabled', 'Hidden description.', '/unread/hidden.md', '/unread', (new \Pig\CodingAgent\Packages\PathMetadata('local', 'user', 'top-level', '/unread'))->sourceInfo('/unread/hidden.md'), true),
        ]);
        $loadout->apply();
        $session = new AgentSession($pig, $this->project, $store, extensionRunner: $runner, loadout: $loadout, projectTrusted: $trusted);
        $runner->wire($session, $ui);
        return [$api, $runner->commandContext(), $session];
    }

    public function testOnlyLoadedTrustedProjectRulesAndSkillMetadataAreOffered(): void
    {
        $ui = $this->createStub(ExtensionUi::class);
        [, $ctx, $session] = $this->context($ui);
        $draft = AcpProjectContext::rules($ctx);
        self::assertSame(['AGENTS.md'], $draft['files']);
        self::assertSame(['AGENTS.override.md'], $draft['omitted']);
        self::assertStringContainsString('keep changes small', $draft['text']);
        self::assertStringNotContainsString('Private ancestor', $draft['text']);
        self::assertStringNotContainsString('Disk content', $draft['text']);
        self::assertSame('fixture-skill: Review fixture files.', AcpProjectContext::skillMetadata($ctx));
        self::assertSame([], AcpProjectContext::appendParams([], $draft['text']));
        $session->dispose();
        [, $untrusted, $session] = $this->context($ui, false);
        self::assertSame('', AcpProjectContext::rules($untrusted)['text']);
        self::assertSame('', AcpProjectContext::skillMetadata($untrusted));
        $session->dispose();
    }

    /** @return array{ExtensionCommandContext,AcpAgent,AgentSession} */
    private function reviewedAgent(?string $expected, string $decision): array
    {
        $ui = $this->createStub(ExtensionUi::class);
        $ui->method('editor')->willReturnCallback(static function (string $title, string $draft): string {
            self::assertStringContainsString('Fixture project rules', $draft);
            self::assertStringNotContainsString('Private ancestor', $draft);
            return 'Exactly reviewed fixture text.';
        });
        $ui->method('select')->willReturnCallback(static function (string $title, array $choices) use ($decision): string {
            if (str_starts_with($title, 'Use this reviewed text')) {
                self::assertSame(['Cancel', 'Use reviewed project context'], $choices);
                return $decision;
            }
            self::assertSame(['Reject', 'Continue without pig tools'], $choices);
            return 'Continue without pig tools';
        });
        [$api, $ctx, $session] = $this->context($ui);
        $args = [__DIR__ . '/fixtures/fake-native-acp.php', $this->root . '/state.json', ...($expected === null ? [] : [$expected])];
        $agent = new AcpAgent(static fn (string $cwd, Closure $update, Closure $permission) => new AcpClient(new StdioTransport(PHP_BINARY, $args, cwd: $cwd), $update, $permission), $api);
        return [$ctx, $agent, $session];
    }

    public function testOnlyExactlyReviewedTextIsAppendedOnTheApprovedConnection(): void
    {
        [$ctx, $agent, $session] = $this->reviewedAgent('Exactly reviewed fixture text.', 'Use reviewed project context');
        Async::run(function () use ($ctx, $agent): void {
            try {
                $agent->reviewProjectContext($ctx);
                self::assertNull(AcpBinding::load($ctx));
                self::assertFileDoesNotExist($this->root . '/state.json');
                self::assertTrue($agent->configure('model', $ctx, 'fixture-two')['ok']);
                self::assertNotNull(AcpBinding::load($ctx));
            } finally {
                $agent->close();
            }
        });
        $session->dispose();
    }

    public function testUnsupportedAppendRefusesBeforeCreatingAConversation(): void
    {
        [$ctx, $agent, $session] = $this->reviewedAgent(null, 'Use reviewed project context');
        Async::run(function () use ($ctx, $agent): void {
            $agent->reviewProjectContext($ctx);
            try {
                $agent->configure('model', $ctx, 'fixture-two');
                self::fail('Unsupported append must refuse startup');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('reviewed text was not sent', $error->getMessage());
            }
        });
        self::assertFileDoesNotExist($this->root . '/state.json');
        self::assertNull(AcpBinding::load($ctx));
        $session->dispose();
    }

    public function testClearingReviewedContextRemovesItBeforeTheNextConnection(): void
    {
        [$ctx, $agent, $session] = $this->reviewedAgent(null, 'Use reviewed project context');
        Async::run(static function () use ($ctx, $agent): void {
            try {
                $agent->reviewProjectContext($ctx);
                $agent->clearProjectContext();
                self::assertTrue($agent->configure('model', $ctx, 'fixture-two')['ok']);
            } finally {
                $agent->close();
            }
        });
        $session->dispose();
    }

    public function testCancelledReviewDoesNotAppendAnything(): void
    {
        [$ctx, $agent, $session] = $this->reviewedAgent(null, 'Cancel');
        Async::run(static function () use ($ctx, $agent): void {
            try {
                $agent->reviewProjectContext($ctx);
                self::assertTrue($agent->configure('model', $ctx, 'fixture-two')['ok']);
            } finally {
                $agent->close();
            }
        });
        $session->dispose();
    }
}
