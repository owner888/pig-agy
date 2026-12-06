# pig-agy (experimental)

A pure-PHP integration of the official Antigravity CLI with pig using ACP. It is an external Agent, not a model Provider. No Google tokens or internal API requests are handled by this package.

[简体中文](README.zh-CN.md)

## Current development scope

Requires pig 2.0.68 or newer and its current extension API, including the read-only session manager and explicit persistence for external conversation bindings. It supports native ACP conversations again without exposing a writable `AgentSession`.

- Start or resume an approved native ACP conversation in a separate temporary workspace.
- Select the official Agent's model and thinking level in `/model`, the Web picker, or `/agy` commands.
- Stream replies and live native tool cards, retain local display history, cancel, and resume the same saved conversation.
- **Pig host tools reach the Agent through a session-scoped HTTP MCP bridge.** The bridge is a loopback endpoint with a per-conversation bearer token, started with the ACP connection and closed with it. It opens the full pig coding toolset for the Agent (`read`, `edit`, `write`, `bash`, `read_skill`, plus `fffind`/`ffgrep` from the pig-fff extension when installed and the built-in `find`/`grep` otherwise) and exposes `codemode` by default **for that ACP-owned session only**; ordinary pig sessions keep their own tool exposure, and an explicit `toolExposure.codemode: hidden` keeps codemode off here too. The ACP-owned session's previous tool loadout is restored when the connection closes. Everything runs through pig's own `AgentSession::executeTool()`: schema validation, `tool_call` hooks and the codemode sandbox still apply, and a cached listing never authorizes a disabled tool.
- Every confirmation is reviewed by default: the conversation start, each pig host call, and each ACP permission request (the server's own `allow_always` is the first choice when it offers one). The person's global settings may answer them instead: `agy.skipPermissions` adds the official `--dangerously-skip-permissions` (the sandbox stays), `agy.skipHostReview` answers pig's per-call host dialog, and `agy.skipStartupApproval` answers the conversation-start dialog. These are read from the person's own file only, never a project's.
- No static project-context copy is appended. Antigravity reads pig's project files on demand through the host read and search tools, under the project-read grant and pig's own hooks; pig's system prompt, transcript and tool results are never sent automatically.

## Service boundaries

The official [Antigravity Terms of Service](https://antigravity.google/terms) and [FAQ](https://antigravity.google/docs/faq) govern use of the official CLI. This integration retains the native Agent and conversation, rather than repurposing it as a raw model proxy. For direct Gemini API access, use pig's existing Google providers.

## Run from this checkout

Install the official [Antigravity CLI](https://antigravity.google/download/) and sign in through its own interface. Use pig 2.0.68 or newer with the upstream message-object, registration-options, renderer context and resource metadata APIs:

```sh
pig --extension ./extensions/pig-agy.php
```

`AGY_BIN` optionally selects the official executable; otherwise `agy` is resolved from `PATH`. Loading the extension does not start ACP or send a model prompt. The first normal trusted online interactive session without a saved catalogue runs the official read-only `agy models` command in the background.

## Interactive Agent

Select `agy/<model-id>` from `/model` or the Web picker, or use:

```text
/agy model
/agy models refresh
/agy thinking
/agy chat [prompt]
/agy cancel
/agy compact
/agy usage
/agy close
```

The first selection or chat opens the same explicit startup confirmation. The picker lists base model IDs; use `/thinking` or the Web thinking dropdown to select a level actually advertised by the active ACP session. `/agy thinking` remains available. Explicit legacy combined IDs are also accepted when ACP offers their base and level. Model/thinking changes do not submit model prompts. A new conversation asks the official server to use its `auto` mode when it advertises one; the saved native mode is retained on resume. Pig never synthesizes a permission reply in place of the server's own options. `agy.skipPermissions` adds the official `--dangerously-skip-permissions` when the person asks for it in their global settings; `--sandbox` remains.

The successful catalogue is saved in `agy-models.json` under the pig agent directory (normally `~/.pig/agent/`). The JSON stores base model IDs with separate `thinkingLevels`; older combined cache rows are grouped locally without another CLI call. `/model` and its completion never run the CLI; they use the local JSON and the in-process list. If the first background load is still running, reopen the picker when it finishes. Future startups reuse the saved catalogue without a network refresh. `/agy models refresh` explicitly replaces it in a normal trusted online session, for example after changing accounts or the official CLI. A failed refresh keeps the previous successful file and list. Private, offline and noninteractive startup never fetches it.

All `/agy` commands require a user-entered slash command. `/agy on` selects input routing, `/agy off` returns to ordinary pig only before an external conversation has established ownership. Once an ACP conversation is created, the pig session remains owned by Antigravity across branches and reopening; use `/new` for an ordinary pig conversation. Failed setup or resume never falls back to the pig model. Only raw user input and supported image attachments are forwarded. ACP messages are display-only in pig and do not enter another model's context.

Press the normal interrupt key (Esc by default) or the Web Stop control to cancel. Acknowledged cancellation retains the partial reply. If cancellation is not acknowledged within five seconds, the connection closes; the saved binding remains available for a later explicit resume. No request is automatically retried.

## Resume and deletion

`pig -r` can reopen an owned, persistent pig session and restore its saved ACP binding. The next explicit operation asks for approval and resumes the matching remote conversation. A refusal never silently creates a different one. `/agy close` forgets the remote binding, but not ownership; the next approved input starts a new conversation. The temporary workspace is not durable project storage. Non-persistent and incognito pig sessions cannot start this integration. An external-owned session cannot be converted into a private one in place; start a new private session instead.

Deleting an owned session through pig's normal session deletion flow also invokes the existing linked cleanup handler. It validates the exact owning session and saved remote IDs before cleanup; failure retains the local session for retry. External deletion can be permanent even if the local JSONL goes to trash. No live deletion is performed by the tests.

## Project context

Nothing from the pig project is copied into the Agent's session. Antigravity runs in its temporary workspace and reads pig's real project files on demand through the host tools, so the content is always current and each call passes pig's `tool_call` hooks. The conversation-start grant allows project reads inside the pig project root; paths outside it and other tools still ask per call. `/agy context` no longer appends anything and only says so; there is no queued review to clear.

`/agy skills` lists the visible skill names and descriptions locally. It does not read Skill files or send them to the Agent; the Agent can read a named skill through the reviewed `read_skill` host tool.

## Compaction

ACP has no client-triggered compaction RPC. The Agent may advertise a `compact` slash command; `/agy compact` sends it once as a normal prompt when the connection is idle, and says so when no such command was advertised. Automatic compaction is on by default: after a turn, when the Agent reports at least 80% of its context window used, pig sends the advertised compact command once and re-arms only after usage drops below the threshold. Set `agy.autoCompact` to `false` in the person's global settings to turn the automatic request off; `/agy compact` remains available.

## Handoff

In an ordinary pig conversation, `/agy handoff` asks the selected pig model to produce a concise task summary from the current effective conversation. Review and edit the draft, then explicitly approve sending the reviewed text. Cancelling sends nothing to ACP. It is not a replay of the system prompt or transcript.

## Usage and diagnostics

`/agy usage` queries the official CLI's quota on demand, also available as Antigravity CLI in `/usage` and the Web Usage panel. ACP context usage is displayed only when the server reports it; unknown amounts and reset times are not estimated.

`/agy doctor` initializes the official protocol and reports advertised capabilities. `/agy doctor session` performs the existing explicit empty-session diagnostic, without a model prompt or host tools. These are manual operations, not part of CI.

### Live host-tool probe

`php scripts/probe-tool.php --live` is a separate manual diagnostic, never part of CI and never used by the extension at runtime. It uses the person's existing official CLI sign-in in an interactive terminal, starts the real bridge and one real `agy acp` session, registers a synthetic `pig_echo_probe` tool that returns an unpredictable value, and sends one prompt asking the model to call it. It then verifies the ACP HTTP MCP handshake, pig's `tool_call` gate, exactly one execution and the exact returned value; the permission request is shown and requires an explicit `y`. `--inspect-permission` sends the same one prompt but cancels every permission request, printing only sanitized metadata (session match, title, kind, field names, known synthetic values, offered option kinds) to diagnose official CLI protocol changes. Set `PIG_DIR` if the pig checkout is elsewhere.

## Offline tests

With the pig checkout and its development dependencies next to this directory:

```sh
../pig/vendor/bin/phpunit --no-configuration --bootstrap tests/bootstrap.php tests
```

Set `PIG_DIR` if the pig checkout is elsewhere. The native fixture requires the loopback host bridge, validates the temporary workspace and session identity, and tests model/thinking selection, host tool discovery and execution, the ACP and host confirmation flows, display records, explicit rejection, cancellation and resume. It also checks that the loaded project rules are not copied into `session/new`. No real account, model or CLI is used.

The suite includes protocol-only subprocess tests, an authenticated bridge round trip, native status events and historical card replay.
