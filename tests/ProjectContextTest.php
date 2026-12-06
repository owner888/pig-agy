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

/** Local skill display only. No static project-context copy is sent to the Agent. */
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

    /** @return array{ExtensionApi, ExtensionCommandContext, AgentSession, ExtensionRunner} */
    private function context(ExtensionUi $ui, bool $trusted = true): array
    {
        $api = new ExtensionApi($this->project, 'fixture.php');
        $store = SessionManager::create($this->project, $this->project . '/session.jsonl');
        $runner = new ExtensionRunner([new LoadedExtension('fixture.php', 'fixture.php', 'fixture', $api)], $this->project, $store);
        $pig = new Agent(new AgentOptions(streamFn: static fn () => throw new LogicException('No pig model request')));
        $loadout = new ToolLoadout($pig, $this->project, [], new CustomToolSet(), $runner, contextFiles: [
            new ContextFile($this->project . '/AGENTS.md', 'Fixture project rules: keep changes small.'),
        ], skills: [
            new Skill('fixture-skill', 'Review fixture files.', '/unread/SKILL.md', '/unread', (new \Pig\CodingAgent\Packages\PathMetadata('local', 'user', 'top-level', '/unread'))->sourceInfo('/unread/SKILL.md')),
            new Skill('fixture-disabled', 'Hidden description.', '/unread/hidden.md', '/unread', (new \Pig\CodingAgent\Packages\PathMetadata('local', 'user', 'top-level', '/unread'))->sourceInfo('/unread/hidden.md'), true),
        ]);
        $loadout->apply();
        $session = new AgentSession($pig, $this->project, $store, extensionRunner: $runner, loadout: $loadout, projectTrusted: $trusted);
        $runner->wire($session, $ui);
        return [$api, $runner->commandContext(), $session, $runner];
    }

    public function testOnlyLoadedTrustedProjectSkillMetadataIsOffered(): void
    {
        $ui = $this->createStub(ExtensionUi::class);
        [, $ctx, $session] = $this->context($ui);
        self::assertSame('fixture-skill: Review fixture files.', AcpProjectContext::skillMetadata($ctx));
        $session->dispose();
        [, $untrusted, $session] = $this->context($ui, false);
        self::assertSame('', AcpProjectContext::skillMetadata($untrusted));
        $session->dispose();
    }

    public function testTheConnectionCarriesNoStaticProjectContextCopy(): void
    {
        $ui = $this->createStub(ExtensionUi::class);
        $ui->method('select')->willReturnCallback(static function (string $title, array $choices): string {
            self::assertSame(['Reject', 'Allow project reads for this session'], $choices);
            self::assertStringContainsString('Grant project reads inside:', $title);
            return 'Allow project reads for this session';
        });
        [$api, $ctx, $session] = $this->context($ui);
        $args = [__DIR__ . '/fixtures/fake-native-acp.php', $this->root . '/state.json'];
        $agent = new AcpAgent(static fn (string $cwd, Closure $update, Closure $permission): AcpClient => new AcpClient(
            new StdioTransport(PHP_BINARY, $args, cwd: $cwd),
            $update,
            $permission,
        ), $api);
        try {
            Async::run(function () use ($agent, $ctx): void {
                try {
                    // The fixture rejects any systemPrompt or _meta in session/new, so a created
                    // conversation proves the loaded project rules were not copied.
                    self::assertTrue($agent->configure('model', $ctx, 'fixture-two')['ok']);
                    self::assertNotNull(AcpBinding::load($ctx));
                } finally {
                    $agent->close();
                }
            });
        } finally {
            $session->dispose();
        }
    }
}
