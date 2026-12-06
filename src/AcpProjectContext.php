<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\Agent\AgentToolResult;
use Pig\Ai\TextContent;
use Pig\Async\AbortSignal;
use Pig\CodingAgent\Config;
use Pig\CodingAgent\Extensions\ExtensionCommandContext;
use Pig\CodingAgent\Prompt\ContextFile;
use Pig\CodingAgent\Prompt\Skill;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Tools\Paths;
use Pig\CodingAgent\Tools\ToolSet;
use RuntimeException;

/** Read-only project metadata for a user-reviewed draft. No new file reads or host execution. */
final class AcpProjectContext
{
    public const int RULE_BUDGET = 12_000;
    private const int SKILL_DESCRIPTION_BUDGET = 2400;

    /** @return array{text:string,files:list<string>,omitted:list<string>} */
    public static function rules(ExtensionCommandContext $ctx): array
    {
        $empty = ['text' => '', 'files' => [], 'omitted' => []];
        if ($ctx->sessionManager === null || !$ctx->isProjectTrusted() || ToolSet::operations() !== null) {
            return $empty;
        }
        $cwd = realpath($ctx->cwd);
        if ($cwd === false || $cwd === DIRECTORY_SEPARATOR) {
            return $empty;
        }
        // The same project boundary as the workspace, never the user's home or agent rules.
        $root = $cwd;
        for ($dir = $cwd; $dir !== dirname($dir); $dir = dirname($dir)) {
            if (file_exists($dir . DIRECTORY_SEPARATOR . '.git')) {
                $root = $dir;
                break;
            }
        }
        $userHome = realpath(Config::userHome());
        if ($root === $userHome || $root === DIRECTORY_SEPARATOR) {
            return $empty;
        }
        $agentHome = realpath(Config::home());
        $prefix = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $files = [];
        $omitted = [];
        $text = '';
        foreach ($ctx->getSystemPromptOptions()['contextFiles'] ?? [] as $file) {
            if (!$file instanceof ContextFile) {
                continue;
            }
            $path = realpath($file->path);
            if ($path === false || !str_starts_with($path, $prefix)
                || ($agentHome !== false && str_starts_with($path, rtrim($agentHome, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))) {
                continue;
            }
            $relative = Paths::relativeTo($cwd, $path);
            $content = trim($file->content);
            if ($content === '') {
                continue;
            }
            $part = ($text === '' ? '' : "\n\n") . "--- {$relative} ---\n{$content}";
            if (!mb_check_encoding($part, 'UTF-8') || strlen($text) + strlen($part) > self::RULE_BUDGET) {
                $omitted[] = $relative;
                continue;
            }
            $files[] = $relative;
            $text .= $part;
        }
        return ['text' => $text, 'files' => $files, 'omitted' => $omitted];
    }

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

    /** Exact reviewed text must fit the same budget; never silently truncate it. */
    public static function validateReviewed(string $text): string
    {
        if (trim($text) === '' || strlen($text) > self::RULE_BUDGET || !mb_check_encoding($text, 'UTF-8')) {
            throw new RuntimeException('Reviewed project context must be non-empty UTF-8 within 12000 bytes.');
        }
        return $text;
    }

    /** Official append-only context extension; no fallback into a raw prompt. */
    public static function appendParams(array $capabilities, string $text): array
    {
        if (isset($capabilities['sessionCapabilities']['systemPrompt'])) {
            return ['systemPrompt' => ['mode' => 'append', 'content' => [['type' => 'text', 'text' => $text]]]];
        }
        if (($capabilities['_meta']['antigravity']['systemPrompt']['append'] ?? null) === true) {
            return ['_meta' => ['antigravity' => ['systemPrompt' => ['append' => $text]]]];
        }
        return [];
    }
}
