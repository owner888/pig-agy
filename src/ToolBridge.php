<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\Agent\AgentToolResult;
use Pig\Ai\ImageContent;
use Pig\Ai\TextContent;
use Pig\Ai\ToolResultMessage;
use Pig\Ai\Utils\JsonSchema;
use Pig\Mcp\Protocol\JsonRpc;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Mcp\McpDispatcher;
use RuntimeException;
use Throwable;

/** A session-local MCP tool catalog. This does not run a second agent. */
final class ToolBridge
{
    /**
     * @param Closure(): list<array{name:string, description:string, parameters:array, active:bool}> $catalog
     * @param Closure(string, array): (AgentToolResult|ToolResultMessage) $execute The host's gated executor or provider round trip.
     * @param list<string>|Closure(): list<string> $allow Explicit allowance, refreshed on each request.
     */
    public function __construct(
        private readonly Closure $catalog,
        private readonly Closure $execute,
        private readonly array|Closure $allow,
    ) {
    }

    /** Bridge only an explicitly selected subset of the session's currently active tools. */
    public static function forSession(ExtensionContext $context, array $allow): self
    {
        // The HTTP request runs in another fiber, not in the extension handler's ambient context.
        $session = $context->session ?? throw new RuntimeException('Tool bridge needs an explicit session');
        // model-only tools (notably codemode) deliberately cannot be called by an extension.
        return new self(
            static fn (): array => array_values(array_filter($session->allTools(), static fn (array $tool): bool => in_array($tool['exposure'], ['direct', 'codemode', 'deferred'], true))),
            $context->executeTool(...),
            $allow,
        );
    }

    private function tools(): array
    {
        $tools = [];
        $allow = $this->allow instanceof Closure ? ($this->allow)() : $this->allow;
        foreach (($this->catalog)() as $tool) {
            if ($tool['active'] && in_array($tool['name'], $allow, true)) {
                $tools[$tool['name']] = $tool;
            }
        }
        return $tools;
    }

    public function dispatch(array $message): ?array
    {
        if (JsonRpc::isNotification($message)) {
            return null;
        }
        if (!JsonRpc::isRequest($message)) {
            return McpDispatcher::error(null, JsonRpc::INVALID_REQUEST, 'Expected a JSON-RPC request');
        }
        $id = $message['id'];
        $params = $message['params'] ?? [];
        if (!JsonRpc::isObject($params)) {
            return McpDispatcher::error($id, JsonRpc::INVALID_PARAMS, 'Expected an object');
        }
        switch ($message['method']) {
            case 'initialize':
                $version = $params['protocolVersion'] ?? null;
                // The bridge implements the classic initialized, session-scoped protocol.
                return McpDispatcher::result($id, [
                    'protocolVersion' => in_array($version, ['2025-03-26', '2025-06-18', '2025-11-25'], true) ? $version : '2025-11-25',
                    'capabilities' => ['tools' => new \stdClass()],
                    'serverInfo' => ['name' => 'pig-agy-tools', 'version' => '0.1.0'],
                ]);
            case 'ping':
                return McpDispatcher::result($id, new \stdClass());
            case 'tools/list':
                return McpDispatcher::result($id, ['tools' => array_values(array_map(static function (array $tool): array {
                    $schema = $tool['parameters'];
                    foreach (['properties', 'patternProperties', '$defs', 'definitions'] as $key) {
                        if (($schema[$key] ?? null) === []) {
                            $schema[$key] = new \stdClass();
                        }
                    }
                    return ['name' => $tool['name'], 'description' => $tool['description'], 'inputSchema' => (object) $schema];
                }, $this->tools()))]);
            case 'tools/call':
                $name = $params['name'] ?? null;
                $args = $params['arguments'] ?? [];
                if (!is_string($name) || !JsonRpc::isObject($args)) {
                    return McpDispatcher::error($id, JsonRpc::INVALID_PARAMS, 'Expected a tool name and an arguments object');
                }
                // A cached listing does not give the caller permission to execute a tool.
                $tool = $this->tools()[$name] ?? null;
                if ($tool === null) {
                    return McpDispatcher::error($id, JsonRpc::INVALID_PARAMS, 'Tool is not active and allowed');
                }
                try {
                    $errors = JsonSchema::errors($tool['parameters'], $args);
                    if ($errors !== []) {
                        throw new RuntimeException(implode('; ', $errors));
                    }
                    $result = ($this->execute)($name, $args);
                    $content = array_map(static function (mixed $block): array {
                        return match (true) {
                            $block instanceof TextContent => ['type' => 'text', 'text' => $block->text],
                            $block instanceof ImageContent => ['type' => 'image', 'data' => $block->data, 'mimeType' => $block->mimeType],
                            default => throw new RuntimeException('Unsupported tool result content'),
                        };
                    }, $result->content);
                    // UI details and structured data not shown to pig's model stay private.
                    return McpDispatcher::result($id, ['content' => $content, ...($result instanceof ToolResultMessage && $result->isError ? ['isError' => true] : [])]);
                } catch (Throwable $error) {
                    return McpDispatcher::result($id, ['isError' => true, 'content' => [['type' => 'text', 'text' => $error->getMessage()]]]);
                }
            default:
                return McpDispatcher::error($id, JsonRpc::METHOD_NOT_FOUND, 'Unsupported MCP method');
        }
    }
}
