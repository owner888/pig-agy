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
- The session-scoped HTTP MCP bridge exposes only the active host tools `read`, `find`, `grep`,
  `read_skill`, and `codemode` when the person's exact `toolExposure.codemode` setting is
  `direct`. A call runs through pig's own `AgentSession::executeTool()` path, so schema
  validation, `tool_call` guards and the codemode sandbox still apply. Never add a second
  executor, a model-only tool export, or a broad conversation-wide grant. The bridge closes with
  the ACP connection.
- Project context is only the exact bounded text explicitly reviewed and confirmed by the user
  before the next connection; use the standard command context's loaded project rules and the
  advertised append interface, never automatic sharing or a prompt fallback. Never send pig's
  system prompt, transcript or tool results implicitly.
- An ACP-owned pig session stays owned on resume or remote close. Never route its normal
  input to a different pig model; a new pig session is the way back.
- Linked deletion runs only after pig's own deletion authorization, for full ACP UUIDs whose
  saved owner is the exact target pig session. Never run a broad conversation cleanup.
- Every confirmation is reviewed by default: the conversation start, each pig host call, and
  each ACP permission request. The person's own global settings may answer them instead:
  `agy.skipPermissions` (official `--dangerously-skip-permissions`; `--sandbox` stays),
  `agy.skipHostReview` (pig's per-call host dialog), and `agy.skipStartupApproval` (the
  conversation-start dialog). Read them from the person's global file only, never from a
  project, and pass no other value. Offer the server's own `allow_always` choice when it sends
  one; never invent an option it did not offer.
- The official Agent chooses its native mode from the options it advertises; pig may request
  `auto` on a new conversation when the server offers it and never synthesizes a permission
  reply. Native agy tools are never executed again in pig; ACP reports them as observations.
- Pig host calls are real pig calls, so their cards carry the actual name, arguments and
  results. Native agy notifications are status-only observations without raw payloads, and a
  host call observed over ACP is drawn once from the bridge, not copied. Historical records are
  rendered as data, never executed.
- ACP ownership is scoped to the entire pig session, not its current tree branch. All `/agy`
  commands require the user command context.
- The model catalogue is read-only `agy models`, warmed in the background only when the saved
  `agy-models.json` is missing in a trusted normal online interactive session. Picker and
  completion callbacks never run the CLI; later refresh is user-command-only. No ACP connection
  or permission grant is implied by catalogue warming.
- No personal paths, credentials or account identities in source, tests, or logs.
- Automated tests use synthetic subprocesses and tools, never a real account. Live diagnostics
  are manual, explicitly requested, and never part of CI; require operator approval for ACP actions.
