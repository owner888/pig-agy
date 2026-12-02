# pig-agy

An independent pure-PHP pig package for the official Antigravity CLI's ACP protocol.
The ACP and MCP specifications, not private Google endpoints, define its wire format.

- Reuse pig's async transport and tool pipeline. No new dependencies or changes to pig core.
- Never obtain Google tokens, impersonate clients, change accounts, or retry account refusals.
- Do not enable a live provider until native agy tool permissions are verified on a real CLI.
- A framework-managed Provider requires explicit API or Agent Platform authentication; never fall
  back to cached consumer OAuth. Subscription integration must keep the unmodified Antigravity
  harness as the agent, using supported ACP/MCP interfaces (Antigravity Terms, section 6).
- An MCP catalog is not authorization: check the current allowed tools on every invocation.
  Never execute a native agy tool again in pig. ACP permission requests always require an operator;
  local host grants must be explicit and scoped, or match an approved one-time ACP request exactly.
- Local bridge connections must be session-scoped, authenticated and closed with the session.
- No personal paths, credentials or account identities in source, tests, or logs.
- Automated tests use synthetic subprocesses and tools, never a real account. Live diagnostics
  are manual, explicitly requested, and never part of CI; require operator approval for ACP actions.
