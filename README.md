# pig-agy (experimental)

A pure-PHP integration of Google's official Antigravity CLI with pig. ACP carries agent events; a local MCP bridge routes selected tools back to the owning pig session rather than build another tool runner. No Google tokens or internal API requests are handled by this package.

[简体中文](README.zh-CN.md)

## Current milestone

This checkout includes an experimental interactive ACP Agent mode and an offline-tested `StreamApi` Provider adapter, **not yet a selectable model provider**. Agent mode starts agy only when the person invokes `/agy chat`, `/agy model` or `/agy thinking` and approves the new session. Provider registration remains gated on verification of native agy tool permissions, including when pig has no tools enabled.

- Reuses pig's asynchronous JSON-RPC stdio transport for ACP.
- An ephemeral authenticated loopback HTTP MCP endpoint advertises the currently allowed tools and checks availability on every invocation.
- The Provider parks an MCP call, emits a normal pig `ToolCall` and resumes the original ACP prompt with the matching `ToolResultMessage`. The agent loop records its normal tool cards and applies its permission hooks; native ACP tool notifications never execute again in pig.
- The Provider adapter supports text and reasoning chunks, image prompt capability checks, and explicit cancellation. It replays visible history for a fresh top-level ACP turn in the API-authenticated prototype. The separate interactive Agent mode retains the native ACP conversation across prompts and uses its advertised model and thinking options. Provider model discovery and precise usage accounting are still pending. Parallel MCP calls are not supported yet.
- Only model-visible text and images are returned. UI details and programmatic-only structured outputs are not exported.
- Incoming ACP permission requests default to cancellation. An explicit UI callback can select only an offered one-time option, not persistent approval. This is **not** proof that all native agy tools are restricted.

## Google service boundaries

The current [Antigravity Terms of Service, section 6](https://antigravity.google/terms) and [FAQ](https://antigravity.google/docs/faq) permit running the unmodified harness through supported interfaces, including an ACP UI, headless delegation, and standard MCP tools. They prohibit repurposing it as a raw model proxy for an external agent loop. The Provider prototype therefore requires explicit `gemini-api-key` or `agent-platform` authentication, and never falls back to cached consumer OAuth. See also [Google's clarification about provider-style integrations](https://github.com/google-antigravity/antigravity-cli/issues/1701). The subscription-facing Agent mode preserves Antigravity as the agent and its native session history and permissions, rather than replace its system identity or use it as an inference backend.

## Interactive Agent mode

After loading the extension, in an interactive trusted pig project:

```text
/agy model
/agy thinking
/agy chat Read README.md using the pig read tool and summarize it.
/agy chat Ask a follow-up question about it.
/agy close
```

Use `/agy chat` without a prompt to open the editor. Each request sends only the raw message to the same official ACP conversation. No pig system prompt or transcript is replayed, and no pig model call is made. The extension offers a live response preview and displays the final answer; the official CLI retains the ACP history. Closing, switching or reloading the pig session closes the subprocess and bridge. Starting an ordinary pig model turn cancels a running ACP turn.

Only active direct `read`, `find` and `grep` are currently offered to agy. The startup dialog explicitly grants the currently active built-in read tools for the local project in that ACP session. Existing paths are resolved before checking the scope; outside paths, symlinks escaping the project, newly activated tools, custom replacements and remote tool operations are not covered by that grant. A one-time ACP approval for the exact same MCP tool and arguments also avoids a duplicate host dialog; the receipt is consumed once. Other calls require a separate host review. Every host invocation still uses pig's existing tool pipeline and permission hooks. ACP permission requests themselves always require a one-time selection; the default menu choice is Reject. No write, shell or model-only tools are exported. In particular, `codemode` is intentionally `model-only` in pig and cannot be called via `executeTool()`; a supported host API is needed before exposing it here.

agy runs in a temporary workspace with `--sandbox`, using its own native permissions (including pre-existing grants). Native agy actions **do not pass pig's tool hooks**. The temporary workspace is not a guarantee that native actions cannot access other permitted paths. First-session approval explains this distinction. Headless, untrusted and incognito pig sessions are refused. The default model is the CLI's current selection until the operator changes it.

`/agy model` and `/agy thinking` open pickers using the official ACP session's `configOptions`. An exact advertised ID may also be supplied, e.g. `/agy model <id>` or `/agy thinking <level>`. Selection changes only the requested ACP session configuration and does not send a model prompt. Choosing a model refreshes the thinking options returned by the server; unavailable values are rejected locally. Existing ACP conversation history is retained. If no session exists, the first selection opens the same approved session as chat.

For ordinary ACP MCP prompts, the operator can use Antigravity's official `/permissions` tool rules (for example `mcp(pig-tools/read)`, `mcp(pig-tools/find)`, `mcp(pig-tools/grep)`). This extension does not change the CLI's permission settings or override a mandatory confirmation. The local project grant expires when the ACP conversation closes.

## Local diagnostics

Install the CLI using [Google's official instructions](https://antigravity.google/download/), then authenticate in its own UI when appropriate. To load the extension from this checkout:

```sh
pig --extension ./extensions/pig-agy.php
```

- `/agy doctor`: initialize ACP and report the server version and advertised HTTP MCP and system-prompt append capabilities.
- `/agy doctor session`: additionally try opening an empty ACP session with no MCP tools to check authentication; closes it if supported. Neither command submits a model prompt.

`AGY_BIN` optionally selects the executable; otherwise `agy` is resolved from `PATH`. No account information is read by the extension. An isolated official CLI 1.5.22 probe confirmed ACP v1, HTTP MCP, image prompts and system-prompt append; `session/new` returned `Authentication required` without sign-in. After official sign-in, session creation and closing succeeded. The diagnostic itself does not submit a model prompt.

## Manual live tool probe

After signing in to the official CLI, run from an interactive terminal:

```sh
php scripts/probe-tool.php --live
```

This starts a single official ACP prompt in a disposable workspace, exposing only a synthetic echo tool. The tool returns a locally generated random value unknown to the model; success requires exactly one host permission-hook invocation, one tool execution, and the exact value in the final reply. If ACP requests permission, the operator must explicitly select a one-time approval by typing `y`. Other actions, non-interactive runs, additional permission requests and persistent approvals are refused. No model retry is performed. This diagnostic is never part of CI.

Real CLI 1.5.22 probes reached ACP confirmation for the MCP echo tool. The first requests were cancelled before host execution. A permission-shape inspection confirmed the display title `Run mcp_pig-tools_pig_echo_probe`, `kind: other` and the expected `rawInput.text`; the manual confirmation now recognizes that exact action. `--inspect-permission` submits one real prompt, cancels all permissions and blocks host tool execution while reporting only the protocol shape. A subsequent live run on 1.5.22 succeeded after the operator approved the one-time ACP request: one permission request, one pig permission-hook invocation, one tool execution, an exact match of the random verification string, and `end_turn`.

## Offline tests

With a pig checkout including its development dependencies next to this directory:

```sh
../pig/vendor/bin/phpunit --no-configuration --bootstrap tests/bootstrap.php tests/BridgeTest.php tests/ProviderTest.php tests/AgentModeTest.php
```

Set `PIG_DIR` if the pig checkout is elsewhere. The fixture starts a real PHP subprocess speaking ACP, connects to the local MCP bridge, discovers and invokes a synthetic echo tool, and emits text and reasoning updates. The Provider tests use the actual pig Agent Loop and a real `tool_call` permission hook. Tests also cover revoked tools, invalid arguments, missing authorization, mismatched tool results, abort, child exit and explicit API authentication without consumer fallback. Agent mode tests exercise actual pig read/search tools in a temporary project, repeated prompts in one ACP conversation, dynamic model/thinking selection and updates, scoped grants, one-time approval receipts, outside/symlink denials, host hooks and live tool removal; search tools report their normal missing-dependency error if fd/rg are absent. No account or model requests are needed.

## Before enabling the Provider

The synthetic ACP/MCP round trip is verified on a signed-in CLI. The developer also verified interactive `/agy chat` with the pig read tool in a separate live terminal after scoped-grant deduplication. The native-tool permission boundaries and remaining host tools still need separate live verification. The API-authenticated Provider additionally needs model discovery, exact usage reporting, and end-to-end tests for codemode and other active extension tools. A subscription-facing ACP client must keep Antigravity's agent loop and supported permission semantics intact. Neither path may bypass pig permissions or Google service restrictions.

References: [Antigravity ACP](https://antigravity.google/docs/cli/acp/), [ACP session setup](https://agentclientprotocol.com/protocol/session-setup), [Antigravity MCP](https://antigravity.google/docs/mcp/).
