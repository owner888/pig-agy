# Changelog

## Unreleased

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
