# pig-agy

An independent pure-PHP pig package for the official Antigravity CLI's ACP protocol.
The ACP and MCP specifications, not private Google endpoints, define its wire format.

- Reuse pig's async transport and tool pipeline. No new dependencies or changes to pig core.
- Never obtain Google tokens, impersonate clients, change accounts, or retry account refusals.
- Do not enable a live provider until native agy tool restrictions are verified on a real CLI.
- An MCP catalog is not authorization: check the current allowed tools on every invocation.
  Never execute a native agy tool again in pig. No automatic permission approval.
- Local bridge connections must be session-scoped, authenticated and closed with the session.
- No personal paths, credentials or account identities in source, tests, or logs.
- Tests use synthetic subprocesses and tools, never a real account.
