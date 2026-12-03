# pig-agy

An independent pure-PHP pig package for the official Antigravity CLI's ACP protocol.
The ACP and MCP specifications, not private Google endpoints, define its wire format.

- Reuse pig's async transport and tool pipeline. No new dependencies or changes to pig core.
- Never obtain Google tokens, impersonate clients, change accounts, or retry account refusals.
- Keep the unmodified Antigravity harness as the agent, using supported ACP/MCP interfaces
  (Antigravity Terms, section 6). Do not register it as a raw model Provider. For direct Gemini API
  or Agent Platform access, use pig's existing Google providers.
- Handoff from a pig conversation must be a separate, user-reviewed task summary. Never
  automatically replay pig's transcript or system prompt into Antigravity.
- Tool cards must use pig's existing native renderer and actual arguments/results/details; never
  rewrite a renderer or replace images/nested results with a custom approximation.
- Append only bounded, trusted project rules through the official advertised append interface;
  do not copy global personal rules, replace the native identity or duplicate tool catalogs.
  Skills are discovered by name and read on demand through pig's existing read gate.
- An ACP-owned pig session stays owned on resume or remote close. Never route its normal
  input to a different pig model; a new pig session is the way back.
- Linked deletion runs only after pig's own deletion authorization, for full ACP UUIDs whose
  saved owner is the exact target pig session. Never run a broad conversation cleanup.
- An MCP catalog is not authorization: check the current allowed tools on every invocation.
  Never execute a native agy tool again in pig. ACP permission requests always require an operator
  and only the options the server offered are returned. Local host grants must be explicit and
  scoped: an exact one-time ACP approval, or a conversation-scoped grant the person selected
  through the server's always option or the host dialog. Never grant automatically. The
  person's own `agy.skipPermissions` setting only passes the CLI's official
  `--dangerously-skip-permissions`; it is read from the global file, never a project's. The same
  applies to `agy.skipHostReview`, which skips pig's per-call host dialog for one conversation,
  and to `agy.skipStartupApproval`, which answers the conversation-start dialog after saying the
  same scope in the transcript.
- Local bridge connections must be session-scoped, authenticated and closed with the session.
- No personal paths, credentials or account identities in source, tests, or logs.
- Automated tests use synthetic subprocesses and tools, never a real account. Live diagnostics
  are manual, explicitly requested, and never part of CI; require operator approval for ACP actions.
