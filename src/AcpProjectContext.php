<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\Agent\AgentToolResult;
use Pig\Ai\TextContent;
use Pig\Async\AbortSignal;
use Pig\CodingAgent\Extensions\ExtensionCommandContext;
use Pig\CodingAgent\Prompt\Skill;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Tools\ToolSet;
use RuntimeException;

/** Local skill metadata and on-demand reads; no static project-context append. */
final class AcpProjectContext
{
    private const int SKILL_DESCRIPTION_BUDGET = 2400;

    /** Only local skill names and descriptions, never Skill file content or absolute paths. */
    public static function skillMetadata(ExtensionCommandContext $ctx): string
    {
        if (!$ctx->isProjectTrusted() || ToolSet::operations() !== null) {
            return '';
        }
        $lines = [];
        $used = 0;
        foreach ($ctx->getSystemPromptOptions()['skills'] ?? [] as $skill) {
            if (!$skill instanceof Skill || $skill->disableModelInvocation) {
                continue;
            }
            $description = trim((string) preg_replace('/\s+/u', ' ', $skill->description));
            $line = $skill->name . ': ' . mb_strimwidth($description, 0, 140, '…', 'UTF-8');
            if ($used + strlen($line) + 1 > self::SKILL_DESCRIPTION_BUDGET) {
                break;
            }
            $lines[] = $line;
            $used += strlen($line) + 1;
        }
        return implode("\n", $lines);
    }

    /** @return array<string, Skill> Only skills the pig model is normally allowed to discover. */
    private static function skills(AgentSession $session): array
    {
        $skills = [];
        foreach ($session->skills() as $skill) {
            if (!$skill->disableModelInvocation) {
                $skills[$skill->name] = $skill;
            }
        }
        return $skills;
    }

    /** A compact MCP catalog, with no absolute skill paths until a named read is approved. */
    public static function skillTool(AgentSession $session): ?array
    {
        $skills = self::skills($session);
        if ($skills === []) {
            return null;
        }
        $lines = [];
        $used = 0;
        foreach ($skills as $skill) {
            $desc = trim((string) preg_replace('/\s+/u', ' ', $skill->description));
            $line = $skill->name . ': ' . mb_strimwidth($desc, 0, 140, '…', 'UTF-8');
            if ($used + strlen($line) > self::SKILL_DESCRIPTION_BUDGET) {
                break;
            }
            $used += strlen($line);
            $lines[] = $line;
        }
        $description = 'Read one relevant pig Skill by name when specialized instructions are needed. Do not load unrelated skills. Each read is reviewed through pig.' . "\n" . implode("\n", $lines);
        if (count($lines) < count($skills)) {
            $description .= "\nAdditional skill names are in the input enum.";
        }
        return ['name' => 'read_skill', 'description' => $description, 'parameters' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'enum' => array_keys($skills)]], 'required' => ['name'], 'additionalProperties' => false], 'active' => true, 'exposure' => 'direct'];
    }

    public static function readSkill(AgentSession $session, string $name, AbortSignal $signal, ?Closure $onUpdate = null): AgentToolResult
    {
        $skill = self::skills($session)[$name] ?? throw new RuntimeException('Skill is not available to this model');
        // Use the real pig read tool and its existing hooks, never read files behind them.
        $result = $session->executeTool('read', ['path' => $skill->path], $signal, $onUpdate);
        return new AgentToolResult([new TextContent('Skill directory for relative resources: ' . $skill->baseDir), ...$result->content], $result->details, $result->usage, $result->structuredContent, $result->terminate);
    }
}
