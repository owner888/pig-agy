# pig-agy (experimental)

A pure-PHP integration of the official Antigravity CLI with pig using ACP. It is an external Agent, not a model Provider. No Google tokens or internal API requests are handled by this package.

[简体中文](README.zh-CN.md)

## Current development scope

Requires pig 2.0.65 or newer and its current extension API, including the read-only session manager and explicit persistence for external conversation bindings. It supports native ACP conversations again without exposing a writable `AgentSession`.

- Start or resume an approved native ACP conversation in a separate temporary workspace.
- Select the official Agent's model and thinking level in `/model`, the Web picker, or `/agy` commands.
- Stream replies and live status-only native tool cards, retain local display history, cancel, and resume the same saved conversation.
- The official Agent runs with its sandbox. Pig does not change its native permission mode. Every ACP permission request presented by this integration is reviewed individually, with rejection as the first choice; cancellation or incomplete details are denied.
- **Pig host tools, the MCP bridge and on-demand Skill file reads are not supported in this release.** No pig tool catalog, project files, system prompt or history are automatically sent to the external Agent. Optional project context is reviewed and explicitly approved before the next connection. Historical tool cards are still rendered from saved display records without executing them.

This is a development migration, not a tagged release. The retired host bridge, probe and fixtures have been removed; historical display data remains readable.

## Service boundaries

The official [Antigravity Terms of Service](https://antigravity.google/terms) and [FAQ](https://antigravity.google/docs/faq) govern use of the official CLI. This integration retains the native Agent and conversation, rather than repurposing it as a raw model proxy. For direct Gemini API access, use pig's existing Google providers.

## Run from this checkout

Install the official [Antigravity CLI](https://antigravity.google/download/) and sign in through its own interface. Use a pig checkout with the upstream message-object, registration-options, renderer context and resource metadata APIs (after 2.0.67):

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
/agy usage
/agy close
```

The first selection or chat opens the same explicit startup confirmation. The picker lists base model IDs; use `/thinking` or the Web thinking dropdown to select a level actually advertised by the active ACP session. `/agy thinking` remains available. Explicit legacy combined IDs are also accepted when ACP offers their base and level. Model/thinking changes do not submit model prompts. Native execution mode is controlled by the official Agent, not by pig.

The successful catalogue is saved in `agy-models.json` under the pig agent directory (normally `~/.pig/agent/`). The JSON stores base model IDs with separate `thinkingLevels`; older combined cache rows are grouped locally without another CLI call. `/model` and its completion never run the CLI; they use the local JSON and the in-process list. If the first background load is still running, reopen the picker when it finishes. Future startups reuse the saved catalogue without a network refresh. `/agy models refresh` explicitly replaces it in a normal trusted online session, for example after changing accounts or the official CLI. A failed refresh keeps the previous successful file and list. Private, offline and noninteractive startup never fetches it.

All `/agy` commands require a user-entered slash command. `/agy on` selects input routing, `/agy off` returns to ordinary pig only before an external conversation has established ownership. Once an ACP conversation is created, the pig session remains owned by Antigravity across branches and reopening; use `/new` for an ordinary pig conversation. Failed setup or resume never falls back to the pig model. Only raw user input and supported image attachments are forwarded. ACP messages are display-only in pig and do not enter another model's context.

Press the normal interrupt key (Esc by default) or the Web Stop control to cancel. Acknowledged cancellation retains the partial reply. If cancellation is not acknowledged within five seconds, the connection closes; the saved binding remains available for a later explicit resume. No request is automatically retried.

## Resume and deletion

`pig -r` can reopen an owned, persistent pig session and restore its saved ACP binding. The next explicit operation asks for approval and resumes the matching remote conversation. A refusal never silently creates a different one. `/agy close` forgets the remote binding, but not ownership; the next approved input starts a new conversation. The temporary workspace is not durable project storage. Non-persistent and incognito pig sessions cannot start this integration. An external-owned session cannot be converted into a private one in place; start a new private session instead.

Deleting an owned session through pig's normal session deletion flow also invokes the existing linked cleanup handler. It validates the exact owning session and saved remote IDs before cleanup; failure retains the local session for retry. External deletion can be permanent even if the local JSONL goes to trash. No live deletion is performed by the tests.

## Reviewed project context

Before opening an ACP connection, `/agy context` drafts only the already-loaded rules in the trusted project's directory (or its git root). Global rules, unrelated ancestors and over-budget data are excluded. Review or edit the exact text, then explicitly approve it; the next approved startup appends that text only if the official Agent advertises the append capability. Unsupported append stops startup without sending the text. The queued review is scoped to the current pig session, lives in memory, is consumed on connection and cleared by `/agy context clear`, close, reload or session replacement.

`/agy skills` lists the visible skill names and descriptions locally. It does not read Skill files or send them to the Agent. You can include relevant text manually in the reviewed context if needed.

## Handoff

In an ordinary pig conversation, `/agy handoff` asks the selected pig model to produce a concise task summary from the current effective conversation. Review and edit the draft, then explicitly approve sending the reviewed text. Cancelling sends nothing to ACP. It is not a replay of the system prompt or transcript.

## Usage and diagnostics

`/agy usage` queries the official CLI's quota on demand, also available as Antigravity CLI in `/usage` and the Web Usage panel. ACP context usage is displayed only when the server reports it; unknown amounts and reset times are not estimated.

`/agy doctor` initializes the official protocol and reports advertised capabilities. `/agy doctor session` performs the existing explicit empty-session diagnostic, without a model prompt or host tools. These are manual operations, not part of CI.

## Offline tests

With the pig checkout and its development dependencies next to this directory:

```sh
../pig/vendor/bin/phpunit --no-configuration --bootstrap tests/bootstrap.php tests
```

Set `PIG_DIR` if the pig checkout is elsewhere. The native fixture rejects host catalogs and unexpected context, validates the temporary workspace and session identity, and tests model/thinking selection, display records, explicit permission rejection, cancellation, resume and reviewed-context approval/refusal. No real account, model or CLI is used.

The suite includes protocol-only subprocess tests, native status events and historical card replay. It contains no host-tool execution path.
