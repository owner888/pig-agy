<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\Agent\AgentToolResult;
use Pig\Ai\TextContent;
use Pig\Async\AbortSignal;
use Pig\CodingAgent\Config;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Prompt\Skill;
use Pig\CodingAgent\Tools\Paths;
use Pig\CodingAgent\Tools\ToolSet;
use RuntimeException;

/** Only approved project context and on-demand skills; never pig's system persona or transcript. */
final class AcpProjectContext
{
    private const int RULE_BUDGET = 12_000;
    private const int SKILL_DESCRIPTION_BUDGET = 2400;

    /** @return array{text:string,files:list<string>,references:list<string>} */
    public static function rules(ExtensionContext $ctx): array
    {
        $empty = ['text' => '', 'files' => [], 'references' => []];
        if ($ctx->session === null || !$ctx->isProjectTrusted() || ToolSet::operations() !== null) {
            return $empty;
        }
        $cwd = realpath($ctx->session->cwd());
        if ($cwd === false || $cwd === DIRECTORY_SEPARATOR) {
            return $empty;
        }
        // Include applicable ancestor rules inside the same git project, not the user's home
        // instructions or unrelated parents. No extra command or model summarization is needed.
        $root = $cwd;
        for ($dir = $cwd; $dir !== dirname($dir); $dir = dirname($dir)) {
            if (file_exists($dir . DIRECTORY_SEPARATOR . '.git')) {
                $root = $dir;
                break;
            }
        }
        $home = realpath(Config::home());
        $parts = [];
        $files = [];
        $references = [];
        $used = 0;
        foreach ($ctx->session->contextFiles() as $file) {
            $path = realpath($file->path);
            if ($path === false || !str_starts_with($path, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR)
                || ($home !== false && str_starts_with($path, rtrim($home, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR))) {
                continue;
            }
            $relative = Paths::relativeTo($cwd, $path);
            $content = trim($file->content);
            if ($content === '') {
                continue;
            }
            if (!mb_check_encoding($content, 'UTF-8') || $used + strlen($content) > self::RULE_BUDGET) {
                $references[] = $relative;
                continue;
            }
            $files[] = $relative;
            $used += strlen($content);
            $parts[] = "--- {$relative} ---\n{$content}";
        }
        if ($parts === [] && $references === []) {
            return $empty;
        }
        if ($references !== []) {
            $parts[] = 'Additional project rule files (read through the pig host tool when relevant): ' . implode(', ', $references);
        }
        return ['text' => "Project-specific instructions from the user's trusted workspace. Apply them to the project; retain Antigravity's native agent identity and permissions.\n\n" . implode("\n\n", $parts), 'files' => $files, 'references' => $references];
    }

    /** Official append-only context extension; no fallback into the raw user prompt. */
    public static function appendParams(array $capabilities, string $text): array
    {
        if ($text === '') {
            return [];
        }
        if (isset($capabilities['sessionCapabilities']['systemPrompt'])) {
            return ['systemPrompt' => ['mode' => 'append', 'content' => [['type' => 'text', 'text' => $text]]]];
        }
        if (($capabilities['_meta']['antigravity']['systemPrompt']['append'] ?? null) === true) {
            return ['_meta' => ['antigravity' => ['systemPrompt' => ['append' => $text]]]];
        }
        return [];
    }

    /** @return array<string, Skill> Only skills the pig model is normally allowed to discover. */
    private static function skills(ExtensionContext $ctx): array
    {
        $skills = [];
        foreach ($ctx->session?->skills() ?? [] as $skill) {
            if (!$skill->disableModelInvocation) {
                $skills[$skill->name] = $skill;
            }
        }
        return $skills;
    }

    /** A compact MCP catalog, with no absolute skill paths until a named read is approved. */
    public static function skillTool(ExtensionContext $ctx): ?array
    {
        $skills = self::skills($ctx);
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

    public static function readSkill(ExtensionContext $ctx, string $name, AbortSignal $signal, ?Closure $onUpdate = null): AgentToolResult
    {
        $skill = self::skills($ctx)[$name] ?? throw new RuntimeException('Skill is not available to this model');
        // Use the real pig read tool and its existing hooks, never read files behind them.
        $result = $ctx->session->executeTool('read', ['path' => $skill->path], $signal, $onUpdate);
        return new AgentToolResult([new TextContent('Skill directory for relative resources: ' . $skill->baseDir), ...$result->content], $result->details, $result->usage, $result->structuredContent, $result->terminate);
    }
}
