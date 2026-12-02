# pig-agy (experimental)

A pure-PHP integration of Google's official Antigravity CLI with pig. ACP carries agent events; a local MCP bridge is intended to route selected tools back to the owning pig session rather than build another tool runner. No Google credentials or internal API requests are handled by this package.

[简体中文](README.zh-CN.md)

## Current milestone

This checkout is a protocol and tool-bridge prototype, **not yet a selectable model provider**. It does not start agy automatically or send a model prompt. Production registration is deliberately gated on live verification that agy's native tools cannot circumvent the host's permission checks (including when pig has no tools enabled). Do not use this prototype to run a live agent in a working repository.

- Reuses pig's asynchronous JSON-RPC stdio transport for ACP.
- An ephemeral authenticated loopback HTTP MCP endpoint advertises an explicitly allowed subset of currently active tools, and checks it again on invocation.
- The session adapter invokes `ExtensionContext::executeTool()`, preserving pig's schema checks and `tool_call` hooks. Unlike a regular provider tool-use round trip, this path does not yet record native tool cards or tool-use messages.
- Only model-visible text and images are returned. UI details and programmatic-only structured outputs are not exported.
- Incoming ACP permission requests are cancelled in the prototype, not automatically approved. This is **not** proof that all native agy tools are restricted.

## Local diagnostics

Install the CLI using [Google's official instructions](https://antigravity.google/download/), then authenticate in its own UI when appropriate. To load the extension from this checkout:

```sh
pig --extension ./extensions/pig-agy.php
```

Use `/agy doctor` to perform an ACP initialization handshake and report advertised HTTP MCP support. `AGY_BIN` optionally selects the executable; otherwise `agy` is resolved from `PATH`. No Google account information is read by the extension. The diagnostic does not create a model session or submit a prompt.

## Offline tests

With a pig checkout including its development dependencies next to this directory:

```sh
../pig/vendor/bin/phpunit --no-configuration --bootstrap tests/bootstrap.php tests/BridgeTest.php
```

Set `PIG_DIR` if the pig checkout is elsewhere. The fixture starts a real PHP subprocess speaking ACP, connects to the local MCP bridge, discovers and invokes a synthetic echo tool, and emits a text update. Tests also exercise pig's real tool gate, revoked tools, invalid arguments, missing authorization, timeout, abort and child exit. No account or model requests are needed.

## Before enabling a provider

Verify native-tool restriction with a disposable workspace and the official CLI; then implement normal provider streaming, tool-use recording, session isolation and cancellation, context/model discovery, skills, and end-to-end tests for codemode and other active extension tools. The tool bridge must not bypass pig settings, permissions or Google service restrictions.

References: [Antigravity ACP](https://antigravity.google/docs/cli/acp/), [ACP session setup](https://agentclientprotocol.com/protocol/session-setup), [Antigravity MCP](https://antigravity.google/docs/mcp/).
