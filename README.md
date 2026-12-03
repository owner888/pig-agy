# pig-agy (experimental)

A pure-PHP integration of Google's official Antigravity CLI with pig. ACP carries agent events; a local MCP bridge routes selected tools back to the owning pig session rather than build another tool runner. No Google tokens or internal API requests are handled by this package.

[简体中文](README.zh-CN.md)

## Current milestone

This package provides an interactive ACP Agent integration, **not a model provider**. It starts the official agy only when the person invokes `/agy chat` or a configuration command, submits a reviewed `/agy handoff`, or sends input after explicitly enabling `/agy on` (or reopening an Antigravity-owned session), and approves the new session connection.

- Reuses pig's asynchronous JSON-RPC stdio transport for ACP.
- An ephemeral authenticated loopback HTTP MCP endpoint advertises the currently allowed tools and checks availability on every invocation.
- The official Agent retains its native conversation, model and thinking options. Pig executes only the host MCP tool requests through its existing callable-tool pipeline and permission hooks; observed native ACP tool notifications never execute again in pig.
- Supports streamed text and reasoning, image prompt capability checks, explicit cancellation, persistent ACP binding and official quota queries. Parallel MCP calls are not supported yet.
- Only model-visible text and images are returned. UI details and programmatic-only structured outputs are not exported.
- Incoming ACP permission requests default to cancellation. The dialog offers only the options the server itself sent, with the server's Always allow for this conversation first (Enter takes it) when offered, then Allow once, then Reject; Escape cancels into a refusal. A choice is echoed back as the server's own option ID; no approval is invented. This is **not** proof that all native agy tools are restricted.

## Google service boundaries

The current [Antigravity Terms of Service, section 6](https://antigravity.google/terms) and [FAQ](https://antigravity.google/docs/faq) permit running the unmodified harness through supported interfaces, including an ACP UI, headless delegation, and standard MCP tools. They prohibit repurposing it as a raw model proxy for an external agent loop. pig-agy preserves Antigravity as the agent and its native session history and permissions, rather than replace its system identity or use it as an inference backend. For direct Gemini API or Agent Platform access, use pig's existing Google providers instead. See also [Google's clarification about provider-style integrations](https://github.com/google-antigravity/antigravity-cli/issues/1701).

## Interactive Agent mode

After loading the extension, in an interactive trusted pig project:

```text
/model agy
/agy thinking
/agy mode
/agy usage
Read README.md using the pig read tool and summarize it.
Ask a follow-up question about it.
/agy cancel
/agy close
/new
```

On pig 2.0.63 or later, `/model` lists the CLI's own models directly as `agy/<official-model-id>` rows (from `agy models`, fetched once on first use) and choosing one starts or resumes the conversation on that model. An id there carries the effort (`gemini-4-neon-high`); pig-agy splits it into the ACP session's model and thinking-level options, so both change and the footer shows the actual pair. `/model agy/<official-model-id>` types the same choice; the single `agy` row remains only until that catalogue is known. The Web model dropdowns list the same entries. The `agy` external Agent action is distinct from the `antigravity` model Provider; it does not register or replace that Provider. The native footer model line shows the actual ACP model/effort/mode, with no extra routing line. `/agy on` remains a compatibility entry for older pig releases. Selecting agy activates its input route before ACP setup or model selection can suspend. Setup failures leave the route selected rather than starting an ordinary pig model. Once `session/new` returns a conversation ID, the pig session belongs exclusively to Antigravity even if subsequent mode or model configuration fails. `/agy off` is available only before ownership; `/agy close` closes and forgets the remote conversation but keeps ownership (next input starts a new ACP conversation). Use `/new` to return to an ordinary pig session. Normal pig sessions remain unchanged. Built-in and extension slash commands retain their normal handling; other slash/file prompts and background input reaching the input hook are blocked while agy is selected, including before the conversation exists. Queued ordinary pig turns are not forwarded, and ACP errors never fall back to a pig model. `/agy chat <prompt>` remains a one-off entry; without a prompt it opens the editor. User images are forwarded unchanged only if the server advertises image prompts; the display record stores their count, not a second base64 copy. Each request sends only the raw message to the same official ACP conversation. No pig system prompt or transcript is replayed, and no pig model call is made. With pig 2.0.62 or later supporting durable records, live host tool events use the same native TUI and Web cards, and saved prompt, tool and reply display records replay without duplication. The Web answer and the terminal transcript both use the native assistant renderer, so a turn looks like any other model's: no Antigravity header, `You` or `Antigravity reply` labels. Bounded in-flight text/reasoning streams in the transcript itself, scrolling with the conversation. All display records have empty model content, so they do not enter another pig model's context. Older pig hosts without durable records retain the previous TUI Markdown/tool-card transcript and RPC/Web text/status fallback. The official CLI retains its own ACP history. Native ACP tool notifications are observations only; pig MCP tool cards come from actual host execution, not from replaying those notifications. Actual pig host calls keep their real arguments, content blocks (including images), partial results and renderer details using pig's existing session codec. With pig 2.0.59 or later (`createToolExecutionComponent`), TUI live and saved cards use the same native tool definition and registered renderer chain as ordinary pig, including codemode and custom extension renderers. Web reuses its own native card component, not PHP render callbacks. Earlier pig-agy JSONL display records stored only previews, so they continue using the existing generic card; new calls in those same saved sessions retain full results. Ordinary pig's own historical tool messages are unchanged. Observed native agy actions also use generic status cards; their raw arguments/results are not duplicated into the pig record. Closing, switching or reloading the pig session closes the subprocess and bridge, not the saved binding. Owned sessions also block ordinary pig model turns and pig model compaction/branch-summary requests through the existing hooks; unrelated direct one-off calls by other extensions are not part of input routing.

Press the normal pig interrupt key (Esc by default) during a TUI ACP prompt, or run `/agy cancel` in an interactive host. Host calls are aborted immediately and pig-agy sends the official `session/cancel` notification. Acknowledged cancellation retains partial text, tool status and the live conversation; if the server does not acknowledge within five seconds, the connection is closed and the saved binding remains available for explicit later resume. Permission dialogs still receive Escape so they can close. No request is retried automatically. A disconnected saved conversation may be resumed on the next explicit operation after the normal approval.

### Resume an ACP conversation

When pig saves a session, pig-agy stores only the opaque official ACP conversation ID and its generated temporary-workspace name in a local custom entry, outside model context. ACP-only sessions are persisted using pig's existing session mechanism even when no pig model has run. Reopening the same pig session automatically restores Antigravity input routing. Sending a prompt (or selecting a configuration) resumes the official conversation via `session/resume` after explicit project/tool scope approval. No prior messages are replayed to either model; the server's current model, thinking and mode are retained. A fresh MCP bridge is supplied, and local permission grants are not restored automatically.

The binding is scoped to the pig session ID, not its branch: `/tree` does not rewind the independent ACP history, and a fork/new pig session does not inherit the remote conversation. `/agy close` forgets the remote binding but not ownership; next input creates a new official conversation. If the server refuses resume, the extension reports it rather than silently starting a new conversation. The temporary native workspace is reused when present (or recreated empty after OS cleanup); it is not durable project storage. `--no-session` has no persistent binding. Real CLI 1.5.22 resumed an empty conversation after closing it and restarting the subprocess, without a model prompt.

### Delete linked conversations

With pig 2.0.58 or later (`registerSessionDeletionHandler`), deleting an Antigravity-owned session in the normal `pig -r` or `/resume` list cleans up its official CLI conversations before removing the local JSONL. Pig's existing delete authorization is sufficient; there is no second agy prompt. Every saved ACP ID (including prior conversations closed with `/agy close`) is checked against that exact pig session's owner and deleted individually through the official CLI. An already missing ID counts as cleaned; any other failure keeps the local session for retry. External history deletion is permanent even if the local JSONL goes to the system trash. Install and enable pig-agy as a user package for startup-picker cleanup; older pig versions do not have the hook. Multi-user SQL Web sessions cannot use the daemon's CLI credentials for external deletion. The linked-delete path was verified against a newly created empty official CLI conversation: both the test JSONL and exact remote ID were gone, without a model prompt.

Active direct `read`, `find` and `grep` are offered to agy by default; `codemode` can be explicitly enabled as described below. When read is active and pig has discoverable skills, the compact `read_skill` catalog is also offered. The startup dialog explicitly grants the currently active built-in read tools for the local project in that ACP session. Existing paths are resolved before checking the scope; outside paths, symlinks escaping the project, newly activated tools, custom replacements and remote tool operations are not covered by that grant. A one-time ACP approval for the exact same MCP tool and arguments also avoids a duplicate host dialog; the receipt is consumed once. Choosing Always allow for a recognized host tool grants that tool for the rest of the ACP conversation, so neither agy nor pig asks again until the conversation is closed. Every host invocation still uses pig's existing tool pipeline and permission hooks. ACP permission requests themselves still need a selection from what the server offered; the menu opens on Always allow when the server sends it, and Escape refuses. No write, shell or model-only tools are exported directly.

agy runs in a temporary workspace with `--sandbox`, using its own native permissions (including pre-existing grants). Native agy actions **do not pass pig's tool hooks**. The temporary workspace is not a guarantee that native actions cannot access other permitted paths. First-session approval explains this distinction. Headless, untrusted and incognito pig sessions are refused. The default model is the CLI's current selection until the operator changes it.

In an Antigravity session, `/model` lists the same `agy/<id>` rows and switching one goes straight to that model and effort; `/agy model` and `/agy thinking` open pickers over the official ACP session's `configOptions` for the same selection. An exact advertised ID may also be supplied, e.g. `/agy model <id>` or `/agy thinking <level>`. Selection changes only the requested ACP session configuration and does not send a model prompt. Choosing a model refreshes the thinking options returned by the server; unavailable values are rejected locally. Existing ACP conversation history is retained. If no session exists, the first selection opens the same approved session as chat.

New ACP Agent sessions request the official `auto` execution mode by default, with `--sandbox` still enabled. `/agy mode` selects among the modes actually offered by the server; `/agy mode default`, `/agy mode plan` or `/agy mode auto` can select an advertised ID directly. The chosen mode lasts for the current session and appears in the response header. If `auto` is not offered, pig-agy reports that it retained the server mode. Auto is agy's own routine-action policy, not unconditional permission approval: mandatory ACP requests and pig's tool/script approval rules remain unchanged. Verified by a real CLI 1.5.22 empty-session configuration request. A subsequent live codemode request in `auto` still produced an ACP confirmation (`agy_tool_safety`, unsupported custom tool), even with the official MCP allow rule configured. Auto does not remove that confirmation.

For ordinary ACP MCP prompts, the operator can use Antigravity's official `/permissions` tool rules (for example `mcp(pig-tools/read)`, `mcp(pig-tools/find)`, `mcp(pig-tools/grep)`). This extension does not change the CLI's permission settings or override a mandatory confirmation. The local project grant expires when the ACP conversation closes.

### Turn off agy's own prompts (`agy.skipPermissions`)

With `{"agy": {"skipPermissions": true}}` in the person's global `~/.pig/agent/settings.json`, pig-agy adds the official `--dangerously-skip-permissions` to `agy acp`: agy stops asking for its own native actions. It is read from the global file only, so a cloned project cannot turn it on for you; `--sandbox` stays. This covers agy's native prompts, not pig's: host MCP tool calls still go through pig's hooks, and an MCP permission request that does arrive still needs a selection. Default off; restart pig after changing it (a `/reload` also re-reads extensions).

### Turn off pig's per-call host dialogs (`agy.skipHostReview`)

`{"agy": {"skipHostReview": true}}` in the same global file skips pig's own *Antigravity requests pig tool* dialog for each call, across tools and arguments, for the whole conversation. It is the same kind of choice as `agy.skipPermissions`: your own setting, never a project's, default off. Everything else still applies — pig's `tool_call`/`tool_result` hooks, codemode's sandbox and nested validation, and ACP permission requests that do arrive. Use it only where you accept that agy may run those host tools without being asked; `read`, `find`, `grep` and `codemode` are what it exposes.

### Answer the conversation-start dialog too (`agy.skipStartupApproval`)

`{"agy": {"skipStartupApproval": true}}` answers that one dialog for you, with nothing added to the transcript: the footer already names the Agent. Global settings only, default off. Without it the dialog still appears once per conversation.

## Lightweight project context and Skills

At new/resume, after the ordinary ACP startup approval, pig-agy appends only applicable trusted local project rule files through the officially advertised append-only ACP facility. It does not append pig's full system prompt, global home instructions, transcript, tool schemas or another agent workflow. Applicable rules within the same git project are included up to a 12 KB budget; larger files are referenced by project-relative path rather than cut mid-rule. If append is unavailable, the extension reports it and leaves the files available through pig read, not through a hidden prompt fallback.

The `read_skill` MCP tool lists concise names/descriptions of pig's currently discoverable skills (respecting `disable-model-invocation`). It is available only while pig's direct read tool is active. A named skill read is approved on demand, then goes through the real pig read tool and its permission hooks; only then are its contents and resource-directory location returned. Skill bodies and absolute paths are not copied into initial context. No additional model request is needed for project context or skill discovery.

## Optional codemode

Codemode is inactive and `model-only` by default in pig. To make it callable through ACP, explicitly opt in using pig's existing project settings (`.pig/settings.json`):

```json
{
  "defaultTools": ["+codemode"],
  "toolExposure": {"codemode": "direct"}
}
```

Merge these keys into existing settings, preserving other tool choices. Use this only in a trusted project. Restart pig after the change. Then, for example:

```text
/agy chat Use pig's codemode to read README.md through the read tool, then summarize it.
```

The bridge requires the exact `toolExposure.codemode` entry and an active direct codemode tool. A wildcard exposure or activation alone is not sufficient. The extension never changes this setting itself. Changing the exposure also makes codemode callable by other extensions in that pig session; remove the override to restore `model-only`.

Each script requires explicit review of its code, either through a matching ACP permission or a host dialog. Choosing Always allow for codemode is one explicit decision covering later scripts in that conversation; the sandbox and pig hooks still run every time. Codemode is excluded from the project read grant and can reach any tools that pig normally makes callable to its scripts, including tools with side effects. The existing codemode sandbox, nested tool validation and pig permission hooks remain in charge. Do not grant a script unless its contents are acceptable. No second PHP runner or pig core modification is used. The MCP description keeps the existing compact codemode introduction and discovery helpers, plus the currently available read/search PHP signatures, rather than repeating the full nested tool catalog. It recommends batching related work into one script, or using direct read for a single ordinary read. This avoids unnecessary discovery-only scripts without changing permissions. Default-off and exact opt-in, script rejection, successful nested read and nested hook denial are verified offline.

## Usage and quota

`/agy usage` queries the official `agy usage --json` subcommand on demand. The same quota source is available as **Antigravity CLI** in pig's `/usage` and Web Usage panel. Its weekly and five-hour remaining fractions and reset times are taken from the CLI's actual quota groups; unknown reset times remain unknown. No internal quota API or background polling is used.

When ACP sends `usage_update`, pig-agy displays the last reported context usage (`used / size`) in the existing footer context/model line when external Agent support is available (legacy status fallback otherwise) and includes it in completed TUI records. A cumulative cost is shown only if ACP reports an amount and currency. This is not pig's own token ledger or per-turn billing and is not mixed into it; when no value is reported, nothing is estimated. `/agy usage` also shows the current last-reported ACP context when available. Closing the ACP connection or switching pig sessions clears the separate indicator.

## Installation

Install the official [Antigravity CLI](https://antigravity.google/download/) and sign in through its own interface. With a current pig installed:

```sh
pig install git:github.com/owner888/pig-agy
```

The extension then loads in normal pig launches, including `pig -r` and `pig -c`; no temporary `--extension` argument is needed. To pin this experimental release, use `git:github.com/owner888/pig-agy@v0.1.11` instead. Use `pig update git:github.com/owner888/pig-agy` to update the unpinned package.

Resume an Antigravity-owned pig session with `pig -r` and type normally: its input mode restores automatically, and the first prompt reconnects its official ACP conversation. A previous ordinary pig conversation without an ACP binding is not replayed into Antigravity; use the reviewed task handoff below instead.

## Handoff an ordinary pig conversation

Open the original conversation with `pig -r`, then run:

```text
/agy handoff
```

This asks the currently selected pig model to produce a concise task handoff using pig's existing budget-aware branch summarization. It is a model request with the selected pig provider (normal usage may apply); it does not compact or modify the original conversation. Bulk tool results and ACP display-only records are excluded, and the summary prompt asks for goals, constraints, decisions, files and next steps without credentials, raw history or system instructions.

Review and edit the draft in the editor, then explicitly choose **Send reviewed handoff**. Only that approved text is sent as a normal user message to the official ACP agent, and the Antigravity input mode is enabled. Escape while generating or reviewing, or choosing Cancel, sends nothing to ACP. This is a task handoff rather than a lossless context/cache transfer; add any missing details during review.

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

This starts a single official ACP prompt in a disposable workspace, exposing only a synthetic echo tool. The tool returns a locally generated random value unknown to the model; success requires exactly one host permission-hook invocation, one tool execution, and the exact value in the final reply. If ACP requests permission, the operator must explicitly select a one-time approval by typing `y`. Other actions, non-interactive runs and additional permission requests are refused. The diagnostic selects only the one-time option even when the server also offers always. No model retry is performed. This diagnostic is never part of CI.

Real CLI 1.5.22 probes reached ACP confirmation for the MCP echo tool. The first requests were cancelled before host execution. A permission-shape inspection confirmed the display title `Run mcp_pig-tools_pig_echo_probe`, `kind: other` and the expected `rawInput.text`; the manual confirmation now recognizes that exact action. `--inspect-permission` submits one real prompt, cancels all permissions and blocks host tool execution while reporting only the protocol shape. A subsequent live run on 1.5.22 succeeded after the operator approved the one-time ACP request: one permission request, one pig permission-hook invocation, one tool execution, an exact match of the random verification string, and `end_turn`.

## Offline tests

With a pig checkout including its development dependencies next to this directory:

```sh
../pig/vendor/bin/phpunit --no-configuration --bootstrap tests/bootstrap.php tests/BridgeTest.php tests/AgentModeTest.php tests/TranscriptTest.php tests/InputRouterTest.php tests/ResumeTest.php tests/UsageTest.php tests/CancellationTest.php tests/HandoffTest.php tests/DeletionTest.php tests/ProjectContextTest.php
```

Set `PIG_DIR` if the pig checkout is elsewhere. The fixture starts a real PHP subprocess speaking ACP, connects to the local MCP bridge, discovers and invokes a synthetic echo tool, and emits text and reasoning updates. Tests also cover actual `tool_call` permission hooks, revoked tools, invalid arguments, missing authorization, abort and child exit. Agent mode tests exercise actual pig read/search tools in a temporary project, repeated prompts in one ACP conversation, dynamic model/thinking/mode selection and updates, scoped grants, one-time approval receipts, outside/symlink denials, host hooks and live tool removal; search tools report their normal missing-dependency error if fd/rg are absent. Transcript tests verify native observation/host card deduplication, partial status handling, actual TUI rendering and exclusion from pig's model context. Input routing tests verify explicit opt-in, automatic owned-session restoration, raw text and image forwarding, blocked pig prompts/compaction in owned sessions, and no fallback after refusal. Resume tests reopen a real pig session file and restore a fixture ACP conversation across two subprocesses, retaining mode, refreshing the bridge, and refusing cross-session bindings or implicit replacement after resume errors. Usage tests cover the official quota shape, unknown reset times, actual ACP context updates and absent cost; the real CLI quota fetch is also verified independently. No account or model requests are needed.

## Verification and limits

The synthetic ACP/MCP round trip is verified on a signed-in CLI. The developer also verified interactive read, codemode nested read and ordinary input routing in real terminals. Native-tool permission boundaries and remaining host tools still need separate verification. The durable native Web card/message integration is tested against synthetic ACP and browser fixtures; a real browser session still needs manual verification. This package does not register an underlying model Provider or bypass pig permissions or Google service restrictions.

References: [Antigravity ACP](https://antigravity.google/docs/cli/acp/), [ACP session setup](https://agentclientprotocol.com/protocol/session-setup), [Antigravity MCP](https://antigravity.google/docs/mcp/).
