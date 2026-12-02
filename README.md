# pig-agy (experimental)

A pure-PHP integration of Google's official Antigravity CLI with pig. ACP carries agent events; a local MCP bridge routes selected tools back to the owning pig session rather than build another tool runner. No Google tokens or internal API requests are handled by this package.

[简体中文](README.zh-CN.md)

## Current milestone

This checkout contains the ACP transport, tool bridge and an offline-tested `StreamApi` Provider adapter, **not yet a selectable model provider**. The extension does not start agy automatically or submit a model prompt. Live registration is gated on verification of native agy tool permissions, including when pig has no tools enabled.

- Reuses pig's asynchronous JSON-RPC stdio transport for ACP.
- An ephemeral authenticated loopback HTTP MCP endpoint advertises the currently allowed tools and checks availability on every invocation.
- The Provider parks an MCP call, emits a normal pig `ToolCall` and resumes the original ACP prompt with the matching `ToolResultMessage`. The agent loop records its normal tool cards and applies its permission hooks; native ACP tool notifications never execute again in pig.
- The adapter supports text and reasoning chunks, image prompt capability checks, and explicit cancellation. It replays visible history for a fresh top-level ACP turn in the API-authenticated prototype; native cross-turn session persistence, model discovery, and precise usage accounting are still pending. Parallel MCP calls are not supported yet.
- Only model-visible text and images are returned. UI details and programmatic-only structured outputs are not exported.
- Incoming ACP permission requests default to cancellation. An explicit UI callback can select only an offered one-time option, not persistent approval. This is **not** proof that all native agy tools are restricted.

## Google service boundaries

The current [Antigravity Terms of Service, section 6](https://antigravity.google/terms) and [FAQ](https://antigravity.google/docs/faq) permit running the unmodified harness through supported interfaces, including an ACP UI, headless delegation, and standard MCP tools. They prohibit repurposing it as a raw model proxy for an external agent loop. The Provider prototype therefore requires explicit `gemini-api-key` or `agent-platform` authentication, and never falls back to cached consumer OAuth. See also [Google's clarification about provider-style integrations](https://github.com/google-antigravity/antigravity-cli/issues/1701). The prospective subscription integration must preserve Antigravity as the agent and its native session history and permissions, rather than replace its system identity or use it as an inference backend.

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
../pig/vendor/bin/phpunit --no-configuration --bootstrap tests/bootstrap.php tests/BridgeTest.php tests/ProviderTest.php
```

Set `PIG_DIR` if the pig checkout is elsewhere. The fixture starts a real PHP subprocess speaking ACP, connects to the local MCP bridge, discovers and invokes a synthetic echo tool, and emits text and reasoning updates. The Provider tests use the actual pig Agent Loop and a real `tool_call` permission hook. Tests also cover revoked tools, invalid arguments, missing authorization, mismatched tool results, abort, child exit and explicit API authentication without consumer fallback. No account or model requests are needed.

## Before enabling live usage

The synthetic ACP/MCP round trip is verified on a signed-in CLI. Native-tool permission boundaries and real workspace use still need separate verification. The API-authenticated Provider additionally needs model discovery, exact usage reporting, and end-to-end tests for codemode and other active extension tools. A subscription-facing ACP client must keep Antigravity's agent loop and supported permission semantics intact. Neither path may bypass pig permissions or Google service restrictions.

References: [Antigravity ACP](https://antigravity.google/docs/cli/acp/), [ACP session setup](https://agentclientprotocol.com/protocol/session-setup), [Antigravity MCP](https://antigravity.google/docs/mcp/).
