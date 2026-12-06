# Changelog

## [0.1.16] - 2026-12-06

Requires pig 2.0.68 or newer.

### Added

- The host bridge's MCP `initialize.instructions` names the project root and tells the Agent to use pig's read/search/edit/write/bash tools for project files instead of creating deliverables in its disposable workspace or returning temporary `file://` links.
- The live transcript and Web/RPC preview show `Waiting for Antigravity…` from prompt submission until the first streamed chunk, so a slow model request no longer looks like a hang.

### Changed

- A message typed while the first session is still being created now says it is creating the session (informational), distinct from a turn still running (warning). Handoff, model refresh and compaction waits no longer assume a prompt turn.

## [0.1.15] - 2026-12-06

Requires pig 2.0.68 or newer.

### Added

- The session-scoped HTTP MCP host-tool bridge is back: a loopback endpoint with a per-conversation bearer token, started and closed with the ACP connection. It opens pig's full coding toolset for the Agent — `read`, `edit`, `write`, `bash`, `read_skill`, `fffind`/`ffgrep` when the pig-fff extension is installed (built-in `find`/`grep` otherwise) — and exposes `codemode` by default for the ACP-owned session only; ordinary pig sessions keep their own exposure, and an explicit `toolExposure.codemode: hidden` opts out. The session's previous tool loadout is restored when the connection closes. Every call goes through `AgentSession::executeTool()`, so schema validation, `tool_call` guards and the codemode sandbox still apply; a cached listing never authorizes a disabled tool.
- Host calls are drawn once as real pig tool cards with their actual name, arguments, result and duration; the matching ACP observation is not duplicated, and native agy notifications stay status-only. Historical records remain display-only.
- The person's `agy.skipPermissions`, `agy.skipHostReview` and `agy.skipStartupApproval` settings answer the official, host and startup confirmations again. They are read from the global settings file only; `agy.skipPermissions` adds the official `--dangerously-skip-permissions` and `--sandbox` stays.
- ACP permission review offers the server's own `allow_always` as the first choice when it sends one, then `Allow once`, then `Reject`; a recognized host call approved that way is not asked again until the conversation closes. The conversation-start dialog offers the project-read grant again, and a new conversation requests the server's `auto` mode when advertised.
- Manual and automatic compaction: `/agy compact` sends the Agent's advertised compact slash command once, and after each turn pig requests it automatically at 80% reported context usage (re-armed after usage drops; disable with `agy.autoCompact: false`). Nothing is sent when no compact command was advertised.
- The manual live probe is back: `scripts/probe-tool.php --live` verifies the real CLI bridge end to end with a synthetic unpredictable echo, and `--inspect-permission` prints sanitized permission metadata only. `ProbePermission` recognizes exactly the synthetic call and the server's `allow_once` option. It is never part of CI or the extension runtime.

### Changed

- Removed the static project-context append and its review queue. `/agy context` now only explains that Antigravity reads pig's project files on demand through the host read and search tools under the project-read grant, so the content is always current and no copy enters the Agent's system context. `/agy skills` remains local display only.

## [0.1.14] - 2026-12-06

Requires pig 2.0.68 or newer.

### Changed

- Match pig's `Skill.sourceInfo` resource metadata in the project-context fixtures. Skill summaries remain local, and no Skill files are read or sent to ACP.
- Match pig's upstream `MessageRenderOptions` and `ToolRenderContext`. Historical native tool cards retain the recorded call ID when available, and continue to display original arguments and results without executing a tool. Requires the matching pig checkout after 2.0.67.
- Use the upstream-compatible dialog options array for ACP choices and permission review; the explicit review and refusal defaults are unchanged.
- Use upstream-compatible command registration options; requires the matching pig checkout after 2.0.67.
- Use the upstream-compatible `sendMessage(message, options)` shape for native ACP display records. Requires the matching pig checkout after 2.0.67; history and execution behavior are unchanged.

## [0.1.13] - 2026-12-04

Requires pig 2.0.67 or newer.

### Changed

- Group the official catalogue's combined model/effort IDs into base models with separate `thinkingLevels` in both JSON and picker rows. Publish the active ACP session's actual thinking level/options through the new host descriptor; standard `/thinking` and the Web dropdown apply only the advertised ACP configuration. Existing combined IDs and saved version-1 cache rows remain readable without a new fetch. Requires pig 2.0.67 or newer.
- Persist the official model catalogue in `agy-models.json` after the first normal trusted online interactive startup. Warm it in the background only when missing; model picker and completion calls never launch `agy models`. Explicit `/agy models refresh` atomically replaces the saved list and preserves the last successful catalogue on failure. Private, offline and noninteractive startup does not fetch; no ACP connection is started by catalogue warming.

## [0.1.12] - 2026-12-04

Requires pig 2.0.65 or newer. This release uses the native ACP path; the former host-tool bridge is removed.

### Added

- `/agy models refresh` explicitly refreshes the model list, reporting failures and retaining the previous successful list without an automatic retry.
- `/agy context` reviews the already-loaded trusted project rules and queues only the exact confirmed text for the next approved ACP connection. Unsupported append refuses the connection before sending it; `/agy context clear` cancels the queued review. `/agy skills` shows names and descriptions locally without reading files or sharing them with the Agent.

### Changed

- Read binding and handoff records through the read-only session manager, and persist ownership by session-checked `appendEntry()`. Use the extension API for names, messages and privacy checks.
- Load on the current pig checkout without the removed working-directory accessor. Restore native ACP startup, prompts, model and thinking selection, display records, cancellation and resume with explicit startup consent and individual permission review. Do not change the native permission mode or share pig host tools or skills. Project context is shared only through the explicit review and supported append path described above.
- Use the current native display renderer for every prompt, with no older-host fallback or duplicate tool/prompt records. Retain the native card factory for historical custom messages.
- Removed the dormant host bridge, probes, host-only transcript producers and obsolete fixtures. Native observations now display live status-only cards; historical records remain readable without executing their tools.

### Fixed

- ACP ownership survives tree navigation and reopening by reading the full session's entries, not only its selected branch. Removing a store cannot return an owned conversation to ordinary pig input.
- Require the user-command context for every `/agy` command, so background extension messages cannot dispatch ACP prompts or configuration operations.

## [0.1.11] - 2026-12-03

### Added

- Stop works in the Web page during an ACP turn: it cancels the Agent (the same as Escape in the terminal) and the button follows the Agent's own busy state, not pig's streaming flag.

### Changed

- The active model is reported as the combined `model-effort` row the CLI catalogue carries, so a host marks the row actually in use.

## [0.1.10] - 2026-12-03

### Changed

- `/model` in an owned conversation lists the Agent's own models in one picker, as it did before ownership, instead of opening the ACP configuration dialog (with the pig that offers it; `/agy model` remains the picker over the session's `configOptions`). The current row is marked with the combined name the CLI reports (`model-effort`).

### Fixed

- An ACP conversation is named from the first prompt when it has no name, instead of staying `New session` for ever. pig names a session with a model call after its first turn, and an owned session never reaches that path.

## [0.1.9] - 2026-12-03

### Fixed

- The CLI catalogue is fetched on first use and awaited, so the Web model dropdowns list `agy` too; a `get_available_models` answered before the old background warm-up finished reported no models at all.
- A message typed while Antigravity was still setting up or finishing a turn goes back to the prompt with a notice instead of failing with `An Antigravity turn is already running`, and a model change asked mid-turn says to wait.

## [0.1.8] - 2026-12-03

### Fixed

- The live answer keeps the native assistant message's spacing: one blank line above its first prose block, one between thought and reply or before a tool card, and no extra one when a tool card starts it. Trailing blank lines from the ACP stream are trimmed, so the gap above a card is no longer several lines.

## [0.1.7] - 2026-12-03

### Added

- The personal setting `agy.skipPermissions` (default false) adds the official `--dangerously-skip-permissions` to `agy acp`, so agy stops asking for its own native actions. It is read from the person's global settings only, never a project file; `--sandbox` stays, pig's own host-tool dialogs and hooks are unchanged, and every ACP permission request still defaults to refusal.
- The personal setting `agy.skipHostReview` (default false) skips pig's own per-call host dialog for the whole conversation; pig's hooks, codemode's sandbox and any ACP permission request that arrives still apply. Global settings only, like `agy.skipPermissions`.
- The personal setting `agy.skipStartupApproval` (default false) answers the conversation-start dialog without adding anything to the transcript.
- Offer the server's own `allow_always` permission option as "Always allow (this conversation)", and the same choice on the host tool dialog. A recognized host tool then needs no further confirmation from either side until the ACP conversation closes. When the server offers it, that option is the menu's first and default choice (Enter takes it), followed by Allow once and Reject; Escape still refuses. Only options the server actually sends are shown, and an explicit choice outlives a later refusal toggle in the same conversation.

### Fixed

- Select the agy route before ACP initialization or model configuration can suspend, and block native pig turns while selected instead of closing a busy ACP connection to start one. Persist and claim ownership immediately after a returned conversation ID, so a later configuration failure cannot route input back to pig. Dispose a disconnected transport before the next explicit operation without retrying the failed request.

## [0.1.6] - 2026-12-03

### Changed

- Label the official ACP Agent `agy` in `/model` and the unconfigured footer, distinct from the `antigravity` model Provider.

## [0.1.5] - 2026-12-03

### Changed

- On pig 2.0.62 or later with durable `toolExecutionRenderer(persist: true)` support, forward actual host tool start/progress/result events into the shared native TUI/Web lifecycle. Save tool records once and use display-only native Web prompt/reply projection; retain older host fallback and old transcript replay. Native ACP observations are completed as status-only cards after host identification, never executed or copied as raw payloads.

## [0.1.4] - 2026-12-03

### Changed

- Select Antigravity through pig's `/model` external Agent action. In owned sessions `/model` delegates to the official ACP model picker, and the existing footer displays actual ACP model/effort/context without an extra routing or usage status line. `/agy on` remains a compatibility entry; no fake model Provider.

## [0.1.3] - 2026-12-03

### Changed

- Append only bounded trusted project rules through the official ACP append interface, and reduce the codemode description to its compact helpers plus active read signatures; do not inject pig's full system prompt or an extra agent workflow.

### Added

- Compact named `read_skill` MCP catalog, respecting pig skill discovery and using the existing approved read path on demand. No absolute skill paths or bodies in initial context.
- Preserve actual host tool arguments, partial/final content blocks and renderer details; reuse pig's shared native tool-card factory for live and historical display. Remove the separate nested-status/image-count/preview formatting for actual pig tool results.

## [0.1.2] - 2026-12-02

### Changed

- Antigravity-owned pig sessions restore ACP input routing automatically on resume. Ownership survives `/agy close`; normal pig prompts, background input and pig-model compaction/branch summaries are blocked in those sessions. Use `/new` for an ordinary pig session; forks do not inherit ownership.

### Added

- Linked deletion via pig's session deletion handler: clean every exact owned ACP conversation through the official CLI after pig's existing deletion authorization, without a second prompt. Preserve the local session on cleanup failure.

## [0.1.1] - 2026-12-02

### Added

- `/agy handoff` generates a budget-aware task summary using the selected pig model without modifying the original conversation. Edit and explicitly approve the draft before sending it as a normal ACP user message; cancel sends nothing. Enable Antigravity input after approval.

## [0.1.0] - 2026-12-02

### Added

- Experimental ACP transport on pig's asynchronous stdio implementation and `/agy doctor` for handshake diagnostics.
- Session-scoped authenticated MCP tool bridge with live allowlist checks and host permission hooks. Offline subprocess and session-gate tests.
- Real CLI 1.5.22 ACP initialization verified; empty session creation requires authentication. `/agy doctor session` reports this separately without a model prompt.
- Manual live MCP echo probe and optional one-time ACP permission callback. Verified on official CLI 1.5.22: after one-time operator approval, the real model invoked exactly one host tool through pig's permission hook and returned its unpredictable verification value.
- Experimental `/agy chat` and `/agy close`: retain the official ACP conversation, display streamed text, and expose only active direct read/find/grep tools with explicitly scoped session grants and one-time ACP approval deduplication. Pig hooks still run. Do not expose model-only codemode or write/shell tools; keep native agy permissions distinct. Interactive read verified by the developer in a live terminal.
- `/agy model` and `/agy thinking` select only options advertised by the official ACP session, preserving its conversation and refreshing dependent options. Real CLI 1.5.22 configuration discovery and `session/set_config_option` response verified without a model prompt.
- Optional codemode bridge when pig's exact `toolExposure.codemode` setting is `direct` and the tool is active. Scripts require individual approval (never the read grant), use the existing sandbox and nested hooks, and are verified offline with a nested read and a rejected nested read. Default and wildcard exposure do not export codemode. Real interactive codemode execution with nested read was reported by the developer; the official ACP log confirmed approved codemode calls. Include common project read signatures in the MCP description to reduce extra discovery scripts while keeping operator approval.
- Display completed ACP turns as TUI custom messages with empty model content, Markdown prompt/reply, model/effort, native observation status and actual pig tool cards. Stream bounded response/reasoning and tool-status previews, deduplicate MCP observations, and keep native raw tool payloads out of the display record. RPC/Web retains text/status fallback.
- `/agy mode` selects official ACP execution modes; new Agent sessions request supported `auto` by default with sandbox and unchanged pig/mandatory ACP permissions. Confirmed the official CLI 1.5.22 mode change in an empty session.
- `/agy on` and `/agy off` switch ordinary interactive input to/from the same ACP conversation without a pig model call. Keep slash/background prompts separate, reject queued pig input and never fall back after ACP failure. Forward user image attachments when advertised and record their count rather than duplicating their data.
- Persist the official ACP conversation binding in pig's local session metadata and resume it after reconnecting, with fresh tool-scope approval and MCP connection. ACP-only chats now explicitly persist the pig session file. `/agy close` forgets the binding; forks do not inherit it. Verified real CLI resume without a model prompt and offline restart with conversation/config continuity.
- `/agy usage` and pig's Usage panel use the official CLI quota JSON on demand, with no background polling. Display ACP-reported context-window state and optional cumulative cost separately from pig's model ledger; unknown values are not estimated. Verified real 1.5.22 quota response.
- TUI interrupt key and `/agy cancel` stop host tools, send official ACP cancellation, retain partial reply/session when acknowledged, and close an unresponsive connection after five seconds. Live TUI Markdown and tool cards update in place using existing pig rendering components.

### Changed

- Keep pig-agy solely as an official ACP Agent integration; remove the experimental framework-managed Provider path in favor of pig's existing direct Google providers.
