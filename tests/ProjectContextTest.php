<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Pig\Agent\Agent;
use Pig\Agent\AgentOptions;
use Pig\Async\Async;
use Pig\CodingAgent\Extensions\CustomToolSet;
use Pig\CodingAgent\Extensions\Events\ToolCallEvent;
use Pig\CodingAgent\Extensions\ExtensionApi;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Extensions\ExtensionRunner;
use Pig\CodingAgent\Extensions\ExtensionUi;
use Pig\CodingAgent\Extensions\LoadedExtension;
use Pig\CodingAgent\Prompt\ContextFile;
use Pig\CodingAgent\Prompt\Skill;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Tools\ToolLoadout;
use Pig\Mcp\Transports\StdioTransport;
use PigAgy\AcpAgent;
use PigAgy\AcpClient;
use PigAgy\AcpProjectContext;

final class ProjectContextTest extends TestCase
{
    public function testOnlyProjectRulesAreAppendedAndNamedSkillsUseTheExistingReadGate(): void
    {
        $root = sys_get_temp_dir() . '/pig-agy-context-test-' . bin2hex(random_bytes(8));
        mkdir($root, 0700);
        mkdir($root . '/project', 0700);
        mkdir($root . '/skills', 0700);
        $project = $root . '/project';
        $rules = $project . '/AGENTS.md';
        $large = $project . '/AGENTS.override.md';
        $global = $root . '/AGENTS.md';
        $skillPath = $root . '/skills/SKILL.md';
        $hiddenPath = $root . '/skills/hidden.md';
        file_put_contents($rules, 'Fixture project rules: keep changes small.');
        file_put_contents($large, str_repeat('L', 13000));
        file_put_contents($global, 'Private ancestor rules not sent.');
        file_put_contents($skillPath, 'Fixture skill body: review the sample.');
        file_put_contents($hiddenPath, 'Disabled skill body.');
        try {
            $reads = [];
            $api = new ExtensionApi($project, 'fixture.php');
            $api->on('tool_call', static function (ToolCallEvent $event) use (&$reads): void {
                if ($event->toolName === 'read') {
                    $reads[] = $event->input['path'];
                }
            });
            $runner = new ExtensionRunner([new LoadedExtension('fixture.php', 'fixture.php', $api->name, $api)]);
            $pig = new Agent(new AgentOptions(streamFn: static fn () => throw new LogicException('No pig model request')));
            $loadout = new ToolLoadout($pig, $project, ['read'], new CustomToolSet([]), $runner, contextFiles: [
                new ContextFile($global, 'Private ancestor rules not sent.'),
                new ContextFile($rules, 'Fixture project rules: keep changes small.'),
                new ContextFile($large, str_repeat('L', 13000)),
            ], skills: [
                new Skill('fixture-skill', 'Review fixture files.', $skillPath, dirname($skillPath), 'user'),
                new Skill('fixture-disabled', 'Hidden description.', $hiddenPath, dirname($hiddenPath), 'user', true),
            ]);
            $loadout->apply();
            $session = new AgentSession($pig, $project, null, null, $runner, loadout: $loadout);
            $ui = $this->createStub(ExtensionUi::class);
            $approveHost = true;
            $ui->method('select')->willReturnCallback(static function (string $title, array $choices) use (&$approveHost): string {
                return str_starts_with($title, 'Antigravity requests pig tool:') && !$approveHost ? 'Reject' : $choices[1];
            });
            $ctx = new ExtensionContext($project, ui: $ui, hasUi: true, session: $session);
            $context = AcpProjectContext::rules($ctx);
            self::assertSame(['AGENTS.md'], $context['files']);
            self::assertSame(['AGENTS.override.md'], $context['references']);
            self::assertStringContainsString('keep changes small', $context['text']);
            self::assertStringNotContainsString('Private ancestor', $context['text']);
            self::assertStringNotContainsString(str_repeat('L', 100), $context['text']);
            self::assertSame([], AcpProjectContext::appendParams([], $context['text']));
            self::assertSame($context['text'], AcpProjectContext::appendParams(['_meta' => ['antigravity' => ['systemPrompt' => ['append' => true]]]], $context['text'])['_meta']['antigravity']['systemPrompt']['append']);
            $agent = new AcpAgent(static fn (string $cwd, Closure $update, Closure $permission): AcpClient => new AcpClient(new StdioTransport(PHP_BINARY, [__DIR__ . '/fixtures/fake-acp.php'], cwd: $cwd), $update, $permission));
            Async::run(function () use ($agent, $ctx, $root, $skillPath, &$reads, &$approveHost): void {
                try {
                    $append = $agent->prompt('fixture-agent-context', $ctx)['text'];
                    self::assertStringContainsString('Fixture project rules', $append);
                    self::assertStringNotContainsString('Private ancestor', $append);
                    $catalog = $agent->prompt('fixture-agent-skill-catalog', $ctx)['text'];
                    self::assertStringContainsString('fixture-skill: Review fixture files.', $catalog);
                    self::assertStringNotContainsString('fixture-disabled', $catalog);
                    self::assertStringNotContainsString($root, $catalog);
                    $read = $agent->prompt('fixture-agent-skill', $ctx);
                    self::assertStringContainsString('Fixture skill body', $read['text']);
                    self::assertSame([$skillPath], $reads);
                    self::assertSame('read_skill', $read['display']['tools'][0]['name']);
                    $agent->prompt('fixture-agent-skill-disabled', $ctx);
                    self::assertCount(1, $reads);
                    $approveHost = false;
                    self::assertStringContainsString('Pig tool permission denied', $agent->prompt('fixture-agent-skill-no-acp', $ctx)['text']);
                    self::assertCount(1, $reads);
                    $ctx->session->setActiveTools([]);
                    self::assertStringEndsWith('not exposed', $agent->prompt('fixture-agent-skill', $ctx)['text']);
                } finally {
                    $agent->close();
                }
            });
        } finally {
            foreach ([$rules, $large, $global, $skillPath, $hiddenPath] as $file) {
                unlink($file);
            }
            rmdir($root . '/project');
            rmdir($root . '/skills');
            rmdir($root);
        }
    }
}
