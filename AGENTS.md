# pig-agy

An independent pure-PHP pig package for the official Antigravity CLI's ACP protocol.
The ACP and MCP specifications, not private Google endpoints, define its wire format.

- Reuse pig's async transport and current standard extension API. No new dependencies or changes to pig core for the native Agent path.
- Never obtain Google tokens, impersonate clients, change accounts, or retry account refusals.
- Keep the unmodified Antigravity harness as the agent, using supported ACP/MCP interfaces
  (Antigravity Terms, section 6). Do not register it as a raw model Provider. For direct Gemini API
  or Agent Platform access, use pig's existing Google providers.
- Handoff from a pig conversation must be a separate, user-reviewed task summary. Never
  automatically replay pig's transcript or system prompt into Antigravity.
- Tool cards must use pig's existing native renderer and actual arguments/results/details; never
  rewrite a renderer or replace images/nested results with a custom approximation.
- The current migration does not share pig host tools or tool catalogs. Project context is only
  the exact bounded text explicitly reviewed and confirmed by the user before the next connection;
  use the standard command context's loaded project rules and the advertised append interface,
  never automatic sharing or a prompt fallback. Skill descriptions are local display only.
  Do not expose internal session objects or add a second execution path.
- An ACP-owned pig session stays owned on resume or remote close. Never route its normal
  input to a different pig model; a new pig session is the way back.
- Linked deletion runs only after pig's own deletion authorization, for full ACP UUIDs whose
  saved owner is the exact target pig session. Never run a broad conversation cleanup.
- Never execute a native agy tool again in pig. Explicit startup consent and individual native
  permission review are required. Only rejection or the server's offered one-time approval can
  be returned; never grant automatically or persist permission grants. Do not change the native
  permission mode or disable the sandbox. The former host bridge and its fixtures have been removed.
- Native tool notifications are status-only and are displayed live through the renderer, without
  raw input/result payloads. Historical records are rendered as data, never executed.
- ACP ownership is scoped to the entire pig session, not its current tree branch. All `/agy`
  commands require the user command context.
- The model catalogue is read-only `agy models`, warmed in the background only when the saved
  `agy-models.json` is missing in a trusted normal online interactive session. Picker and
  completion callbacks never run the CLI; later refresh is user-command-only. No ACP connection
  or permission grant is implied by catalogue warming.
- No personal paths, credentials or account identities in source, tests, or logs.
- Automated tests use synthetic subprocesses and tools, never a real account. Live diagnostics
  are manual, explicitly requested, and never part of CI; require operator approval for ACP actions.
