<?php

declare(strict_types=1);

namespace PigAgy;

use Closure;
use Pig\Agent\AgentToolResult;
use Pig\Async\AbortController;
use Pig\CodingAgent\Extensions\ExtensionContext;
use Pig\CodingAgent\Session\AgentSession;
use Pig\CodingAgent\Tools\Paths;
use Pig\CodingAgent\Tools\ToolSet;
use RuntimeException;
use Throwable;

/** Interactive Antigravity agent, not a model provider. agy owns the conversation and its native tools. */
final class AcpAgent
{
    private const array HOST_TOOLS = ['read', 'find', 'grep'];
    private ?AgentSession $owner = null;
    private ?ExtensionContext $active = null;
    private ?AbortController $abort = null;
    private ?AcpClient $client = null;
    private ?BridgeServer $server = null;
    private ?string $remoteId = null;
    private ?string $workspace = null;
    private bool $canClose = false;
    private bool $hostBusy = false;
    private bool $approvalBusy = false;
    private bool $prompting = false;
    private array $configOptions = [];
    private string $text = '';
    private ?string $grantRoot = null;
    /** @var list<string> */
    private array $grantedReads = [];
    /** @var array{name:string,args:array}|null Explicit ACP one-time approval, consumed by the next host request. */
    private ?array $hostApproval = null;

    /** @param Closure(string, Closure, Closure): AcpClient $connect */
    public function __construct(private readonly Closure $connect)
    {
    }

    public function isBusy(): bool
    {
        return $this->active !== null;
    }

    /** @return array{text: string, stopReason: string} */
    public function prompt(string $prompt, ExtensionContext $ctx): array
    {
        if ($prompt === '') {
            throw new RuntimeException('Empty Antigravity prompt');
        }
        return $this->withSession($ctx, function () use ($prompt, $ctx): array {
            $this->prompting = true;
            $model = $this->config('model')['currentValue'] ?? null;
            $thinking = $this->config('thought_level')['currentValue'] ?? null;
            $ctx->ui->setStatus('agy', 'Antigravity working' . ($model === null ? '' : ' · ' . $model) . ($thinking === null ? '' : ' · ' . $thinking));
            $result = $this->client->request('session/prompt', [
                'sessionId' => $this->remoteId,
                // The only content from pig is the person's raw prompt. No pig persona or replayed history.
                'prompt' => [['type' => 'text', 'text' => $prompt]],
            ], 600, $this->abort->signal);
            $reason = $result['stopReason'] ?? null;
            if (!is_string($reason) || !in_array($reason, ['end_turn', 'max_tokens', 'max_turn_requests', 'refusal', 'cancelled'], true)) {
                throw new RuntimeException('ACP returned an invalid stop reason');
            }
            return ['text' => $this->text, 'stopReason' => $reason];
        });
    }

    /** @return array{ok:bool,message:string} No model prompt is sent when selecting a config option. */
    public function configure(string $category, ExtensionContext $ctx, ?string $requested = null): array
    {
        if (!in_array($category, ['model', 'thought_level'], true)) {
            throw new RuntimeException('Unsupported ACP configuration category');
        }
        return $this->withSession($ctx, function () use ($category, $ctx, $requested): array {
            $config = $this->config($category);
            if ($config === null) {
                return ['ok' => false, 'message' => 'ACP does not offer ' . $category . ' selection for this session.'];
            }
            $choices = [];
            foreach ($config['options'] as $option) {
                if (!is_string($option['value'] ?? null) || !is_string($option['name'] ?? null)) {
                    continue;
                }
                $label = $option['name'] . ' [' . $option['value'] . ']' . ($option['value'] === $config['currentValue'] ? ' (current)' : '');
                $choices[$label] = $option['value'];
            }
            if ($choices === []) {
                return ['ok' => false, 'message' => 'ACP returned no selectable ' . $category . ' values.'];
            }
            if ($requested === null) {
                $selected = $ctx->ui->select('Antigravity ' . $config['name'], array_keys($choices), 60_000);
                if ($selected === null) {
                    return ['ok' => true, 'message' => 'Selection cancelled.'];
                }
                $requested = $choices[$selected] ?? null;
            }
            $value = $requested;
            if ($value === null || !in_array($value, $choices, true)) {
                return ['ok' => false, 'message' => 'Value is not offered by this ACP session.'];
            }
            $this->abort->signal->throwIfAborted();
            if ($value !== $config['currentValue']) {
                $reply = $this->client->request('session/set_config_option', ['sessionId' => $this->remoteId, 'configId' => $config['id'], 'value' => $value], signal: $this->abort->signal);
                if (!is_array($reply['configOptions'] ?? null)) {
                    throw new RuntimeException('ACP did not return updated session configuration');
                }
                // The model choice can change the available thinking levels. Use the full new catalog.
                $this->configOptions = $reply['configOptions'];
                $config = $this->config($category);
                if ($config === null || $config['currentValue'] !== $value) {
                    throw new RuntimeException('ACP did not confirm the selected value');
                }
            }
            foreach ($config['options'] as $option) {
                if (($option['value'] ?? null) === $value && is_string($option['name'] ?? null)) {
                    return ['ok' => true, 'message' => 'Antigravity ' . $config['name'] . ': ' . $option['name'] . ' [' . $value . ']'];
                }
            }
            throw new RuntimeException('Selected ACP value has no display name');
        });
    }

    private function config(string $category): ?array
    {
        foreach ($this->configOptions as $config) {
            if (is_array($config) && ($config['category'] ?? null) === $category && ($config['type'] ?? null) === 'select'
                && is_string($config['id'] ?? null) && is_string($config['name'] ?? null) && is_string($config['currentValue'] ?? null)
                && is_array($config['options'] ?? null)) {
                return $config;
            }
        }
        return null;
    }

    /** Share lifecycle, authorization and shutdown between prompts and session configuration. */
    private function withSession(ExtensionContext $ctx, Closure $run): mixed
    {
        if (!$ctx->hasUi || $ctx->session === null || !$ctx->isProjectTrusted() || !$ctx->isIdle() || $ctx->isIncognito()) {
            throw new RuntimeException('Antigravity requires an idle, trusted interactive pig session (not incognito)');
        }
        if ($this->active !== null) {
            throw new RuntimeException('An Antigravity turn is already running');
        }
        if ($this->owner !== null && $this->owner !== $ctx->session) {
            throw new RuntimeException('Different pig session; close the ACP conversation first');
        }
        $this->owner = $ctx->session;
        $this->active = $ctx;
        $controller = $this->abort = new AbortController();
        $listener = $ctx->signal?->onAbort(static fn (string $reason) => $controller->abort($reason));
        $this->text = '';
        $this->hostApproval = null;
        try {
            $ctx->signal?->throwIfAborted();
            if ($this->client === null) {
                $tools = array_column($this->catalog(), 'name');
                $loadout = $ctx->session->loadout();
                $root = ToolSet::operations() === null && $loadout !== null ? realpath($ctx->session->cwd()) : false;
                $this->grantRoot = is_string($root) && $root !== DIRECTORY_SEPARATOR ? $root : null;
                // An extension can replace a built-in under the same name; its semantics are
                // not implied by that name, so it does not receive the project-wide grant.
                $grantable = $this->grantRoot === null ? [] : array_values(array_diff($tools, $loadout->customToolNames()));
                $label = $this->grantRoot === null ? 'Start with per-call review' : 'Allow project reads for this session';
                $scope = $this->grantRoot === null ? 'No local project scope available; host calls require review.' : 'Grant built-in project reads inside: ' . $this->grantRoot . ' (' . ($grantable === [] ? 'none' : implode(', ', $grantable)) . ').';
                $message = 'Antigravity uses its own native permissions in a temporary workspace. Native actions do not pass pig hooks. ' . $scope . ' Pig permission hooks still apply; ACP permission requests remain interactive.';
                if ($ctx->ui->select('Start Antigravity ACP?' . "\n" . $message, ['Reject', $label], 60_000, 'permission') !== $label) {
                    throw new RuntimeException('Antigravity session not approved');
                }
                $this->grantedReads = $grantable;
                $controller->signal->throwIfAborted();
                $this->start();
            }
            return $run();
        } catch (Throwable $error) {
            try {
                $this->close();
            } catch (Throwable $cleanup) {
                throw new RuntimeException($error->getMessage() . ' (ACP cleanup failed: ' . $cleanup->getMessage() . ')', 0, $error);
            }
            throw $error;
        } finally {
            if ($listener !== null) {
                $ctx->signal?->removeListener($listener);
            }
            $this->active = null;
            $this->abort = null;
            $this->hostApproval = null;
            $this->prompting = false;
            $ctx->ui->setStatus('agy', null);
            $ctx->ui->setWidget('agy-response', null);
        }
    }

    private function start(): void
    {
        $workspace = sys_get_temp_dir() . '/pig-agy-session-' . bin2hex(random_bytes(8));
        if (!mkdir($workspace, 0700)) {
            throw new RuntimeException('Could not create ACP temporary workspace');
        }
        $this->workspace = $workspace;
        $bridge = new ToolBridge($this->catalog(...), $this->execute(...), self::HOST_TOOLS);
        $this->server = new BridgeServer($bridge);
        $this->server->start();
        $this->client = ($this->connect)($workspace, $this->update(...), $this->permission(...));
        $signal = $this->abort?->signal;
        $init = $this->client->initialize($signal);
        $caps = $init['agentCapabilities'] ?? [];
        if (($caps['mcpCapabilities']['http'] ?? false) !== true) {
            throw new RuntimeException('ACP does not support HTTP MCP');
        }
        $this->canClose = isset($caps['sessionCapabilities']['close']);
        $session = $this->client->request('session/new', ['cwd' => $workspace, 'mcpServers' => [$this->server->descriptor()]], signal: $signal);
        $id = $session['sessionId'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new RuntimeException('ACP session/new returned no session ID');
        }
        $this->remoteId = $id;
        $this->configOptions = is_array($session['configOptions'] ?? null) ? $session['configOptions'] : [];
    }

    /** Do not advertise tools between turns or while a normal pig turn owns the session. */
    private function catalog(): array
    {
        $ctx = $this->active;
        if ($ctx === null || !$ctx->isIdle() || !$ctx->isProjectTrusted() || $this->abort?->signal->aborted()) {
            return [];
        }
        return array_values(array_filter($ctx->session->allTools(), static fn (array $tool): bool => $tool['active'] && $tool['exposure'] === 'direct' && in_array($tool['name'], self::HOST_TOOLS, true)));
    }

    private function execute(string $name, array $args): AgentToolResult
    {
        $ctx = $this->active;
        $signal = $this->abort?->signal;
        if (!$this->prompting || $ctx === null || $signal === null || $this->hostBusy || $this->approvalBusy || !in_array($name, array_column($this->catalog(), 'name'), true)) {
            throw new RuntimeException('Pig tool is not allowed for this ACP turn');
        }
        $this->hostBusy = true;
        try {
            $approved = $this->consumeHostApproval($name, $args) || $this->inGrantedScope($ctx, $name, $args);
            if (!$approved) {
                $display = json_encode((object) $args, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                // Never approve a truncated script or argument list.
                if (strlen($display) > 16_384 || !$this->ask($ctx, 'Antigravity requests pig tool: ' . $name, $display)) {
                    throw new RuntimeException('Pig tool permission denied');
                }
            }
            $signal->throwIfAborted();
            if ($this->active !== $ctx || !in_array($name, array_column($this->catalog(), 'name'), true)) {
                throw new RuntimeException('Pig tool was disabled during confirmation');
            }
            // The original session's hooked execution path also validates arguments and permissions.
            return $ctx->session->executeTool($name, $args, $signal);
        } finally {
            $this->hostBusy = false;
        }
    }

    /** One-time ACP approval is a receipt for exactly one matching host invocation. */
    private function consumeHostApproval(string $name, array $args): bool
    {
        $receipt = $this->hostApproval;
        $this->hostApproval = null;
        if ($receipt === null || $receipt['name'] !== $name) {
            return false;
        }
        $expected = $receipt['args'];
        ksort($expected);
        ksort($args);
        return $expected === $args;
    }

    private function inGrantedScope(ExtensionContext $ctx, string $name, array $args): bool
    {
        $root = $this->grantRoot;
        $loadout = $ctx->session->loadout();
        if ($root === null || $loadout === null || in_array($name, $loadout->customToolNames(), true) || !in_array($name, $this->grantedReads, true) || ToolSet::operations() !== null || realpath($ctx->session->cwd()) !== $root) {
            return false;
        }
        $path = $args['path'] ?? ($name === 'read' ? null : '.');
        if (!is_string($path) || $path === '' || str_contains($path, "\0")) {
            return false;
        }
        $resolved = realpath($name === 'read' ? Paths::resolveForRead($path, $ctx->session->cwd()) : Paths::resolve($path, $ctx->session->cwd()));
        return is_string($resolved) && ($resolved === $root || str_starts_with($resolved, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR));
    }

    private function permission(array $params): ?string
    {
        // Receipts never survive another permission decision.
        $this->hostApproval = null;
        $ctx = $this->active;
        if (!$this->prompting || $ctx === null || $this->hostBusy || $this->approvalBusy || !$ctx->isIdle() || $this->remoteId === null || ($params['sessionId'] ?? null) !== $this->remoteId || $this->abort?->signal->aborted()) {
            return null;
        }
        $call = $params['toolCall'] ?? null;
        if (!is_array($call) || !is_string($call['title'] ?? null) || !is_array($params['options'] ?? null)) {
            return null;
        }
        $allow = null;
        $reject = null;
        foreach ($params['options'] as $option) {
            if (is_string($option['optionId'] ?? null)) {
                if (($option['kind'] ?? null) === 'allow_once') {
                    $allow = $option['optionId'];
                } elseif (($option['kind'] ?? null) === 'reject_once') {
                    $reject = $option['optionId'];
                }
            }
        }
        if ($allow === null) {
            return $reject;
        }
        // Ask for the exact operation, not only the model-supplied title. Incomplete or huge
        // operation details cannot be reviewed safely and are denied.
        if (!array_key_exists('rawInput', $call) || $call['rawInput'] === null) {
            return $reject;
        }
        $details = json_encode(['title' => $call['title'], 'kind' => $call['kind'] ?? '-', 'input' => $call['rawInput']], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        if (strlen($details) > 16_384) {
            return $reject;
        }
        $this->approvalBusy = true;
        try {
            if (!$this->ask($ctx, 'Antigravity tool permission (once)', $details)) {
                return $reject;
            }
            if ($this->active !== $ctx || $this->abort?->signal->aborted()) {
                return null;
            }
            // On agy, rawInput includes a display-only toolSummary. An exact, recognized
            // MCP call approved here need not open a duplicate host dialog. Native calls
            // and unfamiliar payloads never create a host receipt.
            if (($call['kind'] ?? null) === 'other' && is_array($call['rawInput'])) {
                foreach (array_column($this->catalog(), 'name') as $name) {
                    $canonical = 'mcp_pig-tools_' . $name;
                    if (in_array($call['title'], [$canonical, 'Run ' . $canonical], true)) {
                        $args = $call['rawInput'];
                        unset($args['toolSummary']);
                        $this->hostApproval = ['name' => $name, 'args' => $args];
                        break;
                    }
                }
            }
            return $allow;
        } finally {
            $this->approvalBusy = false;
        }
    }

    private function ask(ExtensionContext $ctx, string $title, string $details): bool
    {
        // A confirm() dialog puts Yes first. Here Enter alone must not grant an external action.
        return $ctx->ui->select($title . "\n" . $details, ['Reject', 'Allow once'], 60_000, 'permission') === 'Allow once';
    }

    private function update(array $params): void
    {
        if ($this->remoteId === null || ($params['sessionId'] ?? null) !== $this->remoteId) {
            return;
        }
        $update = $params['update'] ?? [];
        if (($update['sessionUpdate'] ?? null) === 'config_option_update' && is_array($update['configOptions'] ?? null)) {
            $this->configOptions = $update['configOptions'];
            return;
        }
        $ctx = $this->active;
        if ($ctx !== null && $this->prompting && ($update['sessionUpdate'] ?? null) === 'agent_message_chunk' && is_string($update['content']['text'] ?? null)) {
            $this->text .= $update['content']['text'];
            // A bounded live preview; the complete answer is displayed after the command.
            $lines = explode("\n", $this->text);
            $ctx->ui->setWidget('agy-response', array_map(static fn (string $line): string => mb_strimwidth($line, 0, 240, '…', 'UTF-8'), array_slice($lines, -8)));
        }
    }

    public function close(): void
    {
        $client = $this->client;
        $id = $this->remoteId;
        $cancel = $this->active !== null;
        $this->abort?->abort('Antigravity session closed');
        $this->client = null;
        $this->remoteId = null;
        $this->owner = null;
        $this->configOptions = [];
        $this->prompting = false;
        $this->grantRoot = null;
        $this->grantedReads = [];
        $this->hostApproval = null;
        $this->server?->stop();
        $this->server = null;
        try {
            if ($client !== null) {
                if ($id !== null && $cancel) {
                    $client->notify('session/cancel', ['sessionId' => $id]);
                } elseif ($id !== null && $this->canClose) {
                    $client->request('session/close', ['sessionId' => $id], 5);
                }
            }
        } finally {
            $this->canClose = false;
            try {
                $client?->close();
            } finally {
                if ($this->workspace !== null && is_dir($this->workspace) && scandir($this->workspace) === ['.', '..']) {
                    rmdir($this->workspace);
                }
                $this->workspace = null;
            }
        }
    }
}
